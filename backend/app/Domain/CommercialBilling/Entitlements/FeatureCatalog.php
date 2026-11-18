<?php

namespace App\Domain\CommercialBilling\Entitlements;

/**
 * Every restaurant feature the entitlement resolver knows (Phase 6, contract §2 / E-1..E-9).
 *
 * - TIER_CORE              part of every approved, operational PAYG restaurant (S-5): no plan, subscription or wallet decides it.
 * - TIER_ADDON_CANDIDATE   implemented, and a candidate for a paid add-on. Until product approves an add-on SKU that covers it
 *                          AND paid purchases are enabled, it resolves as core (product decision 2026-11-13: no restaurant
 *                          loses a working feature while add-on terms are unapproved).
 * - TIER_UNAVAILABLE       not implemented (or not finished): never enabled — not by the trial, not by a plan, not by an override.
 *
 * Feature keys not listed here are unknown and fail closed for PAYG restaurants.
 */
final class FeatureCatalog
{
    public const TIER_CORE = 'core';

    public const TIER_ADDON_CANDIDATE = 'addon_candidate';

    public const TIER_UNAVAILABLE = 'unavailable';

    /** @var array<string, array{tier: string, name: string}> */
    public const FEATURES = [
        'order_placement' => ['tier' => self::TIER_CORE, 'name' => 'Order placement (WhatsApp, web, table)'],
        'catalog_sync' => ['tier' => self::TIER_CORE, 'name' => 'Menu and catalog'],
        'whatsapp_gateway' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp inbox'],
        'baileys_gateway' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp Web (QR) connection'],
        'meta_cloud_api' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp Cloud API (Meta) connection'],
        'ai_bot' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp AI assistant'],
        'analytics' => ['tier' => self::TIER_CORE, 'name' => 'Analytics'],
        'knowledge_faqs' => ['tier' => self::TIER_CORE, 'name' => 'Knowledge and FAQs'],
        'menu_flyer_processing' => ['tier' => self::TIER_CORE, 'name' => 'Menu flyers'],
        'table_ordering' => ['tier' => self::TIER_ADDON_CANDIDATE, 'name' => 'Table QR ordering'],
        'voice_ordering' => ['tier' => self::TIER_ADDON_CANDIDATE, 'name' => 'Voice-note ordering'],
        'broadcast' => ['tier' => self::TIER_UNAVAILABLE, 'name' => 'WhatsApp broadcast campaigns'],
    ];

    public static function known(string $feature): bool
    {
        return isset(self::FEATURES[$feature]);
    }

    public static function tier(string $feature): ?string
    {
        return self::FEATURES[$feature]['tier'] ?? null;
    }

    public static function isImplemented(string $feature): bool
    {
        return self::known($feature) && self::tier($feature) !== self::TIER_UNAVAILABLE;
    }

    /** Features an add-on SKU may cover: implemented add-on candidates only. */
    public static function isAddonCandidate(string $feature): bool
    {
        return self::tier($feature) === self::TIER_ADDON_CANDIDATE;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::FEATURES);
    }
}
