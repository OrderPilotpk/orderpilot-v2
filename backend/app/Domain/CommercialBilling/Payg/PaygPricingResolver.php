<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;

/**
 * Turns the global PAYG terms into a restaurant's own pricing version, the same kind of version the whole billing engine
 * already prices with (so there is no second calculation). A restaurant's version is one of:
 *
 *   trial    (pricing_source 'payg_trial')    : 0% for the free trial. A global change never touches it.
 *   override (pricing_source 'payg_override') : a price a SuperAdmin chose for this restaurant on purpose (kept at conversion or
 *                                               set by hand). A global change never touches it.
 *   global   (pricing_source 'payg_global')   : follows the global terms and records which version it was built from.
 *   (NULL is the pricing of weekly billing. A weekly restaurant that becomes prepaid is moved onto one of the three above at
 *   conversion, so a prepaid restaurant is not expected to have one; if it does it is left alone.)
 *
 * When an order is accepted, versionForNewOrder returns the restaurant's version in force. If it is a global one built from
 * older terms, it is replaced by a new version from the moment the new terms took effect (the old one is only closed, never
 * edited), so every existing PAYG restaurant picks up a change at its next accepted order, and orders accepted earlier
 * keep the version they were pinned to.
 */
final class PaygPricingResolver
{
    public const SOURCE_TRIAL = 'payg_trial';

    public const SOURCE_GLOBAL = 'payg_global';

    public const SOURCE_OVERRIDE = 'payg_override';

    public function __construct(
        private readonly CommercialPricingVersionService $pricing,
        private readonly PaygPricingSettingsService $settings,
    ) {}

    /**
     * The restaurant's pricing for an order accepted at $at, bringing a stale global version up to date first. If that is
     * not possible the order is not priced (PaygPricingRefreshException) rather than priced at an out-of-date rate.
     */
    public function versionForNewOrder(Business $business, CarbonInterface $at): ?BusinessBillingPricingVersion
    {
        return DB::transaction(function () use ($business, $at): ?BusinessBillingPricingVersion {
            Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();

            $current = $this->pricing->resolve((string) $business->id, $at);
            if ($current !== null && $current->pricing_source !== self::SOURCE_GLOBAL) {
                return $current; // free trial, a SuperAdmin override or a legacy price: never overwritten
            }

            $terms = $this->settings->effectiveAt($at);
            if ($current !== null && $this->builtFrom($current, $terms)) {
                return $current;
            }

            try {
                if ($current === null) {
                    // Nothing in force. If a price is scheduled for later, the PAYG version fills only the time before it.
                    $next = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->where('effective_from', '>', $at)->orderBy('effective_from')->first();

                    // Whole seconds, rounded down, so the stored start can never be later than the order.
                    return $this->inForce($this->pricing->create((string) $business->id, $this->attributes($business, $terms, $at->copy()->startOfSecond(), $next?->effective_from)), $at);
                }

                $from = $current->effective_from->copy()->addSecond();
                if ($terms->effectiveFrom !== null && $terms->effectiveFrom->greaterThan($from)) {
                    $from = $terms->effectiveFrom->copy();
                }
                $from = $this->afterLastBilledOrder($current, $from);
                if ($from->greaterThan($at)) {
                    // The terms cannot start by the time of this order (the current version only began, or its last date-priced order
                    // completed, within this second). Never use a version that starts later than the order: refuse, try again next second.
                    throw new LogicException('COMMERCIAL_PRICING_NOT_YET_EFFECTIVE: The new PAYG terms can start only at '.$from->toIso8601String().', after this order.');
                }
                if ($current->effective_until !== null && $from->greaterThanOrEqualTo($current->effective_until)) {
                    // The refreshed version would start inside a later (scheduled) price instead of before it: never touch that price.
                    throw new LogicException('COMMERCIAL_PRICING_NO_ROOM: No time is left before the next scheduled price to apply the new PAYG terms.');
                }

                // A price a SuperAdmin scheduled for later is kept as it is; the new terms apply until it starts.
                return $this->inForce($this->pricing->supersede((string) $business->id, $this->attributes($business, $terms, $from), 'PAYG pricing version '.$terms->version.' took effect', null, true), $at);
            } catch (LogicException|InvalidArgumentException $exception) {
                Log::error('PAYG pricing could not be refreshed for a restaurant; the order was not priced.', [
                    'business_id' => $business->id, 'payg_version' => $terms->version, 'error' => $exception->getMessage(),
                ]);

                throw new PaygPricingRefreshException((string) $business->id, $exception->getMessage());
            }
        });
    }

    /**
     * The earliest start for a replacement of $version that does not precede an order whose price was picked by its completion
     * date. Orders pinned to the version at acceptance (the wallet path) are priced by the pin, so their dates do not matter.
     */
    public function afterLastBilledOrder(BusinessBillingPricingVersion $version, CarbonInterface $from): CarbonInterface
    {
        $lastBilled = $version->lastDatePricedCompletion();
        if ($lastBilled !== null && Carbon::parse($lastBilled)->addSecond()->greaterThan($from)) {
            return Carbon::parse($lastBilled)->addSecond();
        }

        return $from;
    }

    /** Only a version that is already effective at $at may price an order accepted at $at. */
    private function inForce(BusinessBillingPricingVersion $version, CarbonInterface $at): BusinessBillingPricingVersion
    {
        if ($version->effective_from->greaterThan($at)) {
            throw new LogicException('COMMERCIAL_PRICING_NOT_YET_EFFECTIVE: The pricing version starts after this order.');
        }

        return $version;
    }

    /** Like versionForNewOrder but writes nothing: an unsaved version when the restaurant's own is stale or missing. */
    public function previewFor(Business $business, CarbonInterface $at): ?BusinessBillingPricingVersion
    {
        $current = $this->pricing->resolve((string) $business->id, $at);
        if ($current !== null && $current->pricing_source !== self::SOURCE_GLOBAL) {
            return $current;
        }
        $terms = $this->settings->effectiveAt($at);
        if ($current !== null && $this->builtFrom($current, $terms)) {
            return $current;
        }

        return new BusinessBillingPricingVersion($this->versionColumns($business, $terms, $at));
    }

    /**
     * The attributes of a global PAYG version for CommercialPricingVersionService (percentage, completed WhatsApp AI orders only).
     *
     * @return array<string, mixed>
     */
    public function attributes(Business $business, PaygPricingTerms $terms, CarbonInterface $from, ?CarbonInterface $until = null): array
    {
        // The terms decide the cap (null: none) and the order value charged (items only from Phase 3, items + delivery before).
        return $this->common($business, $terms->eligibleComponents, $terms->billableChannels, $terms->discountBasis) + [
            'rate_basis_points' => $terms->commissionBasisPoints, 'maximum_fee_minor' => $terms->maxFeeMinor,
            'effective_from' => $from, 'effective_until' => $until,
            'pricing_source' => self::SOURCE_GLOBAL, 'payg_settings_version_id' => $terms->id,
        ];
    }

    /**
     * A restaurant's existing price kept on purpose as its own PAYG agreement: same percentage, fee bounds and value rules, billing
     * the launch channels (WhatsApp AI only; a SuperAdmin can widen a custom version by hand later). It is never changed by a
     * global PAYG change, so the channels and discount basis the SuperAdmin chooses globally do not reach it.
     *
     * @return array<string, mixed>
     */
    public function overrideAttributes(Business $business, BusinessBillingPricingVersion $from, CarbonInterface $start): array
    {
        return [
            'rate_basis_points' => (int) $from->rate_basis_points, 'minimum_fee_minor' => $from->minimum_fee_minor, 'maximum_fee_minor' => $from->maximum_fee_minor,
            'billable_sources' => PaygChannels::DEFAULT_BILLABLE, 'eligible_value_components' => $from->eligible_value_components,
            'discount_treatment' => $from->discount_treatment, 'currency' => strtoupper((string) ($from->currency ?: ($business->currency ?: 'PKR'))),
            'effective_from' => $start, 'effective_until' => null, 'pricing_source' => self::SOURCE_OVERRIDE, 'payg_settings_version_id' => null,
        ];
    }

    /** The free-trial version: 0%, until the trial ends. @return array<string, mixed> */
    public function trialAttributes(Business $business, CarbonInterface $from, CarbonInterface $until): array
    {
        // 0%: the value basis cannot change the fee; it records the basis newly priced restaurants get.
        $terms = $this->settings->effectiveAt($from);

        return $this->common($business, $this->settings->componentsForNewTerms(), $terms->billableChannels, $terms->discountBasis) + [
            'rate_basis_points' => 0, 'maximum_fee_minor' => null,
            'effective_from' => $from, 'effective_until' => $until, 'pricing_source' => self::SOURCE_TRIAL, 'payg_settings_version_id' => null,
        ];
    }

    private function builtFrom(BusinessBillingPricingVersion $version, PaygPricingTerms $terms): bool
    {
        return (string) ($version->payg_settings_version_id ?? 'default') === (string) ($terms->id ?? 'default');
    }

    /** @param  list<string>  $components  @param  list<string>  $channels  @return array<string, mixed> */
    private function common(Business $business, array $components, array $channels, string $discountBasis): array
    {
        return [
            'billable_sources' => $channels,
            'eligible_value_components' => $components,
            'discount_treatment' => $discountBasis,
            'currency' => strtoupper((string) ($business->currency ?: 'PKR')),
        ];
    }

    /** @return array<string, mixed> */
    private function versionColumns(Business $business, PaygPricingTerms $terms, CarbonInterface $from): array
    {
        return [
            'business_id' => $business->id, 'billing_model' => 'percentage', 'rate_basis_points' => $terms->commissionBasisPoints,
            'maximum_fee_minor' => $terms->maxFeeMinor, 'billable_sources' => $terms->billableChannels,
            'eligible_value_components' => $terms->eligibleComponents, 'discount_treatment' => $terms->discountBasis,
            'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => strtoupper((string) ($business->currency ?: 'PKR')),
            'effective_from' => $from, 'pricing_source' => self::SOURCE_GLOBAL, 'payg_settings_version_id' => $terms->id,
        ];
    }
}
