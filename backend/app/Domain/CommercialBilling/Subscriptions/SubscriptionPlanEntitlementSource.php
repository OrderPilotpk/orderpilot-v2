<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource;
use App\Models\Business;
use App\Models\SubscriptionPlanVersion;

/**
 * The Phase 3 plan source: the features and limits of the plan version that applies now (spec §10.1 step 7): the version of the period
 * covering now; in trialing, grace (and after expiry, only for explanation and read-only history) the version of the latest period
 * that has begun, else the subscription's pinned version. A monthly restaurant with no subscription at all gets null, which keeps the
 * Phase 1 compatibility behaviour, so nothing changes for it.
 */
final class SubscriptionPlanEntitlementSource implements PlanEntitlementSource
{
    public function __construct(private readonly SubscriptionStatusReader $reader) {}

    public function featuresFor(Business $business): ?array
    {
        $version = $this->versionFor($business);
        if ($version === null) {
            return null;
        }

        return array_values(array_filter((array) $version->features, 'is_string'));
    }

    public function limitsFor(Business $business): array
    {
        $limits = $this->versionFor($business)?->limits;

        return is_array($limits) ? array_filter($limits, 'is_int') : [];
    }

    private function versionFor(Business $business): ?SubscriptionPlanVersion
    {
        $status = $this->reader->statusFor($business);

        return $status === null ? null : \App\Domain\CommercialBilling\Entitlements\EntitlementSnapshot::remember('plan-version:'.$status->entitledVersionId, fn () => SubscriptionPlanVersion::query()->find($status->entitledVersionId));
    }
}
