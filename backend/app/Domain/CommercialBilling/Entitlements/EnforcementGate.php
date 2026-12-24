<?php

namespace App\Domain\CommercialBilling\Entitlements;

use App\Domain\CommercialBilling\BillingModeService;
use App\Models\Business;

/**
 * Gate for surfaces that were NOT entitlement-checked before monthly plans (AI knowledge reads, flyer upload and sending, summary
 * endpoints). It reads the one resolver and never invents a plan check, but it narrows what may NEWLY deny:
 *
 *  - a monthly restaurant: every denial of the resolver applies (plan lacks the feature, account not operational, switched off);
 *  - PAYG and legacy weekly restaurants: only an explicit SuperAdmin switch-off (or an unimplemented feature) applies. A weekly plan
 *    that never included the feature (legacyPlanHasFeature) must not start refusing a surface that was always open to it, and PAYG
 *    keeps its core features.
 *
 * Surfaces that were already guarded by Business::hasFeature() (order_placement, table_ordering, route middleware) keep calling it.
 */
final class EnforcementGate
{
    public function __construct(
        private readonly EntitlementResolver $resolver,
        private readonly BillingModeService $modes,
    ) {}

    public function allows(Business $business, string $feature): bool
    {
        return $this->refusal($business, $feature) === null;
    }

    /** The stable refusal code (FeatureRefusal::*) or null when the surface stays open. */
    public function refusal(Business $business, string $feature): ?string
    {
        $entitlement = $this->resolver->resolve($business, $feature);
        if ($entitlement->allowed()) {
            return null;
        }
        if ($business->exists && $this->modes->isMonthly((string) $business->id)) {
            return FeatureRefusal::codeFor($entitlement);
        }

        return in_array($entitlement->reasonCode, [EntitlementResolver::REASON_ADMIN_DISABLED, EntitlementResolver::REASON_NOT_IMPLEMENTED], true)
            ? FeatureRefusal::codeFor($entitlement)
            : null;
    }

    public function allowsId(string $businessId, string $feature): bool
    {
        $business = Business::withoutGlobalScopes()->find($businessId);

        // An unknown tenant is not this gate's concern: the caller's own tenant checks decide.
        return $business === null || $this->allows($business, $feature);
    }
}
