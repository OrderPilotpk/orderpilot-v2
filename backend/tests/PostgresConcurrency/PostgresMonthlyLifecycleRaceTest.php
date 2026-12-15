<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\TestCase;

/**
 * Monthly billing Phase 3 on REAL PostgreSQL (disposable container only): cancellation, scheduled plan change, renewal activation, complimentary
 * grants and the reconcile job racing from separate processes. The subscription row lock (business -> subscription) and lock_version must leave
 * a single consistent state, never deadlock, never lose an update, and the database must refuse overlapping live periods on its own.
 * Named PostgresMonthly* so it runs after PostgresBillingMigrationRollbackTest (the append-only history cannot be cleaned).
 */
class PostgresMonthlyLifecycleRaceTest extends TestCase
{
    use LifecycleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.subscription.grace_hours' => 72]);
        if (! Schema::hasTable('plan_worker_barriers')) {
            Schema::create('plan_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    /** @return list<array<string, mixed>> one decoded result per job, in order */
    private function workers(array $jobs, bool $tolerateDbDeadlock = false): array
    {
        $barrier = 'life-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/lifecycle_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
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
        foreach ($results as $r) {
            $this->assertTrue($r['ok'] ?? false, 'a worker failed: '.json_encode($r));
            // Application-service races must never deadlock. Only the intentional raw-insert test may opt in, and only
            // for a database-level 40P01 (PostgreSQL may pick a deadlock victim between two exclusion-constraint checks).
            if ($tolerateDbDeadlock && ($r['db_refused'] ?? null) === '40P01') {
                continue;
            }
            $this->assertStringNotContainsString('deadlock', json_encode($r), 'a deadlock was detected: '.json_encode($r));
        }

        return $results;
    }

    /** A monthly restaurant whose trial ends in 10 days, with a subscription started now. */
    private function fresh(int $trialDays = 10): BusinessSubscription
    {
        $now = CarbonImmutable::now();
        $business = $this->monthlyBusiness($now->subDays(4), $now->addDays($trialDays));

        return app(SubscriptionService::class)->start($business, $this->publishedVersion(), $now);
    }

    private function livePeriods(BusinessSubscription $sub)
    {
        return SubscriptionPeriod::query()->where('subscription_id', $sub->id)->whereNull('voided_at')->orderBy('starts_at')->get();
    }

    public function test_cancellation_scheduled_change_and_renewal_racing_leave_one_consistent_state(): void
    {
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        foreach (range(1, 8) as $round) {
            $sub = $this->fresh();
            $payment = $this->verifiedPayment($sub, null, CarbonImmutable::now()->addDays(10));
            $results = $this->workers([
                ['action' => 'cancel', 'subscription_id' => $sub->id],
                ['action' => 'schedule', 'subscription_id' => $sub->id, 'version_id' => $target->id],
                ['action' => 'renew', 'payment_id' => $payment->id],
            ]);
            $fresh = $sub->fresh();
            $periods = $this->livePeriods($sub);

            $this->assertCount(1, $periods, "round {$round}: the paid renewal always produces exactly one period");
            $this->assertFalse($fresh->cancel_at_period_end && $fresh->scheduled_plan_version_id !== null, "round {$round}: cancellation and a pending plan change must never coexist");
            if ($fresh->cancel_at_period_end) {
                $this->assertSame($periods->first()->ends_at->toIso8601String(), $fresh->cancelled_at->toIso8601String(), "round {$round}: the cancellation ends exactly where coverage ends");
            }
            $mutations = 1 + (isset($results[0]['result']['lock_version']) ? 1 : 0) + (isset($results[1]['result']['lock_version']) ? 1 : 0);   // renewal + cancel + schedule (when not refused)
            $this->assertSame($mutations, (int) $fresh->lock_version, "round {$round}: every committed command bumped lock_version exactly once, no lost update");
        }
    }

    public function test_two_workers_verifying_the_same_payment_create_one_period(): void
    {
        $sub = $this->fresh();
        $payment = $this->verifiedPayment($sub, null, CarbonImmutable::now()->addDays(10));
        $results = $this->workers(array_fill(0, 4, ['action' => 'renew', 'payment_id' => $payment->id]));

        $this->assertCount(1, $this->livePeriods($sub));
        $this->assertCount(1, array_unique(array_map(fn ($r) => $r['result']['period'], $results)), 'every worker saw the same period');
        $this->assertSame(1, SubscriptionPeriod::where('subscription_payment_id', $payment->id)->count());
    }

    public function test_concurrent_renewals_of_different_payments_chain_back_to_back_without_overlap(): void
    {
        $sub = $this->fresh();
        $payments = [$this->verifiedPayment($sub, null, CarbonImmutable::now()->addDays(10)), $this->verifiedPayment($sub, null, CarbonImmutable::now()->addDays(40)), $this->verifiedPayment($sub, null, CarbonImmutable::now()->addDays(70))];
        $this->workers(array_map(fn ($p) => ['action' => 'renew', 'payment_id' => $p->id], $payments));

        $periods = $this->livePeriods($sub);
        $this->assertCount(3, $periods);
        for ($i = 1; $i < 3; $i++) {
            $this->assertSame($periods[$i - 1]->ends_at->toIso8601String(), $periods[$i]->starts_at->toIso8601String(), 'each period starts exactly where the previous one ends');
        }
        $this->assertSame(3, (int) $sub->fresh()->lock_version);
    }

    public function test_immediate_cancellation_complimentary_and_renewal_never_lose_an_update(): void
    {
        foreach (range(1, 6) as $round) {
            $sub = $this->fresh();
            $payment = $this->verifiedPayment($sub, null, CarbonImmutable::now()->addDays(10));
            $results = $this->workers([
                ['action' => 'cancel_now', 'subscription_id' => $sub->id],
                ['action' => 'comp', 'subscription_id' => $sub->id],
                ['action' => 'renew', 'payment_id' => $payment->id],
            ]);
            $committed = count(array_filter($results, fn ($r) => ! isset($r['refused']) && ! isset($r['db_refused'])));
            $fresh = $sub->fresh();
            $this->assertSame($committed, (int) $fresh->lock_version, "round {$round}: lock_version counts exactly the committed commands");
            $this->assertNotNull($fresh->cancelled_at, "round {$round}");
            // Live periods never overlap, whatever the order the three commands ran in.
            $periods = $this->livePeriods($sub);
            for ($i = 1; $i < count($periods); $i++) {
                $this->assertTrue($periods[$i - 1]->ends_at->lessThanOrEqualTo($periods[$i]->starts_at), "round {$round}: overlap");
            }
        }
    }

    public function test_concurrent_reconcile_runs_record_each_change_once(): void
    {
        $now = CarbonImmutable::now();
        $business = $this->monthlyBusiness($now->subDays(14), $now->subDays(4));                       // the trial ended 4 days ago: grace (72h) is over
        $sub = app(SubscriptionService::class)->start($business, $this->publishedVersion(), $now->subDays(10));
        $this->assertSame(['trialing'], $this->liveTransitions($business->id));

        $this->workers(array_fill(0, 5, ['action' => 'reconcile']));

        $this->assertSame(['trialing', 'expired'], $this->liveTransitions($business->id));
        $this->assertSame([1, 2], DB::table('subscription_status_transitions')->where('business_id', $business->id)->orderBy('sequence')->pluck('sequence')->map(fn ($s) => (int) $s)->all());
    }

    public function test_the_database_alone_refuses_overlapping_live_periods_under_concurrent_inserts(): void
    {
        $sub = $this->fresh();
        $start = CarbonImmutable::now()->addDays(20);
        $jobs = [
            ['action' => 'raw_period', 'business_id' => $sub->business_id, 'subscription_id' => $sub->id, 'version_id' => $sub->plan_version_id, 'starts_at' => $start->toDateTimeString(), 'ends_at' => $start->addDays(30)->toDateTimeString()],
            ['action' => 'raw_period', 'business_id' => $sub->business_id, 'subscription_id' => $sub->id, 'version_id' => $sub->plan_version_id, 'starts_at' => $start->addDays(5)->toDateTimeString(), 'ends_at' => $start->addDays(35)->toDateTimeString()],
        ];
        $results = $this->workers($jobs, tolerateDbDeadlock: true);

        // Two overlapping inserts race on the exclusion constraint. PostgreSQL either refuses the loser with 23P01, or
        // picks it as a deadlock victim (40P01). Nothing else is acceptable.
        $rejected = [];
        foreach ($results as $i => $r) {
            if (isset($r['result']['inserted'])) {
                continue;
            }
            $this->assertContains($r['db_refused'] ?? null, ['23P01', '40P01'], 'unexpected outcome for an overlapping insert: '.json_encode($r));
            $rejected[] = $i;
        }
        $this->assertCount(1, $rejected, 'exactly one of two overlapping inserts was rejected');

        // A deadlock victim was not refused by the constraint yet. Retried alone, in a clean transaction, it must be.
        if (($results[$rejected[0]]['db_refused'] ?? null) === '40P01') {
            $retry = $this->workers([$jobs[$rejected[0]]]);
            $this->assertSame('23P01', $retry[0]['db_refused'] ?? null, 'the retried overlapping insert must hit the exclusion constraint: '.json_encode($retry[0]));
        }

        $this->assertSame(1, count(array_filter($results, fn ($r) => isset($r['result']['inserted']))), 'exactly one of two overlapping inserts committed');
        $this->assertCount(1, $this->livePeriods($sub));
    }
}
