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

    /**
     * Plan classification (Phase 2). Independent of the PAYG tier: the tier says how a PAYG/legacy restaurant is treated (and is
     * unchanged); the class says what a monthly plan may do with the feature.
     *
     * - mandatory     platform foundation: on for every operational monthly restaurant, never listed as a choice.
     * - configurable  a plan may include or omit it, but ONLY while `plan_selectable` is true, and that flag may be set only in the
     *                 change that closes every enforcement gap for the feature and adds its tests (spec §7.2).
     * - included      implemented and on for every monthly plan, but not yet a choice (enforcement incomplete); shown as "included".
     * - opt_in        only a SuperAdmin per-restaurant switch grants it; a plan never does.
     * - unavailable   not built: never enabled and never advertised.
     */
    public const CLASS_MANDATORY = 'mandatory';

    public const CLASS_CONFIGURABLE = 'configurable';

    public const CLASS_INCLUDED = 'included';

    public const CLASS_OPT_IN = 'opt_in';

    public const CLASS_UNAVAILABLE = 'unavailable';

    public const CLASSES = [self::CLASS_MANDATORY, self::CLASS_CONFIGURABLE, self::CLASS_INCLUDED, self::CLASS_OPT_IN, self::CLASS_UNAVAILABLE];

    /**
     * @var array<string, array{tier: string, name: string, class: string, depends_on: list<string>, plan_selectable: bool, description: string}>
     */
    public const FEATURES = [
        'order_placement' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp AI ordering', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['ai_bot'], 'plan_selectable' => true, 'description' => 'Customers place orders through the WhatsApp assistant.'],
        'public_storefront' => ['tier' => self::TIER_CORE, 'name' => 'Public restaurant page', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['catalog_sync'], 'plan_selectable' => true, 'description' => 'The public page that shows the menu. Web ordering, Table QR ordering and website customization all run on it.'],
        'website_customization' => ['tier' => self::TIER_CORE, 'name' => 'Website customization', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['public_storefront'], 'plan_selectable' => true, 'description' => 'Your colours, fonts, banners and announcement bar on the public page.'],
        'web_ordering' => ['tier' => self::TIER_CORE, 'name' => 'Online ordering page', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['public_storefront'], 'plan_selectable' => true, 'description' => 'Customers order from the restaurant web page.'],
        'catalog_sync' => ['tier' => self::TIER_CORE, 'name' => 'Menu and catalog', 'class' => self::CLASS_MANDATORY, 'depends_on' => [], 'plan_selectable' => false, 'description' => 'The menu, categories, deals and prices.'],
        'whatsapp_gateway' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp inbox', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['meta_cloud_api'], 'plan_selectable' => true, 'description' => 'The shared team inbox for customer chats.'],
        'baileys_gateway' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp Web (QR) connection', 'class' => self::CLASS_OPT_IN, 'depends_on' => [], 'plan_selectable' => false, 'description' => 'Connects a WhatsApp Web session; enabled per restaurant by the platform team only.'],
        'meta_cloud_api' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp Cloud API (Meta) connection', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => [], 'plan_selectable' => true, 'description' => 'The official WhatsApp Business connection.'],
        'ai_bot' => ['tier' => self::TIER_CORE, 'name' => 'WhatsApp AI assistant', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['meta_cloud_api', 'whatsapp_gateway', 'catalog_sync'], 'plan_selectable' => true, 'description' => 'The AI assistant that answers customers on WhatsApp.'],
        'analytics' => ['tier' => self::TIER_CORE, 'name' => 'Analytics', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => [], 'plan_selectable' => true, 'description' => 'Sales and customer reports.'],
        'knowledge_faqs' => ['tier' => self::TIER_CORE, 'name' => 'Knowledge and FAQs', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['ai_bot'], 'plan_selectable' => true, 'description' => 'Documents and FAQs the assistant answers from.'],
        'menu_flyer_processing' => ['tier' => self::TIER_CORE, 'name' => 'Menu flyers', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['catalog_sync'], 'plan_selectable' => true, 'description' => 'Upload menu flyers and send them to customers.'],
        'menu_image_import' => ['tier' => self::TIER_ADDON_CANDIDATE, 'name' => 'Menu import from image', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['catalog_sync'], 'plan_selectable' => true, 'description' => 'Photograph a printed menu or flyer; AI reads the items and prices for you to review before they are added.'],
        'table_ordering' => ['tier' => self::TIER_ADDON_CANDIDATE, 'name' => 'Table QR ordering', 'class' => self::CLASS_CONFIGURABLE, 'depends_on' => ['public_storefront'], 'plan_selectable' => true, 'description' => 'Guests order from a QR code at the table.'],
        'voice_ordering' => ['tier' => self::TIER_ADDON_CANDIDATE, 'name' => 'Voice-note ordering', 'class' => self::CLASS_INCLUDED, 'depends_on' => ['ai_bot'], 'plan_selectable' => false, 'description' => 'Not offered: the current assistant does not transcribe voice notes (it asks the customer to type), so there is nothing a plan could switch on or off and it is never advertised.'],
        'broadcast' => ['tier' => self::TIER_UNAVAILABLE, 'name' => 'WhatsApp broadcast campaigns', 'class' => self::CLASS_UNAVAILABLE, 'depends_on' => [], 'plan_selectable' => false, 'description' => 'Not available yet.'],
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

    public static function featureClass(string $feature): ?string
    {
        return self::FEATURES[$feature]['class'] ?? null;
    }

    /** @return list<string> */
    public static function dependenciesOf(string $feature): array
    {
        return self::FEATURES[$feature]['depends_on'] ?? [];
    }

    /**
     * Plan versions are immutable, so a version published before the public page became its own module still lists only web ordering or
     * Table QR ordering. The public page is therefore implied by either of them (never the other way round).
     *
     * @return list<string>
     */
    public static function impliedBy(string $feature): array
    {
        return match ($feature) {
            'public_storefront' => ['web_ordering', 'table_ordering'],
            // The WhatsApp connection and inbox were always part of every monthly plan; a version published before they became choices
            // that lists any WhatsApp feature keeps both.
            'meta_cloud_api' => ['whatsapp_gateway', 'ai_bot', 'order_placement', 'knowledge_faqs'],
            'whatsapp_gateway' => ['ai_bot', 'order_placement', 'knowledge_faqs'],
            default => [],
        };
    }

    /** A plan may OFFER the feature as a choice: configurable, implemented and explicitly released. */
    public static function isPlanSelectable(string $feature): bool
    {
        return self::featureClass($feature) === self::CLASS_CONFIGURABLE && self::isImplemented($feature)
            && (self::FEATURES[$feature]['plan_selectable'] ?? false) === true;
    }

    /** True when every monthly plan carries the feature whether or not it is listed (mandatory and included classes). */
    public static function isAlwaysIncluded(string $feature): bool
    {
        return self::isImplemented($feature) && in_array(self::featureClass($feature), [self::CLASS_MANDATORY, self::CLASS_INCLUDED], true);
    }

    /**
     * May the feature be named to customers (builder preview, public plans API)? Only implemented mandatory/configurable features.
     * `included` (voice ordering: the assistant does not transcribe voice notes), opt-in and unavailable ones are never advertised.
     */
    public static function isAdvertisable(string $feature): bool
    {
        return self::isImplemented($feature) && in_array(self::featureClass($feature), [self::CLASS_MANDATORY, self::CLASS_CONFIGURABLE], true);
    }

    /**
     * Why a feature cannot be chosen for a plan, from catalog data only (null when it is a choice or is simply always included).
     * Missing dependencies are a property of the selection, not of the feature; the editor derives those from `depends_on`.
     *
     * @return array{code: string, message: string}|null
     */
    public static function selectionBlocker(string $feature): ?array
    {
        if (! self::known($feature) || self::isPlanSelectable($feature)) {
            return null;
        }

        return match (self::featureClass($feature)) {
            self::CLASS_MANDATORY => null,
            self::CLASS_OPT_IN => ['code' => 'opt_in', 'message' => 'Opt-in: the platform team switches it on for individual restaurants. A plan never grants it.'],
            self::CLASS_UNAVAILABLE => ['code' => 'unavailable', 'message' => 'Not available: this has not been built yet.'],
            self::CLASS_INCLUDED => ['code' => 'not_offered', 'message' => 'Not offered: it is not available to customers yet, so no plan lists it.'],
            default => ['code' => 'not_yet_enforced', 'message' => 'Not yet enforced: this cannot be switched per plan until every place that uses it checks the plan.'],
        };
    }

    /** @return list<string> the choices a plan editor may offer */
    public static function selectableKeys(): array
    {
        return array_values(array_filter(self::keys(), fn (string $k) => self::isPlanSelectable($k)));
    }
}
