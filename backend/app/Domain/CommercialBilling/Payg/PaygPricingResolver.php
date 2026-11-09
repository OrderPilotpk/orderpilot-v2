<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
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
 *   trial   (pricing_source 'payg_trial')  : 0% for the free trial. A global change never touches it.
 *   hand    (pricing_source NULL)          : set by a SuperAdmin for this restaurant. A global change never touches it.
 *   global  (pricing_source 'payg_global') : follows the global terms and records which version it was built from.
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

    public function __construct(
        private readonly CommercialPricingVersionService $pricing,
        private readonly PaygPricingSettingsService $settings,
    ) {}

    /** The restaurant's pricing for an order accepted at $at, bringing a stale global version up to date first. */
    public function versionForNewOrder(Business $business, CarbonInterface $at): ?BusinessBillingPricingVersion
    {
        return DB::transaction(function () use ($business, $at): ?BusinessBillingPricingVersion {
            Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();

            $current = $this->pricing->resolve((string) $business->id, $at);
            if ($current !== null && $current->pricing_source !== self::SOURCE_GLOBAL) {
                return $current; // free trial, a hand-set price or a legacy price: never overwritten
            }

            $terms = $this->settings->effectiveAt($at);
            if ($current !== null && $this->builtFrom($current, $terms)) {
                return $current;
            }
            if ($current === null) {
                return $this->pricing->create((string) $business->id, $this->attributes($business, $terms, $at));
            }

            $from = $current->effective_from->copy()->addSecond();
            if ($terms->effectiveFrom !== null && $terms->effectiveFrom->greaterThan($from)) {
                $from = $terms->effectiveFrom->copy();
            }
            $lastBilled = RestaurantOrder::withoutGlobalScopes()
                ->whereIn('id', OrderBillingEntry::withoutGlobalScopes()->where('pricing_version_id', $current->id)->select('restaurant_order_id'))
                ->max('completed_at');
            if ($lastBilled !== null && Carbon::parse($lastBilled)->addSecond()->greaterThan($from)) {
                $from = Carbon::parse($lastBilled)->addSecond();
            }

            try {
                return $this->pricing->supersede((string) $business->id, $this->attributes($business, $terms, $from), 'PAYG pricing version '.$terms->version.' took effect');
            } catch (LogicException|InvalidArgumentException $exception) {
                // For example a hand-set price is already scheduled after this one. Keep the valid price we have.
                Log::warning('PAYG pricing could not be refreshed for a restaurant.', ['business_id' => $business->id, 'error' => $exception->getMessage()]);

                return $current;
            }
        });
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
        return $this->common($business) + [
            'rate_basis_points' => $terms->commissionBasisPoints, 'maximum_fee_minor' => $terms->maxFeeMinor,
            'effective_from' => $from, 'effective_until' => $until,
            'pricing_source' => self::SOURCE_GLOBAL, 'payg_settings_version_id' => $terms->id,
        ];
    }

    /** The free-trial version: 0%, until the trial ends. @return array<string, mixed> */
    public function trialAttributes(Business $business, CarbonInterface $from, CarbonInterface $until): array
    {
        return $this->common($business) + [
            'rate_basis_points' => 0, 'maximum_fee_minor' => null,
            'effective_from' => $from, 'effective_until' => $until, 'pricing_source' => self::SOURCE_TRIAL, 'payg_settings_version_id' => null,
        ];
    }

    private function builtFrom(BusinessBillingPricingVersion $version, PaygPricingTerms $terms): bool
    {
        return (string) ($version->payg_settings_version_id ?? 'default') === (string) ($terms->id ?? 'default');
    }

    /** @return array<string, mixed> */
    private function common(Business $business): array
    {
        return [
            'billable_sources' => PaygPricingSettingsService::BILLABLE_SOURCES,
            'eligible_value_components' => PaygPricingSettingsService::ELIGIBLE_COMPONENTS,
            'discount_treatment' => PaygPricingSettingsService::DISCOUNT_TREATMENT,
            'currency' => strtoupper((string) ($business->currency ?: 'PKR')),
        ];
    }

    /** @return array<string, mixed> */
    private function versionColumns(Business $business, PaygPricingTerms $terms, CarbonInterface $from): array
    {
        return [
            'business_id' => $business->id, 'billing_model' => 'percentage', 'rate_basis_points' => $terms->commissionBasisPoints,
            'maximum_fee_minor' => $terms->maxFeeMinor, 'billable_sources' => PaygPricingSettingsService::BILLABLE_SOURCES,
            'eligible_value_components' => PaygPricingSettingsService::ELIGIBLE_COMPONENTS, 'discount_treatment' => PaygPricingSettingsService::DISCOUNT_TREATMENT,
            'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => strtoupper((string) ($business->currency ?: 'PKR')),
            'effective_from' => $from, 'pricing_source' => self::SOURCE_GLOBAL, 'payg_settings_version_id' => $terms->id,
        ];
    }
}
