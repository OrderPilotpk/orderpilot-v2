<?php

namespace App\Domain\CommercialBilling\Plans;

use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;

/** The only place that shapes plans for the SuperAdmin and public APIs (see docs/billing/PLAN_BUILDER_API.md). */
final class PlanPresenter
{
    /** @return array<string, mixed> */
    public static function catalog(): array
    {
        $features = [];
        foreach (FeatureCatalog::FEATURES as $key => $def) {
            $features[] = [
                'key' => $key, 'label' => $def['name'], 'description' => $def['description'], 'class' => $def['class'],
                'depends_on' => $def['depends_on'], 'plan_selectable' => FeatureCatalog::isPlanSelectable($key),
                'always_included' => FeatureCatalog::isAlwaysIncluded($key), 'implemented' => FeatureCatalog::isImplemented($key),
                // Customer-visible only when true: the builder preview and the public API never name a feature that is not advertisable.
                'advertised' => FeatureCatalog::isAdvertisable($key),
                // Why the feature cannot be chosen for a plan ({code, message}, from catalog data) or null.
                'unavailable_reason' => FeatureCatalog::selectionBlocker($key),
            ];
        }
        $limits = [];
        foreach (LimitCatalog::LIMITS as $key => $def) {
            $limits[] = ['key' => $key, 'label' => $def['label'], 'description' => $def['description'], 'unit' => $def['unit'], 'min' => $def['min'], 'max' => $def['max'], 'selectable' => $def['selectable']];
        }

        return ['currency' => 'PKR', 'interval' => 'month', 'publication_enabled' => (bool) config('commercial_billing.monthly.plan_publication_enabled'), 'features' => $features, 'limits' => $limits];
    }

    /** @return array<string, mixed> */
    public static function version(SubscriptionPlanVersion $v): array
    {
        return [
            'id' => $v->id, 'version' => $v->version, 'name' => $v->name, 'description' => $v->description, 'price_minor' => $v->price_minor,
            'currency' => $v->currency, 'interval' => $v->interval, 'features' => array_values((array) $v->features), 'limits' => (object) (array) $v->limits,
            'status' => $v->status, 'published_at' => $v->published_at?->toIso8601String(), 'change_reason' => $v->change_reason,
            'subscribers' => null,   // subscriptions do not exist until Phase 3: "not tracked yet", never a made-up zero
        ];
    }

    /** @return array<string, mixed> */
    public static function plan(SubscriptionPlan $plan, bool $withVersions = false): array
    {
        $versions = $plan->versions()->get();
        $current = $versions->firstWhere('status', SubscriptionPlanVersion::STATUS_PUBLISHED);
        $draft = $versions->firstWhere('status', SubscriptionPlanVersion::STATUS_DRAFT);
        $out = [
            'id' => $plan->id, 'slug' => $plan->slug, 'internal_name' => $plan->internal_name, 'status' => $plan->status, 'visibility' => $plan->visibility,
            'display_order' => $plan->display_order, 'is_recommended' => $plan->is_recommended,
            'current_version' => $current ? self::version($current) : null, 'draft_version' => $draft ? self::version($draft) : null,
            'subscribers' => null, 'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
        if ($withVersions) {
            $out['versions'] = $versions->map(fn (SubscriptionPlanVersion $v) => self::version($v))->values()->all();
        }

        return $out;
    }

    /**
     * The public shape: only the published current version of a published public plan, labels from the catalog, never internal fields.
     *
     * @return array<string, mixed>
     */
    public static function publicPlan(SubscriptionPlan $plan, SubscriptionPlanVersion $v): array
    {
        $included = array_values(array_filter(FeatureCatalog::keys(), fn (string $key) => FeatureCatalog::isAdvertisable($key)
            && (FeatureCatalog::isAlwaysIncluded($key) || in_array($key, (array) $v->features, true))));   // voice, opt-in and unavailable features are never advertised
        $limits = [];
        foreach ((array) $v->limits as $key => $value) {
            if (LimitCatalog::known($key)) {
                $limits[] = ['key' => $key, 'label' => LimitCatalog::LIMITS[$key]['label'], 'value' => (int) $value, 'unit' => LimitCatalog::LIMITS[$key]['unit']];
            }
        }

        return [
            'slug' => $plan->slug, 'version' => $v->version, 'name' => $v->name, 'description' => $v->description,
            'price' => ['amount_minor' => (int) $v->price_minor, 'currency' => $v->currency, 'interval' => $v->interval],
            'features' => array_map(fn (string $key) => ['key' => $key, 'label' => FeatureCatalog::FEATURES[$key]['name']], $included),
            'limits' => $limits, 'is_recommended' => $plan->is_recommended, 'display_order' => $plan->display_order,
        ];
    }
}
