<?php

namespace App\Domain\CommercialBilling\Entitlements;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatus;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Models\BusinessCommercialModel;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\BusinessFeatureGrant;

/**
 * The ONE place that decides whether a restaurant may use a feature (Phase 6, contract §2 and E-1..E-9). Business::hasFeature()
 * delegates here, so the API, the WhatsApp AI bot and its tools, queue workers and the dashboard feature flags all read the same
 * decision. The frontend only displays it; the backend enforces it.
 *
 * PAYG (prepaid) restaurants — canonical entitlements, never a plan, subscription tier or subscription expiry (S-5). Precedence:
 *   1. account not operational (pending / rejected / suspended)             → administratively_denied (source account)
 *   2. unknown or unimplemented feature                                     → unavailable (never enabled by the trial or anyone)
 *   3. an explicit SuperAdmin switch-off (feature_overrides enabled=false)  → administratively_denied
 *   4. an add-on candidate: a sellable SKU covers it and the trial is active → trial; else an active paid period whose
 *      PURCHASED catalog version covers it → paid_addon (any SKU; honoured until it ends, even after sales stop or the SKU
 *      is retired); else a sellable SKU covers it → not_purchased
 *   5. otherwise (core features, and add-on candidates without a sellable SKU) → core
 *   A SuperAdmin "force on" override does not grant a sellable add-on (there is no free-grant state); it is ignored for PAYG.
 *
 * The WhatsApp Web (QR / Baileys) connection is the one OPT-IN feature (owner decision 5 Dec 2026): Meta Cloud API is the default for every
 * restaurant, and baileys_gateway is allowed only where a SuperAdmin explicitly switched it ON (feature_overrides enabled=true), for
 * both cohorts. Nothing else (plan, trial, core catalog) grants it.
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

    public const REASON_OPT_IN = 'ADMIN_OPT_IN_REQUIRED';

    /** A monthly subscription that is expired or cancelled (spec §10.1 step 6): the plan no longer applies. */
    public const REASON_SUBSCRIPTION_INACTIVE = 'SUBSCRIPTION_INACTIVE';

    /** A feature the plan lists whose WhatsApp connection or inbox is not available (switched off, or not in the plan). */
    public const REASON_DEPENDENCY_UNMET = 'FEATURE_DEPENDENCY_UNMET';

    /** Features that are off until a SuperAdmin explicitly switches them on for a restaurant. */
    public const OPT_IN_FEATURES = ['baileys_gateway'];

    private const WHATSAPP_FOUNDATION = ['meta_cloud_api', 'whatsapp_gateway'];

    public function __construct(
        private readonly BillingModeService $modes,
        private readonly AddonCatalogService $catalog,
        private readonly PlanEntitlementSource $plans,
        private readonly ?SubscriptionStatusReader $subscriptions = null,
    ) {}

    public function allows(Business $business, string $feature): bool
    {
        return $this->resolve($business, $feature)->allowed();
    }

    /** @return array<string, Entitlement> every catalog feature, keyed by feature */
    public function forBusiness(Business $business): array
    {
        $out = [];
        $context = $business->exists && $this->modes->modelOrNull((string) $business->id) === BusinessCommercialModel::MODEL_MONTHLY ? $this->monthlyContext($business) : null;
        foreach (FeatureCatalog::keys() as $feature) {
            $out[$feature] = $context !== null ? $this->monthly($business, $feature, $context) : $this->resolve($business, $feature);
        }

        return $out;
    }

    /**
     * What the restaurant's own dashboard may list: every feature, except an opt-in one (WhatsApp Web) that was not switched on for it.
     * Such a feature is never advertised to the restaurant; SuperAdmin screens use forBusiness() and still see it.
     *
     * @return array<string, Entitlement>
     */
    public function visibleTo(Business $business): array
    {
        return array_filter($this->forBusiness($business), fn (Entitlement $e) => $e->allowed() || ! in_array($e->feature, self::OPT_IN_FEATURES, true)
            || ! (bool) config('services.baileys.requires_opt_in', true));
    }

    public function isPaygCohort(Business $business): bool
    {
        return $business->exists && $this->modes->isPrepaid((string) $business->id);
    }

    public function resolve(Business $business, string $feature): Entitlement
    {
        if (! $business->exists) {
            return $this->legacy($business, $feature);
        }

        return match ($this->modes->modelOrNull((string) $business->id)) {
            BusinessCommercialModel::MODEL_PAYG => $this->payg($business, $feature),
            BusinessCommercialModel::MODEL_MONTHLY => $this->monthly($business, $feature),
            default => $this->legacy($business, $feature),
        };
    }

    /**
     * A monthly restaurant. With a plan (the Phase 3 source) the pinned plan version decides; without one (Phase 2: no subscriptions
     * exist) the degraded compatibility answer applies. Fixed order, as for PAYG up to the entitlement step: account, catalog,
     * administrative switch-off, opt-in, then the plan. A plan can never grant an unavailable or opt-in feature, and an administrative
     * switch-off always wins. Mandatory and included features need no plan entry.
     */
    private function monthly(Business $business, string $feature, ?array $context = null): Entitlement
    {
        $context ??= $this->monthlyContext($business);
        $planFeatures = $context['features'];
        $status = $context['status'];
        if ($planFeatures === null) {
            return $this->monthlyCompatibility($business, $feature);
        }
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
        if ($this->optInMissing($business, $feature)) {
            return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_CATALOG, self::REASON_OPT_IN);
        }
        if (FeatureCatalog::featureClass($feature) === FeatureCatalog::CLASS_OPT_IN) {
            return new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_ADMIN_OVERRIDE);   // switched on by SuperAdmin: optInMissing passed
        }
        if (FeatureCatalog::featureClass($feature) === FeatureCatalog::CLASS_MANDATORY && FeatureCatalog::isImplemented($feature)) {
            return new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_MONTHLY_PLAN);    // step 5: stays open after expiry (§10.3)
        }
        if ($status !== null && $status->inactive() && in_array($feature, self::WHATSAPP_FOUNDATION, true)
            && (in_array($feature, $planFeatures, true) || array_intersect(FeatureCatalog::impliedBy($feature), $planFeatures) !== [])) {
            // Contract MA-3: after expiry the human inbox stays available (read, reply, take over) for a plan that included the WhatsApp
            // connection and inbox. The AI, new WhatsApp orders and every other paid module stop (the branch below). A plan that never
            // included WhatsApp has no inbox to keep.
            return new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_MONTHLY_PLAN);
        }
        if ($status !== null && $status->inactive()) {
            // Step 6: an expired or cancelled subscription (not covered, past any grace) loses the plan, and a grant cannot revive it.
            return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_MONTHLY_PLAN, self::REASON_SUBSCRIPTION_INACTIVE);
        }
        if (FeatureCatalog::isAlwaysIncluded($feature) || in_array($feature, $planFeatures, true) || array_intersect(FeatureCatalog::impliedBy($feature), $planFeatures) !== []) {
            // The WhatsApp connection and inbox carry everything that runs on them: without them (not in the plan, or switched off by
            // OrderPilot) the AI, ordering and knowledge cannot run either, whatever the plan lists.
            foreach (array_intersect(FeatureCatalog::dependenciesOf($feature), self::WHATSAPP_FOUNDATION) as $dependency) {
                if (! $this->monthly($business, $dependency, $context)->allowed()) {
                    return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_MONTHLY_PLAN, self::REASON_DEPENDENCY_UNMET);
                }
            }

            return new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_MONTHLY_PLAN);
        }
        if ($status !== null && isset($context['grants'][$feature]) && FeatureCatalog::isPlanSelectable($feature)
            && $this->dependenciesEntitled($business, $feature, $context)) {
            return new Entitlement($feature, Entitlement::ADMIN_GRANTED, Entitlement::SOURCE_ADMIN_GRANT, null, null, $context['grants'][$feature]);   // step 8
        }

        return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_MONTHLY_PLAN, self::REASON_NOT_IN_PLAN);
    }

    /**
     * Everything the monthly branch reads, fetched once per resolution (or once per forBusiness() call).
     *
     * @return array{features: list<string>|null, status: SubscriptionStatus|null, grants: array<string, string>}
     */
    private function monthlyContext(Business $business): array
    {
        return EntitlementSnapshot::remember('monthly-context:'.$business->id, fn () => $this->loadMonthlyContext($business));
    }

    /** @return array{features: list<string>|null, status: SubscriptionStatus|null, grants: array<string, string>} */
    private function loadMonthlyContext(Business $business): array
    {
        $features = $this->plans->featuresFor($business);
        $status = $features === null ? null : ($this->subscriptions ?? app(SubscriptionStatusReader::class))->statusFor($business);
        $grants = [];
        if ($status !== null) {
            foreach (BusinessFeatureGrant::query()->where('business_id', $business->id)->whereNull('revoked_at')->where('expires_at', '>', now())->get() as $grant) {
                $grants[$grant->feature_key] = $grant->expires_at->toIso8601String();     // expiry is evaluated at read time: expired rows are inert
            }
        }

        return ['features' => $features, 'status' => $status, 'grants' => $grants];
    }

    /** A grant works only when every dependency of the feature is itself entitled (spec §7.5). */
    private function dependenciesEntitled(Business $business, string $feature, array $context): bool
    {
        foreach (FeatureCatalog::dependenciesOf($feature) as $dependency) {
            if (! $this->monthly($business, $dependency, $context)->allowed()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The degraded-but-safe answer for a monthly restaurant in a build that does not enforce plans (the Phase 1 rollback floor).
     * It is NOT a customer access policy: it opens ordinary features only, and every restriction that is not about money still
     * applies exactly as for PAYG: not approved or suspended, an unknown or unavailable feature, an explicit SuperAdmin switch-off, and
     * an opt-in feature that was never switched on. Nothing is billed and no plan is consulted.
     */
    private function monthlyCompatibility(Business $business, string $feature): Entitlement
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
        if ($this->optInMissing($business, $feature)) {
            return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_CATALOG, self::REASON_OPT_IN);
        }

        return new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_MONTHLY_COMPATIBILITY);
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
        if ($this->optInMissing($business, $feature)) {
            return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_CATALOG, self::REASON_OPT_IN);
        }

        if (FeatureCatalog::isAddonCandidate($feature)) {
            $sellable = $this->catalog->sellableFor($feature);
            if ($sellable !== null && $business->isTrialActive()) {
                return new Entitlement($feature, Entitlement::TRIAL, Entitlement::SOURCE_TRIAL, null, $sellable->sku, $business->trial_ends_at?->toIso8601String());
            }
            // Paid coverage is decided by the catalog version each period was PURCHASED under, never by the SKU's latest
            // version: a later version that adds a feature does not grant it to an older purchase, and one that drops a feature
            // does not take it away. A period stays honoured until it ends even if sales are switched off or the SKU retired.
            $period = $this->purchasedPeriodCovering($business, $feature);
            if ($period !== null) {
                return new Entitlement($feature, Entitlement::PAID_ADDON, Entitlement::SOURCE_ADDON_PURCHASE, null, $period->sku, $period->period_ends_at->toIso8601String());
            }
            if ($sellable !== null) {
                return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_ADDON_CATALOG, self::REASON_NOT_PURCHASED, $sellable->sku);
            }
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
        if ($override !== true && (bool) config('services.baileys.requires_opt_in', true) && in_array($feature, self::OPT_IN_FEATURES, true)) {
            return new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_LEGACY_PLAN, self::REASON_OPT_IN);
        }
        if ($override === true) {
            return new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_ADMIN_OVERRIDE);
        }

        return $business->legacyPlanHasFeature($feature)
            ? new Entitlement($feature, Entitlement::CORE, Entitlement::SOURCE_LEGACY_PLAN)
            : new Entitlement($feature, Entitlement::NOT_PURCHASED, Entitlement::SOURCE_LEGACY_PLAN, self::REASON_NOT_IN_PLAN);
    }

    /** The active paid period (latest ending first) whose purchased catalog version covers the feature, or null. */
    private function purchasedPeriodCovering(Business $business, string $feature): ?BusinessAddonPurchase
    {
        $now = now();
        // One read of the restaurant's active paid periods (with the catalog version each was purchased under); the feature is matched in memory.
        $active = EntitlementSnapshot::remember('addon-purchases:'.$business->id, fn () => BusinessAddonPurchase::query()->where('business_addon_purchases.business_id', $business->id)
            ->where('period_starts_at', '<=', $now)->where('period_ends_at', '>', $now)
            ->join('addon_catalog_versions as v', 'v.id', '=', 'business_addon_purchases.catalog_version_id')
            ->orderByDesc('period_ends_at')->orderBy('business_addon_purchases.sku')->get(['business_addon_purchases.*', 'v.features as covered']));

        return $active->first(fn ($p) => in_array($feature, (array) json_decode((string) $p->covered, true), true));
    }

    /** An opt-in feature with no explicit SuperAdmin switch-ON. */
    private function optInMissing(Business $business, string $feature): bool
    {
        return (bool) config('services.baileys.requires_opt_in', true)
            && in_array($feature, self::OPT_IN_FEATURES, true) && $business->getFeatureOverride($feature) !== true;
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
