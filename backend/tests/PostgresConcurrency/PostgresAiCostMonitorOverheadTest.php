<?php

namespace Tests\PostgresConcurrency;

use App\Domain\AI\Monitoring\AiCostAnomalyMonitor;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Database overhead of the read-only AI cost monitor on real PostgreSQL, against a synthetic ledger of ~200,000 managed calls over
 * 8 days across 40 restaurants. Asserts the statement count is bounded and that the window query uses an EXISTING index (no
 * sequential scan of the table) — so the scheduled alert adds no migration and no new index. Timings are printed, not asserted.
 * Run through scripts/disposable-pg-test.sh (--filter PostgresAiCostMonitorOverheadTest).
 */
class PostgresAiCostMonitorOverheadTest extends TestCase
{
    public function test_the_monitor_is_bounded_and_uses_existing_indexes_at_volume(): void
    {
        $tag = 'aicostbench-'.bin2hex(random_bytes(4));
        $ids = [];
        for ($i = 0; $i < 40; $i++) {
            $ids[] = (string) Business::create(['name' => "{$tag} {$i}", 'slug' => "{$tag}-{$i}", 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved'])->id;
        }
        $now = CarbonImmutable::now();
        // ~25,000 calls a day (about one a second at peak): 200,000 over 8 days, evenly spread over the 40 restaurants; 5% unpriced.
        DB::statement(
            "insert into ai_provider_calls (id, business_id, provider, call_type, provider_mode, requested_model, status, metering_state, cost_status, financial_status, provider_cost_usd, provider_cost_pkr, started_at, created_at, updated_at)
             select gen_random_uuid(), (?::uuid[])[1 + (g % 40)], 'gemini', 'generate_content', 'managed', 'bench', 'success', 'finalized',
                    case when g % 20 = 0 then 'unpriced' else 'calculated' end, case when g % 20 = 0 then 'pending' else 'calculated' end,
                    case when g % 20 = 0 then null else 0.0003 end, case when g % 20 = 0 then null else 0.084 end,
                    ?::timestamp - (g * interval '3.4 seconds'), ?::timestamp - (g * interval '3.4 seconds'), ?::timestamp
             from generate_series(1, 200000) g",
            ['{'.implode(',', $ids).'}', $now->toDateTimeString(), $now->toDateTimeString(), $now->toDateTimeString()],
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

        $window = $now->subMinutes(60)->toDateTimeString();
        $plan = collect(DB::select("explain select id from ai_provider_calls where metering_state in ('finalized','prepared','incomplete') and started_at >= ? and started_at < ? and (provider_mode is null or provider_mode != 'business_api')", [$window, $now->toDateTimeString()]))
            ->map(fn ($r) => (array) $r)->map(fn ($r) => reset($r))->implode("\n");
        fwrite(STDERR, "\n[ai-cost-monitor] 200k calls: {$statements} statements, {$ms} ms, problems: ".json_encode(array_keys($problems))."\n[plan]\n{$plan}\n");

        $this->assertLessThanOrEqual(12, $statements, 'bounded statements per run');
        $this->assertStringNotContainsString('Seq Scan on ai_provider_calls', $plan, 'the window read must use an existing index');
        $this->assertStringContainsString('Index', $plan);
        // Uniform, healthy synthetic traffic with 5% unresolved calls must raise no spike and no unresolved alert (below the 25% share).
        $this->assertSame([], array_filter(array_keys($problems), fn ($k) => str_starts_with($k, 'ai_cost_spike') || $k === 'ai_cost_unresolved'));

        DB::table('ai_provider_calls')->whereIn('business_id', $ids)->delete();
        Business::withoutGlobalScopes()->whereIn('id', $ids)->forceDelete();
    }
}
