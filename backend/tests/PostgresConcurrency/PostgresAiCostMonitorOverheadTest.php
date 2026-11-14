<?php

namespace Tests\PostgresConcurrency;

use App\Domain\AI\Monitoring\AiCostAnomalyMonitor;
use App\Domain\CommercialBilling\Contribution\AiProviderCostLedger;
use App\Models\AiProviderCall;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The read-only AI cost monitor on real PostgreSQL (run through scripts/disposable-pg-test.sh):
 *  - overhead: a bounded number of statements and existing indexes only, against ~200,000 managed calls over 8 days for 40
 *    restaurants plus historical rows without a started_at (timings are printed, not asserted);
 *  - parity: the monitor's SQL tallies equal AiProviderCostLedger::bucketOf for every kind of call, including historical rows with no
 *    started_at (attributed by created_at) and genuine zero usage;
 *  - a small restaurant's genuine spike is found among many larger, stable ones.
 * These tests empty `ai_provider_calls` first: they run only against the disposable container, and every other test creates its own rows.
 */
class PostgresAiCostMonitorOverheadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('ai_provider_calls')->delete();
    }

    public function test_the_monitor_is_bounded_and_uses_existing_indexes_at_volume(): void
    {
        $tag = 'aicostbench-'.bin2hex(random_bytes(4));
        $ids = $this->businesses($tag, 40);
        $now = CarbonImmutable::now();
        // ~25,000 calls a day: 200,000 over 8 days, evenly spread over the 40 restaurants; 5% unpriced.
        DB::statement(
            "insert into ai_provider_calls (id, business_id, provider, call_type, provider_mode, requested_model, status, metering_state, cost_status, financial_status, provider_cost_usd, provider_cost_pkr, started_at, created_at, updated_at)
             select gen_random_uuid(), (?::uuid[])[1 + (g % 40)], 'gemini', 'generate_content', 'managed', 'bench', 'success', 'finalized',
                    case when g % 20 = 0 then 'unpriced' else 'calculated' end, case when g % 20 = 0 then 'pending' else 'calculated' end,
                    case when g % 20 = 0 then null else 0.0003 end, case when g % 20 = 0 then null else 0.084 end,
                    ?::timestamp - (g * interval '3.4 seconds'), ?::timestamp - (g * interval '3.4 seconds'), ?::timestamp
             from generate_series(1, 200000) g",
            ['{'.implode(',', $ids).'}', $now->toDateTimeString(), $now->toDateTimeString(), $now->toDateTimeString()],
        );
        // Historical rows: no started_at at all, attributed by created_at (the ledger's rule). 6,000 over the same 8 days.
        DB::statement(
            "insert into ai_provider_calls (id, business_id, provider, call_type, provider_mode, requested_model, status, metering_state, cost_status, financial_status, provider_cost_usd, provider_cost_pkr, started_at, created_at, updated_at)
             select gen_random_uuid(), (?::uuid[])[1 + (g % 40)], 'gemini', 'generate_content', 'managed', 'bench', 'success', 'finalized', 'calculated', 'calculated', 0.0003, 0.084,
                    null, ?::timestamp - (g * interval '115 seconds'), ?::timestamp
             from generate_series(1, 6000) g",
            ['{'.implode(',', $ids).'}', $now->toDateTimeString(), $now->toDateTimeString()],
        );
        DB::statement('analyze ai_provider_calls');

        $statements = 0;
        DB::listen(function () use (&$statements) {
            $statements++;
        });
        $monitor = app(AiCostAnomalyMonitor::class);
        $monitor->problems($now);                                       // warm
        $statements = 0;
        $start = microtime(true);
        $problems = $monitor->problems($now);
        $ms = round((microtime(true) - $start) * 1000, 1);

        // The monitor's own window query, planned by PostgreSQL.
        $builder = (new ReflectionMethod(AiCostAnomalyMonitor::class, 'managedCalls'))->invoke($monitor, $now->subMinutes(60), $now);
        $sql = $builder->toSql();
        $plan = collect(DB::select('explain '.$sql, $builder->getBindings()))->map(fn ($r) => (array) $r)->map(fn ($r) => reset($r))->implode("\n");
        fwrite(STDERR, "\n[ai-cost-monitor] 206k calls / 40 restaurants / 40 candidates: {$statements} statements, {$ms} ms, problems: ".json_encode(array_keys($problems))."\n[plan]\n{$plan}\n");

        $this->assertLessThanOrEqual(12, $statements, 'bounded statements per run, however many restaurants are candidates');
        $this->assertStringNotContainsString('Seq Scan on ai_provider_calls', $plan, 'the window read must use existing indexes');
        $this->assertStringContainsString('Index', $plan);
        // Uniform, healthy synthetic traffic (5% unresolved) raises no spike and no unresolved alert.
        $this->assertSame([], array_filter(array_keys($problems), fn ($k) => str_starts_with($k, 'ai_cost_spike') || $k === 'ai_cost_unresolved'));

        $this->cleanup($ids);
    }

    public function test_a_small_restaurants_spike_is_found_among_many_larger_stable_ones_with_bounded_statements(): void
    {
        $tag = 'aicostspike-'.bin2hex(random_bytes(4));
        $ids = $this->businesses($tag, 41);
        $now = CarbonImmutable::now();
        $big = array_slice($ids, 0, 40);
        $small = $ids[40];
        // 40 larger restaurants: 30 history hours (PKR 500 each) and a normal PKR 600 hour now.
        $this->hourly($big, 30, '500.00', $now->subDays(2));
        DB::statement(
            "insert into ai_provider_calls (id, business_id, provider, call_type, provider_mode, requested_model, status, metering_state, cost_status, financial_status, provider_cost_usd, provider_cost_pkr, started_at, created_at, updated_at)
             select gen_random_uuid(), (?::uuid[])[1 + (g % 40)], 'gemini', 'generate_content', 'managed', 'bench', 'success', 'finalized', 'calculated', 'calculated', 0.007, 2.00,
                    ?::timestamp - ((g % 3000) * interval '1 second') - interval '5 minutes', ?::timestamp, ?::timestamp
             from generate_series(1, 12000) g",
            ['{'.implode(',', $big).'}', $now->toDateTimeString(), $now->toDateTimeString(), $now->toDateTimeString()],
        );
        // The small restaurant: PKR 10 busiest hour, then PKR 200 in the window (20x).
        $this->hourly([$small], 30, '10.00', $now->subDays(2));
        DB::statement(
            "insert into ai_provider_calls (id, business_id, provider, call_type, provider_mode, requested_model, status, metering_state, cost_status, financial_status, provider_cost_usd, provider_cost_pkr, started_at, created_at, updated_at)
             select gen_random_uuid(), ?::uuid, 'gemini', 'generate_content', 'managed', 'bench', 'success', 'finalized', 'calculated', 'calculated', 0.03, 8.00,
                    ?::timestamp - (g * interval '60 seconds'), ?::timestamp, ?::timestamp
             from generate_series(1, 25) g",
            [$small, $now->toDateTimeString(), $now->toDateTimeString(), $now->toDateTimeString()],
        );
        DB::statement('analyze ai_provider_calls');

        $statements = 0;
        DB::listen(function () use (&$statements) {
            $statements++;
        });
        $problems = app(AiCostAnomalyMonitor::class)->problems($now);

        $this->assertSame(['ai_cost_spike:'.$small], array_values(array_filter(array_keys($problems), fn ($k) => str_starts_with($k, 'ai_cost_spike'))), 'the real spike is found; the 40 stable restaurants are not reported');
        $this->assertLessThanOrEqual(12 + 12, $statements, '41 candidates, one grouped baseline statement per 500 restaurants');
        fwrite(STDERR, "\n[ai-cost-monitor] 41 candidates, small-restaurant spike: {$statements} statements\n");

        $this->cleanup($ids);
    }

    public function test_the_sql_classification_equals_the_ledgers_for_every_kind_of_call_including_rows_without_started_at(): void
    {
        $business = (string) Business::create(['name' => 'PG Parity '.Str::random(6), 'slug' => 'pg-parity-'.Str::lower(Str::random(8)), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved'])->id;
        $now = CarbonImmutable::now();
        // [multiplicity, metering_state, cost_status, usd, pkr, has started_at]
        $kinds = [
            [10, 'finalized', 'calculated', '0.01', '2.80', true], [6, 'finalized', 'calculated', '0.01', '2.80', false],   // resolved
            [7, 'finalized', 'calculated', '0.01', null, true], [3, 'finalized', 'calculated', '0.01', null, false],        // unconverted
            [5, 'finalized', 'calculated', null, null, true],                                                               // unpriced (no USD)
            [4, 'finalized', 'unpriced', null, null, false],                                                                // unpriced
            [3, 'finalized', 'pending', null, null, true],                                                                  // unpriced (not yet priced)
            [30, 'finalized', 'no_usage', '0', '0', true], [20, 'finalized', 'no_usage', '0', '0', false],                  // genuine zero: not counted
            [2, 'incomplete', 'calculated', '0.01', '2.80', true], [2, 'prepared', 'no_usage', null, null, false],           // metering incomplete
        ];
        $at = $now->subHours(5);
        foreach ($kinds as $i => [$n, $metering, $status, $usd, $pkr, $started]) {
            for ($k = 0; $k < $n; $k++) {
                $when = $at->subSeconds($i * 120 + $k)->toDateTimeString();
                DB::table('ai_provider_calls')->insert([
                    'id' => (string) Str::uuid(), 'business_id' => $business, 'provider' => 'gemini', 'call_type' => 'generate_content', 'provider_mode' => 'managed', 'requested_model' => 'm',
                    'status' => 'success', 'metering_state' => $metering, 'cost_status' => $status, 'provider_cost_usd' => $usd, 'provider_cost_pkr' => $pkr, 'financial_status' => 'pending',
                    'started_at' => $started ? $when : null, 'created_at' => $when, 'updated_at' => $when,
                ]);
            }
        }
        $ledger = app(AiProviderCostLedger::class);
        $counted = 0;
        $gaps = 0;
        foreach (AiProviderCall::withoutGlobalScopes()->where('business_id', $business)->get() as $call) {
            $bucket = $ledger->bucketOf($call);
            if ($bucket === 'no_usage') {
                continue;
            }
            $counted++;
            $gaps += in_array($bucket, ['unconverted', 'unpriced', 'metering_incomplete'], true) ? 1 : 0;
        }

        $message = app(AiCostAnomalyMonitor::class)->problems($now)['ai_cost_unresolved'] ?? '';

        $this->assertStringContainsString("{$gaps} of {$counted} managed AI calls", $message, 'PostgreSQL SQL tally == the ledger classification (rows with and without started_at)');
        // Every row was attributed to the 24 h period by started_at, or by created_at when there is none — the ledger's own rule.
        $ledgerCalls = $ledger->summarize($now->subHours(24), $now, $business)[$business]['calls'];
        $this->assertSame(array_sum(array_column($kinds, 0)), $ledgerCalls);

        DB::table('ai_provider_calls')->where('business_id', $business)->delete();
        Business::withoutGlobalScopes()->whereKey($business)->forceDelete();
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function businesses(string $tag, int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = (string) Business::create(['name' => "{$tag} {$i}", 'slug' => "{$tag}-{$i}", 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved'])->id;
        }

        return $ids;
    }

    /** One call per hour for $hours hours back from $from, costing $pkr, for each business. */
    private function hourly(array $ids, int $hours, string $pkr, CarbonImmutable $from): void
    {
        DB::statement(
            "insert into ai_provider_calls (id, business_id, provider, call_type, provider_mode, requested_model, status, metering_state, cost_status, financial_status, provider_cost_usd, provider_cost_pkr, started_at, created_at, updated_at)
             select gen_random_uuid(), b, 'gemini', 'generate_content', 'managed', 'bench', 'success', 'finalized', 'calculated', 'calculated', ?::numeric / 280, ?::numeric,
                    ?::timestamp - (h * interval '1 hour'), ?::timestamp, ?::timestamp
             from unnest(?::uuid[]) b, generate_series(0, ?) h",
            [$pkr, $pkr, $from->toDateTimeString(), $from->toDateTimeString(), $from->toDateTimeString(), '{'.implode(',', $ids).'}', $hours - 1],
        );
    }

    private function cleanup(array $ids): void
    {
        DB::table('ai_provider_calls')->whereIn('business_id', $ids)->delete();
        Business::withoutGlobalScopes()->whereIn('id', $ids)->forceDelete();
    }
}
