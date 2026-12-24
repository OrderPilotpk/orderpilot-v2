<?php

namespace App\Domain\CommercialBilling\Entitlements;

use App\Models\Business;

/** Phase 2 binding: there are no subscriptions, so no plan applies and nothing is limited beyond the platform limits. */
final class NullPlanEntitlementSource implements PlanEntitlementSource
{
    public function featuresFor(Business $business): ?array
    {
        return null;
    }

    public function limitsFor(Business $business): array
    {
        return [];
    }
}
