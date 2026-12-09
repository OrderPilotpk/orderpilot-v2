<?php

namespace App\Domain\CommercialBilling\Plans;

use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Models\SubscriptionPlanVersion;

/**
 * The publish-time rules of a plan version. The same functions normalise a draft on save, so what is stored is already canonical:
 * features deduplicated, in catalog order, without the always-included keys (a plan never has to list what every plan includes).
 */
final class PlanValidator
{
    /**
     * @param  array<int, mixed>  $features
     * @return list<string>
     */
    public static function normaliseFeatures(array $features): array
    {
        $wanted = array_flip(array_filter($features, 'is_string'));

        return array_values(array_filter(
            FeatureCatalog::keys(),
            fn (string $key) => isset($wanted[$key]) && ! FeatureCatalog::isAlwaysIncluded($key),
        ));
    }

    /**
     * Throws PlanException with a stable code and structured details at the first broken rule (checked in a fixed order).
     */
    public function assertPublishable(SubscriptionPlanVersion $version): void
    {
        if (trim((string) $version->name) === '') {
            throw new PlanException('PLAN_NAME_REQUIRED', 'A customer-facing plan name is required.');
        }
        if (! is_int($version->price_minor) || $version->price_minor <= 0 || $version->currency !== 'PKR' || $version->interval !== 'month') {
            throw new PlanException('PLAN_PRICE_INVALID', 'The price must be a positive whole number of minor units (PKR, per month).');
        }

        $features = (array) $version->features;
        $notSelectable = array_values(array_filter($features, fn ($key) => ! is_string($key) || ! FeatureCatalog::isPlanSelectable($key)));
        if ($notSelectable !== []) {
            throw new PlanException('PLAN_FEATURE_NOT_SELECTABLE', 'Some features cannot be chosen for a plan.', 422, ['features' => $notSelectable]);
        }

        $missing = [];
        foreach ($features as $key) {
            $requires = array_values(array_filter(
                FeatureCatalog::dependenciesOf($key),
                fn (string $dep) => ! in_array($dep, $features, true) && ! FeatureCatalog::isAlwaysIncluded($dep),
            ));
            if ($requires !== []) {
                $missing[] = ['feature' => $key, 'requires' => $requires];
            }
        }
        if ($missing !== []) {
            throw new PlanException('PLAN_FEATURE_DEPENDENCY_MISSING', 'Some chosen features need other features that are not part of the plan.', 422, ['missing' => $missing]);
        }

        $badLimits = [];
        foreach ((array) $version->limits as $key => $value) {
            if (! is_string($key) || ! LimitCatalog::isSelectable($key) || ! LimitCatalog::validValue($key, $value)) {
                $badLimits[] = $key;
            }
        }
        if ($badLimits !== []) {
            throw new PlanException('PLAN_LIMIT_INVALID', 'A limit is not registered, not available to choose, or out of range.', 422, ['limits' => $badLimits]);
        }
    }
}
