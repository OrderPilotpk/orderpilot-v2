<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * The commission terms a NEW order of a restaurant would pin at an instant (PaygPricingResolver::previewFor), in the shape the
 * restaurant's billing summary (Phase 8) and the SuperAdmin PAYG views (Phase 9) both show, so the two never disagree.
 * Read-only. When the terms cannot be read it returns null: no rate is ever guessed or defaulted.
 */
final class CommissionTermsPresenter
{
    public function __construct(
        private readonly PaygPricingResolver $pricing,
        private readonly BusinessAccessPolicy $access,
        private readonly PaygChannelPolicy $channels,
    ) {}

    /**
     * Where each channel stands for this restaurant right now: charged or free, and open or paused. `open` is false only for a
     * charged channel the wallet cannot cover an order on. Free channels never depend on the wallet.
     *
     * @return list<array{key: string, label: string, charged: bool, open: bool, reason?: string}>
     */
    public function channelStatuses(Business $business): array
    {
        try {
            $statuses = $this->access->channelStatuses($business);
            if ($business->trial_ends_at !== null && ! $business->isTrialExpired()) {
                // During the free trial nothing is charged and nothing is paused. Show what will apply once the trial ends, so the
                // list agrees with the "after your trial" terms the restaurant sees next to it.
                $after = $this->pricing->previewFor($business, CarbonImmutable::instance($business->trial_ends_at)->addSecond());
                $charged = $after instanceof BusinessBillingPricingVersion ? $this->channels->chargedChannels($after) : [];

                return array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label'], 'charged' => in_array($s['key'], $charged, true), 'open' => true], $statuses);
            }

            return $statuses;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    public function terms(Business $business, CarbonInterface $at): ?array
    {
        try {
            $version = $this->pricing->previewFor($business, $at);
        } catch (Throwable) {
            return null;
        }
        if (! $version instanceof BusinessBillingPricingVersion) {
            return null;
        }

        $charged = $this->channels->chargedChannels($version); // what is really charged: a hand-set price never charges web or dine-in
        $free = array_values(array_diff(PaygChannels::keys(), $charged));
        $basis = in_array($version->discount_treatment, PaygChannels::DISCOUNT_BASES, true) ? (string) $version->discount_treatment : PaygChannels::DEFAULT_DISCOUNT_BASIS;
        $names = fn (array $keys): string => implode(', ', array_map(fn (string $k) => PaygChannels::label($k), $keys));

        return [
            'rate_basis_points' => (int) $version->rate_basis_points,
            'minimum_fee_minor' => $version->minimum_fee_minor === null ? null : (int) $version->minimum_fee_minor,
            'maximum_fee_minor' => $version->maximum_fee_minor === null ? null : (int) $version->maximum_fee_minor,
            'eligible_value_components' => array_values((array) ($version->eligible_value_components ?? [])),
            'billable_sources' => array_values((array) ($version->billable_sources ?? [])),
            'billable_channels' => array_map(fn (string $k) => ['key' => $k, 'label' => PaygChannels::label($k)], $charged),
            'free_channels' => array_map(fn (string $k) => ['key' => $k, 'label' => PaygChannels::label($k)], $free),
            'channels_sentence' => $charged === []
                ? 'No commission is charged on any channel.'
                : 'Commission applies to: '.$names($charged).'.'.($free === [] ? '' : ' Not charged: '.$names($free).'.'),
            'discount_basis' => $basis,
            'discount_basis_sentence' => PaygChannels::discountBasisSentence($basis),
            'source' => (string) $version->pricing_source,
            'effective_from' => $version->effective_from?->toIso8601String(),
            'effective_until' => $version->effective_until?->toIso8601String(),
        ];
    }
}
