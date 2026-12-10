<?php

namespace App\Domain\Agent\Integration;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource;
use App\Domain\CommercialBilling\Plans\LimitCatalog;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The per-plan `ai_daily_runs` limit (spec 7.4).
 *
 * One unit = one bot turn that passed the gate and was started (the reservation is made immediately before the bot runs). A turn
 * that later fails, and every retry of a job (each retry is a new run), reserves its own unit; a refused turn reserves nothing.
 * The day is the business-local calendar day (`businesses.timezone`, default Asia/Karachi, the same clock as AgentUsageLimits),
 * so the counter resets at business-local midnight simply because the next local date is a new row.
 *
 * Only a monthly restaurant whose plan carries the limit is ever counted. PAYG and legacy restaurants, and monthly restaurants
 * without the limit, never touch the counter and keep only the platform safety limit (agent.limits.business_daily_turns), which
 * stays a floor: effective limit = min(platform, plan), the platform half being enforced by AgentUsageLimits::businessBudgetReached.
 */
class AiDailyRunQuota
{
    public const KEY = 'ai_daily_runs';

    public function __construct(
        private readonly PlanEntitlementSource $plans,
        private readonly BillingModeService $modes,
    ) {}

    /** The plan's daily limit, or null when none applies (not monthly, no plan, no such limit, or an invalid stored value). */
    public function planLimit(Business $business): ?int
    {
        if (! $business->exists || $this->modes->modelOrNull((string) $business->id) !== BusinessCommercialModel::MODEL_MONTHLY) {
            return null;
        }
        $value = $this->plans->limitsFor($business)[self::KEY] ?? null;

        return is_int($value) && LimitCatalog::validValue(self::KEY, $value) ? $value : null;
    }

    public function platformLimit(): ?int
    {
        $limit = (int) Config::get('agent.limits.business_daily_turns', 0);

        return $limit > 0 ? $limit : null;
    }

    /** min(platform, plan); null when neither applies. */
    public function effectiveLimit(Business $business): ?int
    {
        $limits = array_filter([$this->platformLimit(), $this->planLimit($business)], fn ($l) => $l !== null);

        return $limits ? min($limits) : null;
    }

    public function localNow(Business $business): Carbon
    {
        try {
            return Carbon::now($business->timezone ?: 'Asia/Karachi');
        } catch (\Throwable) {
            return Carbon::now('Asia/Karachi');
        }
    }

    public function localDate(Business $business): string
    {
        return $this->localNow($business)->toDateString();
    }

    /**
     * Atomically takes one unit. True when the business has no plan limit (nothing to count) or a unit was taken; false when the
     * limit is reached, in which case nothing was consumed. Safe under concurrent workers: the conditional UPDATE re-checks the
     * limit under the row lock, so the counter can never pass the limit.
     */
    public function reserve(Business $business): bool
    {
        $limit = $this->planLimit($business);
        if ($limit === null) {
            return true;
        }

        $date = $this->localDate($business);
        $now = now();
        DB::table('ai_daily_usage_counters')->insertOrIgnore([
            'business_id' => $business->id, 'local_date' => $date, 'runs' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return DB::table('ai_daily_usage_counters')
            ->where('business_id', $business->id)->where('local_date', $date)->where('runs', '<', $limit)
            ->update(['runs' => DB::raw('runs + 1'), 'updated_at' => $now]) === 1;
    }

    public function usedToday(Business $business): int
    {
        return (int) DB::table('ai_daily_usage_counters')->where('business_id', $business->id)->where('local_date', $this->localDate($business))->value('runs');
    }

    /**
     * Owner-facing read model. `applies` is false for restaurants without a plan limit; they are never shown a number or "unlimited".
     *
     * @return array{applies: bool, limit: int|null, used_today: int|null, remaining: int|null, resets_at: string|null, timezone: string|null}
     */
    public function snapshot(Business $business): array
    {
        $plan = $this->planLimit($business);
        if ($plan === null) {
            return ['applies' => false, 'limit' => null, 'used_today' => null, 'remaining' => null, 'resets_at' => null, 'timezone' => null];
        }
        $used = $this->usedToday($business);
        $now = $this->localNow($business);

        return [
            'applies' => true,
            'limit' => $plan,
            'used_today' => $used,
            'remaining' => max(0, $plan - $used),
            'resets_at' => $now->copy()->addDay()->startOfDay()->toIso8601String(),
            'timezone' => $now->getTimezone()->getName(),
        ];
    }
}
