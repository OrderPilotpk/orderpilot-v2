<?php

namespace App\Domain\CommercialBilling\Subscriptions\Upgrades;

use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Plans\PlanPresenter;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;

/**
 * Which published public plans unlock a feature, computed from the published plan data (never a fixed list), so a new or edited package
 * is recommended the moment it is published. Nothing is returned while plan publication is off.
 */
final class UpgradeRecommendations
{
    /** "No particular feature": every published public plan (the Change plan window on the Billing page). */
    public const ANY = 'plan_change';

    /** @return list<array<string, mixed>> the public shape of each plan that includes the feature and its dependencies, cheapest first */
    public function forFeature(string $feature, ?string $currentVersionId = null): array
    {
        if (($feature !== self::ANY && ! FeatureCatalog::isPlanSelectable($feature)) || ! (bool) config('commercial_billing.monthly.plan_publication_enabled')) {
            return [];
        }
        $plans = SubscriptionPlan::query()->where('status', SubscriptionPlan::STATUS_PUBLISHED)->where('visibility', SubscriptionPlan::VISIBILITY_PUBLIC)->get();
        $versions = SubscriptionPlanVersion::query()->whereIn('id', $plans->pluck('current_version_id')->filter())
            ->where('status', SubscriptionPlanVersion::STATUS_PUBLISHED)->get()->keyBy('id');
        $out = [];
        foreach ($plans as $plan) {
            $v = $versions->get($plan->current_version_id);
            if ($v === null || ($feature !== self::ANY && ! self::unlocks((array) $v->features, $feature))) {
                continue;
            }
            $out[] = PlanPresenter::publicPlan($plan, $v) + ['plan_id' => $plan->id, 'plan_version_id' => $v->id, 'is_current' => $v->id === $currentVersionId];
        }
        usort($out, fn (array $a, array $b) => [$a['price']['amount_minor'], $a['slug']] <=> [$b['price']['amount_minor'], $b['slug']]);

        return $out;
    }

    /** True when the plan's feature list covers the feature and every dependency it needs (directly, implied, or always included). */
    public static function unlocks(array $planFeatures, string $feature): bool
    {
        $has = fn (string $f) => FeatureCatalog::isAlwaysIncluded($f) || in_array($f, $planFeatures, true) || array_intersect(FeatureCatalog::impliedBy($f), $planFeatures) !== [];
        if (! $has($feature)) {
            return false;
        }
        foreach (FeatureCatalog::dependenciesOf($feature) as $dep) {
            if (! $has($dep)) {
                return false;
            }
        }

        return true;
    }
}
