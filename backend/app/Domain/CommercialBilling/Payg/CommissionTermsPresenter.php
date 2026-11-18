<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use Carbon\CarbonInterface;
use Throwable;

/**
 * The commission terms a NEW order of a restaurant would pin at an instant (PaygPricingResolver::previewFor), in the shape the
 * restaurant's billing summary (Phase 8) and the SuperAdmin PAYG views (Phase 9) both show, so the two never disagree.
 * Read-only. When the terms cannot be read it returns null: no rate is ever guessed or defaulted.
 */
final class CommissionTermsPresenter
{
    public function __construct(private readonly PaygPricingResolver $pricing) {}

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

        return [
            'rate_basis_points' => (int) $version->rate_basis_points,
            'minimum_fee_minor' => $version->minimum_fee_minor === null ? null : (int) $version->minimum_fee_minor,
            'maximum_fee_minor' => $version->maximum_fee_minor === null ? null : (int) $version->maximum_fee_minor,
            'eligible_value_components' => array_values((array) ($version->eligible_value_components ?? [])),
            'billable_sources' => array_values((array) ($version->billable_sources ?? [])),
            'source' => (string) $version->pricing_source,
            'effective_from' => $version->effective_from?->toIso8601String(),
            'effective_until' => $version->effective_until?->toIso8601String(),
        ];
    }
}
