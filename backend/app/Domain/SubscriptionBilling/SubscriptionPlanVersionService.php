<?php

namespace App\Domain\SubscriptionBilling;

use App\Models\Plan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class SubscriptionPlanVersionService
{
    /** @param array{price_minor:int,currency:string,staff_limit:int,features_snapshot:array<string,mixed>} $terms */
    public function create(string $planId, array $terms, CarbonInterface $effectiveFrom, string $reason, ?CarbonInterface $effectiveUntil = null, ?string $actorId = null): SubscriptionPlanVersion
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500 || ! is_int($terms['price_minor'] ?? null) || $terms['price_minor'] < 0 || ! is_int($terms['staff_limit'] ?? null) || $terms['staff_limit'] < 0 || ! is_array($terms['features_snapshot'] ?? null) || ! preg_match('/^[A-Z]{3}$/', (string) ($terms['currency'] ?? ''))) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_VERSION_INVALID: Immutable minor-unit terms, currency, staff limit, features, and reason are required.');
        }
        if ($effectiveUntil !== null && $effectiveUntil->lessThanOrEqualTo($effectiveFrom)) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_VERSION_PERIOD_INVALID: effective_until must be after effective_from.');
        }
        return DB::transaction(function () use ($planId, $terms, $effectiveFrom, $effectiveUntil, $reason, $actorId): SubscriptionPlanVersion {
            Plan::query()->whereKey($planId)->lockForUpdate()->firstOrFail();
            $overlap = SubscriptionPlanVersion::query()->where('plan_id', $planId)
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $effectiveFrom));
            if ($effectiveUntil !== null) { $overlap->where('effective_from', '<', $effectiveUntil); }
            if ($overlap->exists()) { throw new LogicException('SUBSCRIPTION_PLAN_VERSION_OVERLAP: Effective plan version periods cannot overlap.'); }
            $version = ((int) SubscriptionPlanVersion::query()->where('plan_id', $planId)->max('version')) + 1;
            return SubscriptionPlanVersion::create([...$terms, 'plan_id'=>$planId, 'version'=>$version, 'effective_from'=>$effectiveFrom, 'effective_until'=>$effectiveUntil, 'created_by'=>$actorId, 'reason'=>$reason]);
        });
    }

    /** @param array{price_minor:int,currency:string,staff_limit:int,features_snapshot:array<string,mixed>} $terms */
    public function supersedeOpenEnded(string $planId, array $terms, CarbonInterface $effectiveFrom, string $reason, ?string $actorId = null): SubscriptionPlanVersion
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500 || ! is_int($terms['price_minor'] ?? null) || $terms['price_minor'] < 0 || ! is_int($terms['staff_limit'] ?? null) || $terms['staff_limit'] < 0 || ! is_array($terms['features_snapshot'] ?? null) || ! preg_match('/^[A-Z]{3}$/', (string) ($terms['currency'] ?? ''))) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_VERSION_INVALID: Immutable minor-unit terms, currency, staff limit, features, and reason are required.');
        }

        return DB::transaction(function () use ($planId, $terms, $effectiveFrom, $reason, $actorId): SubscriptionPlanVersion {
            $plan = Plan::query()->whereKey($planId)->lockForUpdate()->firstOrFail();
            if (! $plan->is_active) {
                throw new LogicException('SUBSCRIPTION_PLAN_ARCHIVED: Archived plans cannot receive new versions.');
            }
            $current = SubscriptionPlanVersion::query()->where('plan_id', $planId)->whereNull('effective_until')->orderByDesc('effective_from')->lockForUpdate()->first();
            if ($current === null || $effectiveFrom->lessThanOrEqualTo($current->effective_from)) {
                throw new LogicException('SUBSCRIPTION_PLAN_VERSION_SUPERSESSION_INVALID: An earlier open-ended version is required.');
            }

            // Only the open-ended boundary changes; historical price/features snapshots remain untouched.
            DB::table('subscription_plan_versions')->where('id', $current->id)->update(['effective_until' => $effectiveFrom, 'updated_at' => now()]);
            $version = ((int) SubscriptionPlanVersion::query()->where('plan_id', $planId)->max('version')) + 1;

            return SubscriptionPlanVersion::create([...$terms, 'plan_id'=>$planId, 'version'=>$version, 'effective_from'=>$effectiveFrom, 'effective_until'=>null, 'created_by'=>$actorId, 'reason'=>$reason]);
        });
    }
}
