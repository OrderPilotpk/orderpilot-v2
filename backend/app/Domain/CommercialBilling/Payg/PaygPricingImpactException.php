<?php

namespace App\Domain\CommercialBilling\Payg;

use RuntimeException;

/**
 * A change of the global PAYG terms that would move existing restaurants to a different commission basis, or remove their
 * per-order maximum, and was not explicitly confirmed for exactly that impact. Nothing was saved.
 */
final class PaygPricingImpactException extends RuntimeException
{
    /** @param  array<string, mixed>  $impact  PaygPricingSettingsService::impactOf() */
    public function __construct(public readonly array $impact)
    {
        parent::__construct(sprintf(
            'PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED: This change would move %d existing restaurant(s) at their next order: %d to a different commission basis and %d without a per-order maximum. Confirm that number to save.',
            $impact['affected_restaurants'], $impact['basis_change'], $impact['cap_removed'],
        ));
    }
}
