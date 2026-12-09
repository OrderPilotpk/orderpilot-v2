<?php

namespace Tests\PostgresConcurrency;

use App\Models\Business;
use App\Models\BusinessCommercialModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The per-plan `ai_daily_runs` reservation on real PostgreSQL: parallel worker processes racing for the same restaurant's units can
 * never take more than the limit, including the very first reservation of the day (the counter row does not exist yet).
 * NAMING: this test must create monthly history rows (the append-only history cannot be cleaned up), and the shared disposable database
 * is not refreshed between classes. PostgresBillingMigrationRollbackTest refuses to roll back over any monthly row, so it has to run
 * BEFORE any class that creates one: keep every such class named Postgres Monthly* (after "Billing" in the suite's file order).
 * Run with: bash scripts/disposable-pg-test.sh phpunit.pgsql.xml --filter PostgresMonthlyAiDailyRunLimitTest
 */
class PostgresMonthlyAiDailyRunLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('ai_daily_usage_counters'), 'Run the migrations on the disposable database first.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    private function monthlyRestaurant(): Business
    {
        $business = Business::create([
            'name' => 'PG AI limit '.uniqid(), 'slug' => 'pg-ai-limit-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        BusinessCommercialModel::create(['business_id' => $business->id, 'sequence' => 1, 'model' => 'monthly_subscription', 'effective_from' => now()->subDay(), 'source' => 'pg']);

        return $business;
    }

    public function test_parallel_workers_never_take_more_units_than_the_limit(): void
    {
        $business = $this->monthlyRestaurant();

        $results = $this->workers(array_fill(0, 12, ['business_id' => (string) $business->id, 'limit' => 5, 'attempts' => 2]));

        $this->assertSame([], array_values(array_filter($results, fn ($r) => ! ($r['ok'] ?? false))), 'every worker finished');
        $this->assertSame(5, array_sum(array_map(fn ($r) => $r['result']['taken'], $results)), 'exactly the limit was granted across 24 attempts');
        $this->assertSame(5, (int) DB::table('ai_daily_usage_counters')->where('business_id', $business->id)->sum('runs'));
        $this->assertSame(1, DB::table('ai_daily_usage_counters')->where('business_id', $business->id)->count(), 'one counter row per local day');
    }

    public function test_the_last_unit_goes_to_exactly_one_of_several_racers(): void
    {
        $business = $this->monthlyRestaurant();
        DB::table('ai_daily_usage_counters')->insert(['business_id' => $business->id, 'local_date' => now('UTC')->toDateString(), 'runs' => 4, 'created_at' => now(), 'updated_at' => now()]);

        $results = $this->workers(array_fill(0, 8, ['business_id' => (string) $business->id, 'limit' => 5, 'attempts' => 1]));

        $this->assertSame(1, array_sum(array_map(fn ($r) => $r['result']['taken'] ?? 0, $results)));
        $this->assertSame(5, (int) DB::table('ai_daily_usage_counters')->where('business_id', $business->id)->value('runs'));
    }

    /** @param  list<array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'ailimit-'.str_replace('-', '', (string) Str::uuid());
        $count = count($jobs);
        $processes = [];
        $pipesByProcess = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/ai_limit_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) $count];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = $process;
            $pipesByProcess[] = $pipes;
        }
        $results = [];
        foreach ($processes as $index => $process) {
            $stdout = stream_get_contents($pipesByProcess[$index][1]);
            $stderr = stream_get_contents($pipesByProcess[$index][2]);
            fclose($pipesByProcess[$index][1]);
            fclose($pipesByProcess[$index][2]);
            $exit = proc_close($process);
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true);
        }
        DB::table('wallet_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }
}
