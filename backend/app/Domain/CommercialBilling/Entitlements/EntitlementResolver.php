<?php

namespace App\Domain\CommercialBilling\Entitlements;

use App\Domain\CommercialBilling\BillingModeService;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;

/**
 * The ONE place that decides whether a restaurant may use a feature (Phase 6, contract §2 and E-1..E-9). Business::hasFeature()
 * delegates here, so the API, the WhatsApp AI bot and its tools, queue workers and the dashboard feature flags all read the same
 * decision. The frontend only displays it; the backend enforces it.
 *
 * PAYG (prepaid) restaurants — canonical entitlements, never a plan, subscription tier or subscription expiry (S-5). Precedence:
 *   1. account not operational (pending / rejected / suspended)             → administratively_denied (source account)
 *   2. unknown or unimplemented feature                                     → unavailable (never enabled by the trial or anyone)
 *   3. an explicit SuperAdmin switch-off (feature_overrides enabled=false)  → administratively_denied
 *   4. an add-on candidate covered by a SELLABLE SKU (AddonCatalogService):
 *        trial active → trial;  else a paid period covering now → paid_addon;  else → not_purchased
 *   5. otherwise (core features, and add-on candidates without a sellable SKU) → core
 *   A SuperAdmin "force on" override does not grant a sellable add-on (there is no free-grant state); it is ignored for PAYG.
 *
 * The wallet is NOT an entitlement input. It only gates NEW paid WhatsApp AI orders (BusinessAccessPolicy admission floor),
 * and the exact per-order reservation stays authoritative (WalletOrderLifecycle).
 *
 * Legacy weekly restaurants keep their historical plan semantics (S-4) — the result of Business::legacyPlanHasFeature() —
 * expressed as states: allowed → core (source legacy_plan or admin_override), not allowed → not_purchased, an explicit
 * switch-off → administratively_denied. The only change for them: an unimplemented feature is unavailable for everyone.
 */
final class EntitlementResolver
{
    public const REASON_NOT_OPERATIONAL = 'ACCOUNT_NOT_OPERATIONAL';

    public const REASON_UNKNOWN = 'FEATURE_UNKNOWN';

    public const REASON_NOT_IMPLEMENTED = 'FEATURE_NOT_AVAILABLE';

    public const REASON_ADMIN_DISABLED = 'ADMIN_OVERRIDE_DISABLED';

    public const REASON_NOT_PURCHASED = 'ADDON_NOT_PURCHASED';

    public const REASON_NOT_IN_PLAN = 'FEATURE_NOT_IN_PLAN';

    public function __construct(
        private readonly BillingModeService $modes,
        private readonly AddonCatalogService $catalog,
    ) {}

    public function allows(Business $business, string $feature): bool
    {
        return $this->resolve($business, $feature)->allowed();
    }

    /** @return array<string, Entitlement> every catalog feature, keyed by feature */
    public function forBusiness(Business $business): array
    {
        $out = [];
        foreach (FeatureCatalog::keys() as $feature) {
            $out[$feature] = $this->resolve($business, $feature);
        }

        return $out;
    }

    public function isPaygCohort(Business $business): bool
    {
        return $business->exists && $this->modes->isPrepaid((string) $business->id);
    }

    public function resolve(Business $business, string $feature): Entitlement
    {
        return $this->isPaygCohort($business) ? $this->payg($business, $feature) : $this->legacy($business, $feature);
    }

    private function payg(Business $business, string $feature): Entitlement
    {
        if (! $business->is_active || ($business->approval_status ?? 'approved') !== 'approved') {
            return new Entitlement($feature, Entitlement::ADMINISTRATIVELY_DENIED, Entitlement::SOURCE_ACCOUNT, self::REASON_NOT_OPERATIONAL);
        }
        if (! FeatureCatalog::known($feature)) {
            return new Entitlement($feature, Entitlement::UNAVAILABLE, Entitlement::SOURCE_CATALOG, self::REASON_UNKNOWN);
        }
        if (! FeatureCatalog::isImplemented($feature)) {
            return new Entitlement($feature, Entitlement::UNAVAILABLE, Entitlement::SOURCE_CATALOG, self::REASON_NOT_IMPLEMENTED);
        }
        if ($this->explicitlyDisabled($business, $feature)) {
            return new Entitlement($feature, Entitlement::ADMINISTRATIVELY_DENIED, Entitlement::SOURCE_ADMIN_OVERRIDE, self::REASON_ADMIN_DISABLED);
        }

        $sku = $this->catalog->sellableFor($feature);
        if ($sku !== null) {
            if ($business->isTrialActive()) {
                return new Entitlement($feature, Entitlement::TRIAL, Entitlement::SOURCE_TRIAL, null, $sku->sku, $business->trial_ends_at?->toIso8601String());
            }
            $period = $this->activePeriod($business, $sku->sku);
            if ($period !== null) {
                return new Entitlement($feature, Entitlement::PAID_ADDON, Entitlement::SOURCE_ADDON_PURCHASE, null, $sku->sku, $period->period_ends_at->toIso8601String());
            }

            return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_ADDON_CATALOG, self::REASON_NOT_PURCHASED, $sku->sku);
        }

        // A period bought while the SKU was sellable stays honoured until it ends, even if sales are switched off later.
        foreach ($this->purchasedSkusCovering($business, $feature) as $period) {
            return new Entitlement($feature, Entitlement::PAID_ADDON, Entitlement::SOURCE_ADDON_PURCHASE, null, $period->sku, $period->period_ends_at->toIso8601String());
        }

        return new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_CATALOG);
    }

    private function legacy(Business $business, string $feature): Entitlement
    {
        if (FeatureCatalog::known($feature) && ! FeatureCatalog::isImplemented($feature)) {
            return new Entitlement($feature, Entitlement::UNAVAILABLE, Entitlement::SOURCE_CATALOG, self::REASON_NOT_IMPLEMENTED);
        }
        $override = $business->getFeatureOverride($feature);
        if ($override === false) {
            return new Entitlement($feature, Entitlement::ADMINISTRATIVELY_DENIED, Entitlement::SOURCE_ADMIN_OVERRIDE, self::REASON_ADMIN_DISABLED);
        }
        if ($override === true) {
            return new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_ADMIN_OVERRIDE);
        }

        return $business->legacyPlanHasFeature($feature)
            ? new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_LEGACY_PLAN)
            : new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_LEGACY_PLAN, self::REASON_NOT_IN_PLAN);
    }

    private function activePeriod(Business $business, string $sku): ?BusinessAddonPurchase
    {
        $now = now();

        return BusinessAddonPurchase::query()->where('business_id', $business->id)->where('sku', $sku)
            ->where('period_starts_at', '<=', $now)->where('period_ends_at', '>', $now)->orderByDesc('period_ends_at')->first();
    }

    /** @return iterable<BusinessAddonPurchase> active periods of SKUs whose purchased version covered the feature */
    private function purchasedSkusCovering(Business $business, string $feature): iterable
    {
        if (! FeatureCatalog::isAddonCandidate($feature)) {
            return [];
        }
        $now = now();

        return BusinessAddonPurchase::query()->where('business_addon_purchases.business_id', $business->id)
            ->where('period_starts_at', '<=', $now)->where('period_ends_at', '>', $now)
            ->join('addon_catalog_versions as v', 'v.id', '=', 'business_addon_purchases.catalog_version_id')
            ->orderByDesc('period_ends_at')->get(['business_addon_purchases.*', 'v.features as covered'])
            ->filter(fn ($p) => in_array($feature, (array) json_decode((string) $p->covered, true), true));
    }

    /** Only a deliberate SuperAdmin switch-off in feature_overrides; never something a legacy plan lacks. */
    private function explicitlyDisabled(Business $business, string $feature): bool
    {
        $metadata = $business->metadata;
        $override = is_array($metadata) ? ($metadata['feature_overrides'][$feature] ?? null) : null;
        if (is_array($override)) {
            return ($override['enabled'] ?? null) === false;
        }

        return $override !== null && ! (bool) $override;
    }
}
