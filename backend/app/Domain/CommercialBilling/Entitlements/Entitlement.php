<?php

namespace App\Domain\CommercialBilling\Entitlements;

/** One resolved feature entitlement (contract §2). Immutable value; the resolver is the only producer. */
final class Entitlement
{
    public const CORE = 'core';

    public const TRIAL = 'trial';

    public const PAID_ADDON = 'paid_addon';

    public const ADMIN_GRANTED = 'admin_granted';      // monthly: a SuperAdmin complimentary grant (spec §7.5), only while the subscription is entitled

    public const NOT_PURCHASED = 'not_purchased';

    public const ADMINISTRATIVELY_DENIED = 'administratively_denied';

    public const UNAVAILABLE = 'unavailable';

    public const STATES = [self::CORE, self::TRIAL, self::PAID_ADDON, self::ADMIN_GRANTED, self::NOT_PURCHASED, self::ADMINISTRATIVELY_DENIED, self::UNAVAILABLE];

    /** Where the decision came from. */
    public const SOURCE_CATALOG = 'catalog';            // PAYG: the feature catalog (core / add-on candidate without an approved SKU)

    public const SOURCE_TRIAL = 'trial';                // PAYG: the 14-day trial covers an approved add-on SKU

    public const SOURCE_ADDON_PURCHASE = 'addon_purchase';

    public const SOURCE_ADDON_CATALOG = 'addon_catalog'; // PAYG: an approved SKU covers it and nothing was purchased

    public const SOURCE_ADMIN_OVERRIDE = 'admin_override';

    public const SOURCE_ACCOUNT = 'account';            // not approved / suspended

    public const SOURCE_MONTHLY_COMPATIBILITY = 'monthly_compatibility'; // monthly restaurant seen by a build without monthly enforcement: access stays open, no billing

    public const SOURCE_MONTHLY_PLAN = 'monthly_plan';  // monthly: the pinned plan version of the covering period

    public const SOURCE_ADMIN_GRANT = 'admin_grant';    // monthly: a complimentary feature grant

    public const SOURCE_LEGACY_PLAN = 'legacy_plan';    // legacy weekly cohort: its historical plan semantics (S-4)

    public function __construct(
        public readonly string $feature,
        public readonly string $state,
        public readonly string $source,
        public readonly ?string $reasonCode = null,
        public readonly ?string $addonSku = null,
        public readonly ?string $endsAt = null,
    ) {}

    public function allowed(): bool
    {
        return in_array($this->state, [self::CORE, self::TRIAL, self::PAID_ADDON, self::ADMIN_GRANTED], true);
    }

    /** @return array{feature: string, state: string, allowed: bool, source: string, reason_code: ?string, addon_sku: ?string, ends_at: ?string} */
    public function toArray(): array
    {
        return [
            'feature' => $this->feature, 'state' => $this->state, 'allowed' => $this->allowed(), 'source' => $this->source,
            'reason_code' => $this->reasonCode, 'addon_sku' => $this->addonSku, 'ends_at' => $this->endsAt,
        ];
    }
}
