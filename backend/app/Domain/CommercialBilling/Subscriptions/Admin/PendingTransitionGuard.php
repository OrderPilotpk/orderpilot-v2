<?php

namespace App\Domain\CommercialBilling\Subscriptions\Admin;

/**
 * Seam to the billing-model transition feature (spec §5.3, MT-5): while a PAYG <-> monthly switch is scheduled or blocked for a restaurant,
 * no SuperAdmin subscription control may change that restaurant's subscription, because the switch revalidates against it.
 */
interface PendingTransitionGuard
{
    public function hasPending(string $businessId): bool;
}
