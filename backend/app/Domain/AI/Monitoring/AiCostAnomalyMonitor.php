<?php

namespace App\Domain\AI\Monitoring;

use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\CommercialBilling\Contribution\AiProviderCostLedger;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * INTERNAL, READ-ONLY detection of unusual managed-AI provider cost, for the platform owner's existing alert email (BotAlertService).
 *
 * What it is NOT: it never limits, delays, blocks or reroutes a provider call, never touches a restaurant's AI availability,
 * never charges anyone, never writes a row, and is never called from the request path (only from the scheduled `bot:alert`).
 *
 * What it reads: the per-call ledger `ai_provider_calls` only — the same rows, and the same call classification
 * (AiProviderCostLedger::bucketOf), that the restaurant contribution report uses. Costs are OrderPilot's ESTIMATE (provider USD
 * price × the FX snapshot of the call), never invoice-verified, and every message says so. Only RESOLVED calls (USD and PKR both
 * known) are ever summed into a cost; unpriced, unconverted and unmetered calls are counted and reported separately and are never
 * turned into an amount. BYOK calls (the restaurant pays its own provider) are excluded.
 *
 * Three signals, each with its own false-positive protections (documented in docs/billing/AI_COST_MONITORING.md):
 *   1. spike      a restaurant's resolved cost in the last window is far above the busiest comparable hour of its own past week
 *   2. unresolved too large a share of recent managed calls has no resolved cost (pricing/FX/metering gap)
 *   3. run loop   a single AI run made an implausible number of provider calls in the window
 */
class AiCostAnomalyMonitor
{
    /** AiProviderCostLedger::bucketOf() === 'resolved', in SQL (managed calls only; the ledger returns "byok" first). */
    private const RESOLVED_SQL = "metering_state = 'finalized' AND cost_status = 'calculated' AND provider_cost_usd IS NOT NULL AND provider_cost_pkr IS NOT NULL";

    /** Everything the ledger does not file under "no_usage": a finalized call with cost_status 'no_usage' is a genuine zero. */
    private const COUNTED_SQL = "NOT (metering_state = 'finalized' AND cost_status = 'no_usage')";

    public function __construct(private readonly AiProviderCostLedger $ledger) {}

    /** @return array<string, string> alert code => plain-language message (same shape as BotAlertService::problems()) */
    public function problems(?CarbonImmutable $now = null): array
    {
        if (! config('alerts.ai_cost.enabled')) {
            return [];
        }
        $now ??= CarbonImmutable::now();

        return $this->spikes($now) + $this->unresolved($now) + $this->runLoops($now);
    }

    // ---- 1. spike --------------------------------------------------------------------------------------------------------

    /** @return array<string, string> */
    private function spikes(CarbonImmutable $now): array
    {
        $cfg = $this->cfg();
        $windowStart = $now->subMinutes($cfg['window_minutes']);

        // Window rows (bounded: one window of managed calls), classified by the contribution ledger itself.
        $window = [];
        foreach ($this->managedCalls($windowStart, $now)->lazyById(1000) as $call) {
            $business = (string) $call->business_id;
            $row = $window[$business] ??= ['calls' => 0, 'resolved' => '0', 'unresolved_calls' => 0];
            $row['calls']++;
            $bucket = $this->ledger->bucketOf($call);
            if ($bucket === 'resolved') {
                $row['resolved'] = DecimalMath::add($row['resolved'], (string) $call->provider_cost_pkr);
            } elseif (in_array($bucket, ['unconverted', 'unpriced', 'metering_incomplete'], true)) {
                $row['unresolved_calls']++;
            }
            $window[$business] = $row;
        }

        // Candidates: enough calls in the window to mean anything, and a resolved cost to compare. Highest cost first, capped.
        $candidates = collect($window)
            ->filter(fn (array $r) => $r['calls'] >= $cfg['min_window_calls'] && bccomp($r['resolved'], '0', 12) > 0)
            ->sortByDesc(fn (array $r) => $r['resolved'])
            ->take($cfg['max_candidates']);

        $out = [];
        foreach ($candidates as $businessId => $row) {
            $baseline = $this->baseline((string) $businessId, $windowStart, $now, $cfg);
            if ($baseline === null) {
                continue; // no established history: a new or quiet restaurant is never judged against nothing
            }
            $threshold = DecimalMath::multiply($baseline['peak_hour_pkr'], (string) $cfg['spike_multiplier']);
            if (bccomp($row['resolved'], $threshold, 12) <= 0) {
                continue;
            }
            $out['ai_cost_spike:'.$businessId] = sprintf(
                'AI cost spike for %s: about PKR %s of resolved estimated provider cost in the last %d minutes (%d managed calls), against a busiest comparable hour of PKR %s in the past %d days. Estimate from OrderPilot\'s rate card and FX snapshots, not an invoice. %s',
                $this->name($businessId), $this->money($row['resolved']), $cfg['window_minutes'], $row['calls'], $this->money($baseline['peak_hour_pkr']), $cfg['baseline_days'],
                $row['unresolved_calls'] > 0 ? "{$row['unresolved_calls']} more call(s) in the window have no resolved cost yet and are NOT included." : '',
            );
        }

        return $out;
    }

    /**
     * The restaurant's own history before the window: the busiest hour's resolved cost, or null while the history is too thin to
     * judge (fewer than `min_baseline_hours` distinct hours with managed calls).
     *
     * @param  array<string, mixed>  $cfg
     * @return array{peak_hour_pkr: string, hours: int}|null
     */
    private function baseline(string $businessId, CarbonImmutable $windowStart, CarbonImmutable $now, array $cfg): ?array
    {
        // One grouped read (hour buckets), not the rows. The "resolved" condition is AiProviderCostLedger::bucketOf()'s, in SQL
        // (finalized metering, cost calculated, USD and PKR both known); a test keeps the two in step.
        $hour = $this->hourBucket();
        $rows = $this->managedCalls($now->subDays($cfg['baseline_days']), $windowStart)->toBase()->reorder()->select([])
            ->where('business_id', $businessId)
            ->selectRaw("{$hour} as bucket, SUM(CASE WHEN ".self::RESOLVED_SQL.' THEN provider_cost_pkr ELSE 0 END) as resolved_pkr')
            ->groupBy(DB::raw($hour))->get();

        if ($rows->count() < $cfg['min_baseline_hours']) {
            return null;
        }
        $peak = '0';
        foreach ($rows as $row) {
            $cost = DecimalMath::normalize((string) $row->resolved_pkr);
            if (bccomp($cost, $peak, 12) > 0) {
                $peak = $cost;
            }
        }

        return bccomp($peak, '0', 12) > 0 ? ['peak_hour_pkr' => $peak, 'hours' => $rows->count()] : null;
    }

    // ---- 2. unresolved cost ----------------------------------------------------------------------------------------------

    /** @return array<string, string> */
    private function unresolved(CarbonImmutable $now): array
    {
        $cfg = $this->cfg();
        // Calls younger than the grace are skipped: pricing and FX conversion run shortly after a call, so they are not yet "unresolved".
        $end = $now->subMinutes($cfg['unresolved_grace_minutes']);
        $start = $now->subHours(24);

        // One grouped read per restaurant, not the rows. The classification is AiProviderCostLedger::bucketOf()'s, in SQL: a finalized
        // call with cost_status no_usage is a genuine zero (skipped); a call whose usage was never finalized, or whose cost is not
        // calculated, or whose USD or PKR is missing, is a gap. A test keeps the two in step.
        $rows = $this->managedCalls($start, $end)->toBase()->reorder()->select([])
            ->selectRaw('business_id, SUM(CASE WHEN '.self::COUNTED_SQL.' THEN 1 ELSE 0 END) as counted, SUM(CASE WHEN '.self::COUNTED_SQL.' AND NOT ('.self::RESOLVED_SQL.') THEN 1 ELSE 0 END) as gaps')
            ->groupBy('business_id')->get();

        $perBusiness = [];
        foreach ($rows as $row) {
            $perBusiness[(string) $row->business_id] = ['calls' => (int) $row->counted, 'unresolved' => (int) $row->gaps];
        }
        $calls = array_sum(array_column($perBusiness, 'calls'));
        $unresolved = array_sum(array_column($perBusiness, 'unresolved'));
        if ($calls < $cfg['unresolved_min_calls'] || $unresolved / max(1, $calls) < $cfg['unresolved_ratio']) {
            return [];
        }
        $worst = collect($perBusiness)->filter(fn ($r) => $r['unresolved'] > 0)->sortByDesc('unresolved')->take(3)
            ->map(fn ($r, $id) => $this->name((string) $id).' ('.$r['unresolved'].')')->implode(', ');

        return ['ai_cost_unresolved' => sprintf(
            '%d of %d managed AI calls from the last 24 hours (older than %d minutes) have no resolved cost: unpriced, not yet converted to PKR, or usage never finalized. Their cost is unknown, not zero, so spend reports are incomplete. Most affected: %s. Check the model pricing catalogue and FX snapshot (php artisan ai:pricing-readiness, ai:financialize-provider-calls).',
            $unresolved, $calls, $cfg['unresolved_grace_minutes'], $worst,
        )];
    }

    // ---- 3. one run, too many provider calls -------------------------------------------------------------------------------

    /** @return array<string, string> */
    private function runLoops(CarbonImmutable $now): array
    {
        $cfg = $this->cfg();
        $runs = $this->managedCalls($now->subMinutes($cfg['window_minutes']), $now)->whereNotNull('ai_run_id')
            ->toBase()->select(['ai_run_id', 'business_id'])->selectRaw('COUNT(*) as calls')->groupBy('ai_run_id', 'business_id')
            ->havingRaw('COUNT(*) >= ?', [$cfg['loop_calls_per_run']])->orderByDesc('calls')->limit($cfg['max_candidates'])->get();

        $out = [];
        foreach ($runs as $run) {
            $out['ai_cost_run_loop:'.$run->ai_run_id] = sprintf(
                'One AI run for %s made %d provider calls in the last %d minutes (run %s). That is far more than a normal conversation turn and may be a tool loop. This is only a notice: nothing was stopped and the customer was not affected.',
                $this->name((string) $run->business_id), $run->calls, $cfg['window_minutes'], substr((string) $run->ai_run_id, 0, 8),
            );
        }

        return $out;
    }

    // ---- shared ----------------------------------------------------------------------------------------------------------

    /** Managed (OrderPilot-paid) calls started in [from, to). Uses the (metering_state, started_at) index; BYOK calls are excluded. */
    private function managedCalls(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return AiProviderCall::withoutGlobalScopes()
            ->select(['id', 'business_id', 'ai_run_id', 'provider', 'provider_mode', 'status', 'metering_state', 'cost_status', 'financial_status',
                'provider_cost_usd', 'provider_cost_pkr', 'started_at', 'created_at'])
            ->whereIn('metering_state', [AiProviderCall::METERING_STATE_FINALIZED, AiProviderCall::METERING_STATE_PREPARED, AiProviderCall::METERING_STATE_INCOMPLETE])
            ->where('started_at', '>=', $from)->where('started_at', '<', $to)
            ->where(fn ($q) => $q->whereNull('provider_mode')->orWhere('provider_mode', '!=', BusinessAiSetting::PROVIDER_MODE_BUSINESS_API));
    }

    /** @return array<string, int|float> */
    private function cfg(): array
    {
        return [
            'window_minutes' => max(5, (int) config('alerts.ai_cost.window_minutes')),
            'baseline_days' => max(1, (int) config('alerts.ai_cost.baseline_days')),
            'min_baseline_hours' => max(1, (int) config('alerts.ai_cost.min_baseline_hours')),
            'spike_multiplier' => max(1.5, (float) config('alerts.ai_cost.spike_multiplier')),
            'min_window_calls' => max(1, (int) config('alerts.ai_cost.min_window_calls')),
            'loop_calls_per_run' => max(5, (int) config('alerts.ai_cost.loop_calls_per_run')),
            'unresolved_min_calls' => max(1, (int) config('alerts.ai_cost.unresolved_min_calls')),
            'unresolved_ratio' => min(1, max(0.01, (float) config('alerts.ai_cost.unresolved_ratio'))),
            'unresolved_grace_minutes' => max(5, (int) config('alerts.ai_cost.unresolved_grace_minutes')),
            'max_candidates' => max(1, (int) config('alerts.ai_cost.max_listed')),
        ];
    }

    /** Hour bucket expression for the connected database (the only engine-specific SQL here). */
    private function hourBucket(): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => "date_trunc('hour', started_at)",
            'mysql', 'mariadb' => "DATE_FORMAT(started_at, '%Y-%m-%d %H')",
            default => "strftime('%Y-%m-%d %H', started_at)",
        };
    }

    private function name(string $businessId): string
    {
        return (string) (Business::withoutGlobalScopes()->whereKey($businessId)->value('name') ?? $businessId);
    }

    private function money(string $pkr): string
    {
        return number_format((float) DecimalMath::normalize($pkr, 2), 2, '.', ',');
    }
}
