<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\TestCase;

/**
 * Monthly billing Phase 4 (SuperAdmin subscription controls) on REAL PostgreSQL (disposable container only): uncancel vs renewal verification vs a
 * scheduled plan change, double assignment, cancellation vs complimentary grants, and one Idempotency-Key racing itself, each from separate
 * processes. The business -> subscription lock chain and lock_version must leave one consistent state with no lost update and no deadlock.
 * Named PostgresMonthly* so it runs after PostgresBillingMigrationRollbackTest.
 */
class PostgresMonthlyAdminControlsRaceTest extends TestCase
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
    private function workers(array $jobs): array
    {
        $barrier = 'adm-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/admin_controls_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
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
            $this->assertStringNotContainsString('deadlock', json_encode($r), 'a deadlock was detected: '.json_encode($r));
        }

        return $results;
    }

    /** A monthly restaurant whose trial ends in 10 days, with a subscription started now. */
    private function fresh(): BusinessSubscription
    {
        $now = CarbonImmutable::now();
        $business = $this->monthlyBusiness($now->subDays(4), $now->addDays(10));

        return app(SubscriptionService::class)->start($business, $this->publishedVersion(), $now);
    }

    private function livePeriods(BusinessSubscription $sub)
    {
        return SubscriptionPeriod::query()->where('subscription_id', $sub->id)->whereNull('voided_at')->orderBy('starts_at')->get();
    }

    private function committed(array $results): int
    {
        return count(array_filter($results, fn ($r) => ! isset($r['refused']) && ! isset($r['db_refused']) && ! ($r['result']['replayed'] ?? false)));
    }

    public function test_uncancel_racing_a_verified_renewal_and_a_scheduled_plan_change_stays_consistent(): void
    {
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        foreach (range(1, 8) as $round) {
            $sub = $this->fresh();
            app(SubscriptionService::class)->cancelAtPeriodEnd($sub->id, 'customer leaving', $this->actor());
            $payment = $this->verifiedPayment($sub, null, CarbonImmutable::now()->addDays(10));
            $results = $this->workers([
                ['action' => 'uncancel', 'subscription_id' => $sub->id],
                ['action' => 'renew', 'payment_id' => $payment->id],
                ['action' => 'schedule', 'subscription_id' => $sub->id, 'version_id' => $target->id],
            ]);
            $fresh = $sub->fresh();
            $periods = $this->livePeriods($sub);

            $this->assertCount(1, $periods, "round {$round}: the verified renewal always produces exactly one period");
            $this->assertFalse($fresh->cancel_at_period_end && $fresh->scheduled_plan_version_id !== null, "round {$round}: a pending cancellation and a pending plan change must never coexist");
            if ($fresh->cancel_at_period_end) {
                $this->assertSame($periods->first()->ends_at->toIso8601String(), $fresh->cancelled_at->toIso8601String(), "round {$round}: still cancelling: it ends exactly where coverage ends");
                $this->assertNull($fresh->scheduled_plan_version_id);
            } else {
                $this->assertNull($fresh->cancelled_at, "round {$round}: withdrawn: no cancellation date remains");
                $this->assertNull($fresh->cancel_reason);
            }
            $this->assertSame(1 + $this->committed($results), (int) $fresh->lock_version, "round {$round}: the setup cancellation plus every committed command bumped lock_version exactly once");
            $this->assertNotNull($fresh->current_guard, "round {$round}: never closed");
        }
    }

    public function test_double_assignment_creates_one_subscription_and_one_initial_invoice(): void
    {
        foreach (range(1, 5) as $round) {
            $business = $this->monthlyBusiness();                                          // monthly, no trial, no subscription
            $version = $this->publishedVersion();
            $results = $this->workers([
                ['action' => 'admin_assign', 'business_id' => $business->id, 'version_id' => $version->id, 'key' => "assign-{$round}"],
                ['action' => 'admin_assign', 'business_id' => $business->id, 'version_id' => $version->id, 'key' => "assign-{$round}"],
                ['action' => 'admin_assign', 'business_id' => $business->id, 'version_id' => $version->id],
                ['action' => 'admin_assign', 'business_id' => $business->id, 'version_id' => $version->id, 'key' => "other-{$round}"],
            ]);
            $this->assertSame(1, BusinessSubscription::where('business_id', $business->id)->count(), "round {$round}: exactly one subscription");
            $this->assertSame(1, SubscriptionInvoice::where('business_id', $business->id)->count(), "round {$round}: exactly one initial invoice");
            $this->assertSame(1, $this->committed($results), "round {$round}: exactly one worker created it");
            foreach ($results as $r) {
                $this->assertTrue(isset($r['result']['replayed']) || ($r['refused'] ?? null) === 'SUBSCRIPTION_ALREADY_CURRENT', 'losers are replays or refused with SUBSCRIPTION_ALREADY_CURRENT: '.json_encode($r));
            }
            $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'subscription.started')->count());
        }
    }

    public function test_cancellation_racing_complimentary_grants_loses_no_update_and_never_overlaps(): void
    {
        foreach (range(1, 6) as $round) {
            $sub = $this->fresh();
            $lock = (int) $sub->fresh()->lock_version;
            $results = $this->workers([
                ['action' => 'admin_cancel_now', 'business_id' => $sub->business_id, 'lock_version' => $lock, 'key' => "cn-{$round}"],
                ['action' => 'admin_comp', 'business_id' => $sub->business_id, 'lock_version' => $lock, 'key' => "cp-{$round}"],
                ['action' => 'comp', 'subscription_id' => $sub->id],
            ]);
            $fresh = $sub->fresh();
            $this->assertSame($this->committed($results), (int) $fresh->lock_version, "round {$round}: lock_version counts exactly the committed commands");
            $periods = $this->livePeriods($sub);
            for ($i = 1; $i < count($periods); $i++) {
                $this->assertTrue($periods[$i - 1]->ends_at->lessThanOrEqualTo($periods[$i]->starts_at), "round {$round}: overlap");
            }
            if ($fresh->cancelled_at !== null) {
                $this->assertNull($fresh->scheduled_plan_version_id);
            }
        }
    }

    public function test_one_idempotency_key_racing_itself_grants_one_complimentary_period(): void
    {
        $sub = $this->fresh();
        $lock = (int) $sub->fresh()->lock_version;
        $results = $this->workers(array_fill(0, 4, ['action' => 'admin_comp', 'business_id' => $sub->business_id, 'lock_version' => $lock, 'key' => 'same-key-1']));

        $this->assertSame(1, $this->committed($results), 'exactly one worker granted the period');
        $this->assertCount(1, $this->livePeriods($sub));
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $sub->business_id)->where('action', 'subscription.admin_command')->where('idempotency_key', 'same-key-1')->count());
        $this->assertSame(1, (int) $sub->fresh()->lock_version);
        $this->assertSame(3, count(array_filter($results, fn ($r) => ($r['result']['replayed'] ?? false) === true)), 'the other three saw a replay');
    }
}
