<?php

namespace App\Domain\CommercialBilling\Entitlements;

use App\Models\Business;

/**
 * Maps a resolved Entitlement (or an owner setting) to the stable refusal code of spec §7.1, so a refusal always says WHICH layer
 * refused and the UI never says "upgrade" for something the owner switched off. Never decides anything itself: the decision is
 * EntitlementResolver's; this only names it.
 */
final class FeatureRefusal
{
    public const NOT_AVAILABLE = 'FEATURE_NOT_AVAILABLE';

    public const NOT_OPERATIONAL = 'ACCOUNT_NOT_OPERATIONAL';

    public const NOT_IN_PLAN = 'FEATURE_NOT_IN_PLAN';

    public const OWNER_SETTING_OFF = 'OWNER_SETTING_OFF';

    /** A monthly subscription that expired or was cancelled (spec §7.1): the plan no longer applies. */
    public const SUBSCRIPTION_INACTIVE = 'SUBSCRIPTION_INACTIVE';

    /** Null when the feature is allowed; otherwise the stable code of the layer that refused. */
    public static function codeFor(Entitlement $entitlement): ?string
    {
        if ($entitlement->allowed()) {
            return null;
        }

        return match ($entitlement->reasonCode) {
            EntitlementResolver::REASON_NOT_OPERATIONAL => self::NOT_OPERATIONAL,
            EntitlementResolver::REASON_NOT_IN_PLAN => self::NOT_IN_PLAN,
            EntitlementResolver::REASON_SUBSCRIPTION_INACTIVE => self::SUBSCRIPTION_INACTIVE,
            EntitlementResolver::REASON_NOT_PURCHASED => EntitlementResolver::REASON_NOT_PURCHASED,
            default => self::NOT_AVAILABLE,   // unavailable in the catalog, or switched off by the platform team
        };
    }

    public static function forBusiness(Business $business, string $feature): ?string
    {
        return self::codeFor(app(EntitlementResolver::class)->resolve($business, $feature));
    }
}
