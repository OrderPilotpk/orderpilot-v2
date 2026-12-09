<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Onboarding\MonthlyBusinessApprovalService;
use App\Domain\CommercialBilling\Onboarding\MonthlyEnrollment;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessSubscription;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\TestMonthlyEnrollment;
use Tests\TestCase;

/**
 * Monthly onboarding approval on REAL PostgreSQL (disposable container only), from separate PHP processes: a double approval ends with one
 * subscription and one model-history row, and an approval racing the archive of its plan ends in exactly one consistent state.
 */
class PostgresMonthlyApprovalAtomicityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        config(['commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.monthly.onboarding_enabled' => true]);
        $this->app->bind(MonthlyEnrollment::class, TestMonthlyEnrollment::class);
        if (! Schema::hasTable('plan_worker_barriers')) {
            Schema::create('plan_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    private function version(): SubscriptionPlanVersion
    {
        $plan = SubscriptionPlan::create(['slug' => 'pg-onb-'.Str::lower(Str::random(8)), 'internal_name' => 'PG onboarding', 'status' => 'published', 'visibility' => 'public', 'ever_published' => true]);
        $version = SubscriptionPlanVersion::create([
            'plan_id' => $plan->id, 'version' => 1, 'name' => 'PG', 'price_minor' => 500000, 'currency' => 'PKR', 'interval' => 'month',
            'features' => ['ai_bot', 'order_placement'], 'limits' => [], 'status' => 'published', 'published_at' => now(),
        ]);
        $plan->update(['current_version_id' => $version->id]);

        return $version;
    }

    private function pending(): Business
    {
        return Business::create([
            'name' => 'PG Onboard '.uniqid(), 'slug' => 'pg-onboard-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => false, 'approval_status' => 'pending', 'requested_plan' => 'trial',
        ]);
    }

    /** @return array<string, int> */
    private function counts(Business $business): array
    {
        return [
            'subscriptions' => BusinessSubscription::where('business_id', $business->id)->count(),
            'model_rows' => BusinessCommercialModel::where('business_id', $business->id)->count(),
            'legacy' => Subscription::where('business_id', $business->id)->count(),
            'pricing' => BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count(),
            'modes' => BusinessBillingMode::where('business_id', $business->id)->count(),
        ];
    }

    /** @param list<array<string, mixed>> $jobs @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'onb-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/onboarding_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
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

    public function test_a_double_approval_race_creates_one_subscription_and_one_history_row(): void
    {
        $version = $this->version();
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->pending();

        $results = $this->workers(array_fill(0, 8, ['action' => 'approve', 'business_id' => $business->id, 'version_id' => $version->id, 'admin_id' => (string) $admin->id]));

        $won = collect($results)->filter(fn ($r) => ($r['ok'] ?? false) && isset($r['result']));
        $this->assertCount(1, $won, json_encode($results));
        $this->assertTrue(collect($results)->filter(fn ($r) => ! isset($r['result']))->every(fn ($r) => ($r['refused'] ?? '') === 'BUSINESS_ALREADY_APPROVED'), json_encode($results));
        $this->assertSame(['subscriptions' => 1, 'model_rows' => 1, 'legacy' => 0, 'pricing' => 0, 'modes' => 0], $this->counts($business));
        $fresh = $business->fresh();
        $this->assertSame(['approved', true], [$fresh->approval_status, (bool) $fresh->is_active]);
        $this->assertSame(14 * 86_400, (int) $fresh->trial_started_at->diffInSeconds($fresh->trial_ends_at, true));
        $this->assertSame($won->first()['result']['subscription_id'], BusinessSubscription::where('business_id', $business->id)->value('id'));
    }

    public function test_an_approval_racing_the_archive_of_its_plan_ends_in_one_consistent_state(): void
    {
        foreach (range(1, 4) as $round) {
            $version = $this->version();
            $admin = User::factory()->create(['is_superadmin' => true]);
            $business = $this->pending();

            $results = $this->workers([
                ['action' => 'approve', 'business_id' => $business->id, 'version_id' => $version->id, 'admin_id' => (string) $admin->id],
                ['action' => 'archive', 'plan_id' => $version->plan_id],
            ]);

            $this->assertTrue(collect($results)->every(fn ($r) => $r['ok'] === true), "round {$round}: ".json_encode($results));
            $counts = $this->counts($business);
            $fresh = $business->fresh();
            if ($fresh->approval_status === 'approved') {
                $this->assertSame(['subscriptions' => 1, 'model_rows' => 1, 'legacy' => 0, 'pricing' => 0, 'modes' => 0], $counts, "round {$round}");
                $this->assertNotNull($fresh->trial_started_at);
            } else {
                $this->assertSame('pending', $fresh->approval_status, "round {$round}");
                $this->assertSame(array_fill_keys(array_keys($counts), 0), $counts, "round {$round}: a refused approval left records");
                $this->assertNull($fresh->trial_started_at);
                $this->assertSame('PLAN_NOT_AVAILABLE', collect($results)->pluck('refused')->filter()->first(), "round {$round}");
            }
            $this->assertSame('archived', SubscriptionPlan::find($version->plan_id)->status);
        }
    }

    public function test_a_failure_after_the_history_row_leaves_no_trace_on_postgresql(): void
    {
        $version = $this->version();
        $business = $this->pending();
        TestMonthlyEnrollment::$failWith = new \RuntimeException('enrollment down');
        try {
            app(MonthlyBusinessApprovalService::class)->approve($business->id, ['plan_version_id' => $version->id, 'reason' => 'pg rollback', 'reconsent_required' => false], (string) User::factory()->create(['is_superadmin' => true])->id);
            $this->fail('expected failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('enrollment down', $e->getMessage());
        } finally {
            TestMonthlyEnrollment::reset();
        }

        $this->assertSame('pending', $business->fresh()->approval_status);
        $this->assertSame(['subscriptions' => 0, 'model_rows' => 0, 'legacy' => 0, 'pricing' => 0, 'modes' => 0], $this->counts($business));
    }
}
