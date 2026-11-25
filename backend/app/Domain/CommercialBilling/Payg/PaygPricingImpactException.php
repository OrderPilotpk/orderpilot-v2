<?php

namespace App\Domain\CommercialBilling\Payg;

use RuntimeException;

/**
 * A change of the global PAYG terms that would move existing restaurants to a different commission basis, or remove their
 * per-order maximum, charge a different set of channels or use another discount basis, and was not explicitly confirmed for exactly that impact. Nothing was saved.
 */
final class PaygPricingImpactException extends RuntimeException
{
    /** @param  array<string, mixed>  $impact  PaygPricingSettingsService::impactOf() */
    public function __construct(public readonly array $impact)
    {
        parent::__construct(sprintf(
            'PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED: This change would move %d existing restaurant(s) at their next order: %d to a different commission basis, %d without a per-order maximum, %d to a different set of charged channels and %d to a different discount basis. Confirm that number to save.',
            $impact['affected_restaurants'], $impact['basis_change'], $impact['cap_removed'], $impact['channel_change'] ?? 0, $impact['discount_basis_change'] ?? 0,
        ));
    }
}
