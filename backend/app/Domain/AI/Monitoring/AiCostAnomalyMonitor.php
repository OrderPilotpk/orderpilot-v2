<?php

namespace App\Domain\AI\Monitoring;

use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\CommercialBilling\Contribution\AiProviderCostLedger;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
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
    private const RESOLVED_SQL = "COALESCE(metering_state, 'finalized') = 'finalized' AND cost_status = 'calculated' AND provider_cost_usd IS NOT NULL AND provider_cost_pkr IS NOT NULL";

    /** Everything the ledger does not file under "no_usage": a finalized call with cost_status 'no_usage' is a genuine zero. */
    private const COUNTED_SQL = "NOT (COALESCE(metering_state, 'finalized') = 'finalized' AND cost_status = 'no_usage')";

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
        foreach ($this->managedCalls($windowStart, $now)->lazyById(2000) as $row) {
            $call = (new AiProviderCall)->newFromBuilder((array) $row);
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

        // Candidates: every restaurant with enough calls in the window and a resolved cost to compare. NOT capped here: a small
        // restaurant with a genuine spike must not be hidden behind larger restaurants that are spending normally.
        $candidates = array_filter($window, fn (array $r) => $r['calls'] >= $cfg['min_window_calls'] && bccomp($r['resolved'], '0', 12) > 0);
        if ($candidates === []) {
            return [];
        }

        // One grouped statement per chunk of candidates (never one per restaurant) returns each candidate's history summary.
        $baselines = $this->baselines(array_keys($candidates), $windowStart, $now, $cfg);

        $anomalies = [];
        foreach ($candidates as $businessId => $row) {
            $baseline = $baselines[(string) $businessId] ?? null;
            if ($baseline === null) {
                continue; // no established history: a new or quiet restaurant is never judged against nothing
            }
            $threshold = DecimalMath::multiply($baseline['peak_hour_pkr'], (string) $cfg['spike_multiplier']);
            if (bccomp($row['resolved'], $threshold, 12) <= 0) {
                continue;
            }
            $anomalies[(string) $businessId] = $row + ['baseline' => $baseline['peak_hour_pkr'], 'ratio' => bcdiv($row['resolved'], $baseline['peak_hour_pkr'], 6)];
        }

        // The display cap applies to the anomalies, worst (highest multiple of the restaurant's own history) first.
        uasort($anomalies, fn (array $x, array $y) => bccomp($y['ratio'], $x['ratio'], 6));
        $shown = array_slice($anomalies, 0, $cfg['max_candidates'], true);
        $names = $this->names(array_keys($shown));

        $out = [];
        foreach ($shown as $businessId => $row) {
            $out['ai_cost_spike:'.$businessId] = sprintf(
                'AI cost spike for %s: about PKR %s of resolved estimated provider cost in the last %d minutes (%d managed calls), against a busiest comparable hour of PKR %s in the past %d days. Estimate from OrderPilot\'s rate card and FX snapshots, not an invoice. %s',
                $names[$businessId] ?? $businessId, $this->money($row['resolved']), $cfg['window_minutes'], $row['calls'], $this->money($row['baseline']), $cfg['baseline_days'],
                $row['unresolved_calls'] > 0 ? "{$row['unresolved_calls']} more call(s) in the window have no resolved cost yet and are NOT included." : '',
            );
        }
        if (count($anomalies) > count($shown)) {
            $out['ai_cost_spike_more'] = sprintf('%d more restaurant(s) also have an AI cost spike beyond the %d listed (see SuperAdmin > Finance contribution for the per-restaurant AI cost).', count($anomalies) - count($shown), count($shown));
        }

        return $out;
    }

    /**
     * Each candidate's own history before the window: the busiest hour's resolved cost, for restaurants with enough history
     * (at least `min_baseline_hours` distinct hours with managed calls). ONE grouped statement per chunk of 500 restaurants:
     * hour buckets are grouped and reduced to (hours, peak) inside the database, so memory is one row per restaurant.
     *
     * @param  list<string>  $businessIds
     * @param  array<string, mixed>  $cfg
     * @return array<string, array{peak_hour_pkr: string, hours: int}>
     */
    private function baselines(array $businessIds, CarbonImmutable $windowStart, CarbonImmutable $now, array $cfg): array
    {
        $hour = $this->hourBucket();
        $out = [];
        foreach (array_chunk($businessIds, 500) as $chunk) {
            // The "resolved" condition is AiProviderCostLedger::bucketOf()'s, in SQL; tests keep the two in step.
            $hourly = $this->managedCalls($now->subDays($cfg['baseline_days']), $windowStart)->select([])
                ->whereIn('business_id', $chunk)
                ->selectRaw("business_id, {$hour} as bucket, SUM(CASE WHEN ".self::RESOLVED_SQL.' THEN provider_cost_pkr ELSE 0 END) as resolved_pkr')
                ->groupBy('business_id', DB::raw($hour));
            $rows = DB::query()->fromSub($hourly, 'hourly')->selectRaw('business_id, COUNT(*) as hours, MAX(resolved_pkr) as peak')->groupBy('business_id')->get();

            foreach ($rows as $row) {
                $peak = DecimalMath::normalize((string) $row->peak);
                if ((int) $row->hours >= $cfg['min_baseline_hours'] && bccomp($peak, '0', 12) > 0) {
                    $out[(string) $row->business_id] = ['peak_hour_pkr' => $peak, 'hours' => (int) $row->hours];
                }
            }
        }

        return $out;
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
        $rows = $this->managedCalls($start, $end)->select([])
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
        // Anomalous runs first (HAVING), then the display cap; a hard limit of 50 keeps memory bounded however many there are.
        $runs = $this->managedCalls($now->subMinutes($cfg['window_minutes']), $now)->whereNotNull('ai_run_id')
            ->select(['ai_run_id', 'business_id'])->selectRaw('COUNT(*) as calls')->groupBy('ai_run_id', 'business_id')
            ->havingRaw('COUNT(*) >= ?', [$cfg['loop_calls_per_run']])->orderByDesc('calls')->limit(50)->get();

        $shown = $runs->take($cfg['max_candidates']);
        $names = $this->names($shown->pluck('business_id')->map(fn ($id) => (string) $id)->all());
        $out = [];
        foreach ($shown as $run) {
            $out['ai_cost_run_loop:'.$run->ai_run_id] = sprintf(
                'One AI run for %s made %d provider calls in the last %d minutes (run %s). That is far more than a normal conversation turn and may be a tool loop. This is only a notice: nothing was stopped and the customer was not affected.',
                $names[(string) $run->business_id] ?? (string) $run->business_id, $run->calls, $cfg['window_minutes'], substr((string) $run->ai_run_id, 0, 8),
            );
        }
        if ($runs->count() > $shown->count()) {
            $out['ai_cost_run_loop_more'] = sprintf('%d more AI run(s) also made an unusual number of provider calls beyond the %d listed.', $runs->count() - $shown->count(), $shown->count());
        }

        return $out;
    }

    // ---- shared ----------------------------------------------------------------------------------------------------------

    /**
     * Managed (OrderPilot-paid) calls in [from, to), attributed to a period exactly as AiProviderCostLedger does: by `started_at`, or
     * by `created_at` for a call that has none (historical rows). BYOK calls are excluded; the model reads a missing metering state as
     * finalized, and the column is NOT NULL with that default, so every row is covered by the three states below.
     *
     * Two statements-in-one (UNION ALL), each shaped for the existing (metering_state, started_at) index: arm A is the started_at range;
     * arm B is `started_at IS NULL` (an index condition too) filtered by created_at — a set of historical rows that does not grow.
     * A single OR across both made PostgreSQL choose a sequential scan, which is why they are separate arms.
     */
    private function managedCalls(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $arm = fn () => DB::table('ai_provider_calls')
            ->select(['id', 'business_id', 'ai_run_id', 'provider', 'provider_mode', 'status', 'metering_state', 'cost_status', 'financial_status',
                'provider_cost_usd', 'provider_cost_pkr', 'started_at', 'created_at'])
            ->whereIn('metering_state', [AiProviderCall::METERING_STATE_FINALIZED, AiProviderCall::METERING_STATE_PREPARED, AiProviderCall::METERING_STATE_INCOMPLETE])
            ->where(fn ($q) => $q->whereNull('provider_mode')->orWhere('provider_mode', '!=', BusinessAiSetting::PROVIDER_MODE_BUSINESS_API));

        $byStart = $arm()->where('started_at', '>=', $from)->where('started_at', '<', $to);
        $byCreated = $arm()->whereNull('started_at')->where('created_at', '>=', $from)->where('created_at', '<', $to);

        return DB::query()->fromSub($byStart->unionAll($byCreated), 'calls');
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
            'pgsql' => "date_trunc('hour', COALESCE(started_at, created_at))",
            'mysql', 'mariadb' => "DATE_FORMAT(COALESCE(started_at, created_at), '%Y-%m-%d %H')",
            default => "strftime('%Y-%m-%d %H', COALESCE(started_at, created_at))",
        };
    }

    /** @param  list<string>  $ids @return array<string, string> one statement for all displayed restaurants */
    private function names(array $ids): array
    {
        return $ids === [] ? [] : Business::withoutGlobalScopes()->whereIn('id', array_values(array_unique($ids)))->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }

    private function name(string $businessId): string
    {
        return $this->names([$businessId])[$businessId] ?? $businessId;
    }

    private function money(string $pkr): string
    {
        return number_format((float) DecimalMath::normalize($pkr, 2), 2, '.', ',');
    }
}
