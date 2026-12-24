<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Plans\SubscriptionPlanService;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Monthly billing Phase 2 on REAL PostgreSQL (disposable container only): the plan-version immutability triggers on every write path,
 * the partial unique indexes, and genuinely concurrent publication / recommendation from separate processes.
 */
class PostgresMonthlyPhase2PlansTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        config(['commercial_billing.monthly.plan_publication_enabled' => true]);
        if (! Schema::hasTable('plan_worker_barriers')) {
            Schema::create('plan_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    private function plan(string $name = 'pg'): array
    {
        $plan = app(SubscriptionPlanService::class)->create([
            'slug' => $name.'-'.Str::lower(Str::random(8)), 'internal_name' => $name, 'visibility' => 'public',
            'draft' => ['name' => $name, 'price_minor' => 100000, 'features' => [], 'limits' => []],
        ], null);

        return [$plan, SubscriptionPlanVersion::query()->where('plan_id', $plan->id)->where('status', 'draft')->sole()];
    }

    /** @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'plan-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/plan_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true);
        }
        DB::table('plan_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }

    public function test_the_database_refuses_every_write_to_a_published_version(): void
    {
        [$plan, $draft] = $this->plan('immut');
        app(SubscriptionPlanService::class)->publish($plan->id, $draft->id, 'pg release', null);

        $refused = function (callable $write, string $why) use ($draft): void {
            DB::beginTransaction();
            try {
                $write();
                $this->fail("{$why}: accepted");
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable', strtolower($e->getMessage()), $why);
            } finally {
                DB::rollBack();
            }
        };
        $refused(fn () => DB::table('subscription_plan_versions')->where('id', $draft->id)->update(['price_minor' => 1]), 'price update');
        $refused(fn () => DB::table('subscription_plan_versions')->where('id', $draft->id)->update(['features' => '["ai_bot"]']), 'features update');
        $refused(fn () => DB::table('subscription_plan_versions')->where('id', $draft->id)->update(['status' => 'draft']), 'reopen');
        $refused(fn () => DB::update('update subscription_plan_versions set limits = ? where id = ?', ['{"x":1}', $draft->id]), 'raw limits update');
        $refused(fn () => DB::table('subscription_plan_versions')->where('id', $draft->id)->delete(), 'delete');
        $refused(fn () => DB::statement('truncate table subscription_plan_versions cascade'), 'truncate versions');
        $refused(fn () => DB::table('subscription_plans')->where('id', $plan->id)->update(['slug' => 'renamed']), 'slug rename');
        $refused(fn () => DB::table('subscription_plans')->where('id', $plan->id)->delete(), 'plan delete');

        // The one allowed step still works, and only once.
        DB::table('subscription_plan_versions')->where('id', $draft->id)->update(['status' => 'superseded']);
        $refused(fn () => DB::table('subscription_plan_versions')->where('id', $draft->id)->update(['status' => 'published']), 'republish a superseded version');
    }

    public function test_the_partial_unique_indexes_hold_on_postgresql(): void
    {
        [$plan] = $this->plan('uniq');
        $insert = fn (string $status, int $version) => DB::table('subscription_plan_versions')->insert([
            'id' => (string) Str::uuid(), 'plan_id' => $plan->id, 'version' => $version, 'status' => $status, 'features' => '[]', 'limits' => '[]',
            'currency' => 'PKR', 'interval' => 'month', 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $insert('draft', 50);
            $this->fail('a second open draft was accepted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('subscription_plan_versions_one_draft', $e->getMessage());
        }
    }

    public function test_concurrent_publications_of_the_same_draft_publish_it_exactly_once(): void
    {
        [$plan, $draft] = $this->plan('race');
        $job = ['action' => 'publish', 'plan_id' => $plan->id, 'version_id' => $draft->id];

        $results = collect($this->workers(array_fill(0, 6, $job)));

        $this->assertTrue($results->every(fn ($r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame(1, $results->filter(fn ($r) => isset($r['result']))->count(), 'exactly one worker publishes');
        $this->assertSame(5, $results->where('refused', 'PLAN_VERSION_NOT_DRAFT')->count(), 'the others are refused cleanly');
        $this->assertSame(['published'], SubscriptionPlanVersion::query()->where('plan_id', $plan->id)->pluck('status')->all());
        $this->assertSame(1, DB::table('commercial_platform_policy_audits')->where('action', 'plan.published')->where('new_values->plan', $plan->slug)->count());
    }

    public function test_concurrent_recommendation_leaves_exactly_one_recommended_plan(): void
    {
        $ids = [];
        foreach (['rec-a', 'rec-b', 'rec-c', 'rec-d'] as $name) {
            [$plan, $draft] = $this->plan($name);
            app(SubscriptionPlanService::class)->publish($plan->id, $draft->id, 'pg release', null);
            $ids[] = $plan->id;
        }
        DB::table('subscription_plans')->update(['is_recommended' => false]);

        $results = collect($this->workers(array_map(fn ($id) => ['action' => 'recommend', 'plan_id' => $id], $ids)));

        $this->assertTrue($results->every(fn ($r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame(1, SubscriptionPlan::query()->where('is_recommended', true)->count(), 'at most one recommended plan, whatever the interleaving');
    }
}
