<?php

namespace App\Domain\CommercialBilling\Entitlements;

use App\Models\Business;

/**
 * Where a monthly restaurant's plan-granted features and limits come from. Phase 2 ships only the enforcement seam: no restaurant has
 * a subscription yet, so the bound implementation answers "no plan" and the resolver keeps the Phase 1 compatibility behaviour.
 * Phase 3 binds the implementation that reads the covering subscription period's pinned plan version.
 */
interface PlanEntitlementSource
{
    /**
     * Catalog keys the restaurant's current plan version includes, or null when no plan applies (compatibility behaviour).
     *
     * @return list<string>|null
     */
    public function featuresFor(Business $business): ?array;

    /**
     * Limit values keyed by LimitCatalog key.
     *
     * @return array<string, int>
     */
    public function limitsFor(Business $business): array;
}
