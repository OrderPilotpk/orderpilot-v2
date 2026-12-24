<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionUpgradeRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\TestCase;

/**
 * Upgrade requests on REAL PostgreSQL (disposable container only), each caller in its own PHP process through the real HTTP routes:
 * simultaneous asks from one restaurant leave one pending request; an approval racing a rejection and the owner's withdrawal ends in exactly
 * one terminal state, and the plan change is scheduled if and only if that state is "approved". Named PostgresMonthly* so it runs after
 * PostgresBillingMigrationRollbackTest.
 */
class PostgresMonthlyUpgradeRequestRaceTest extends TestCase
{
    use LifecycleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.subscription.upgrade_requests_enabled' => true]);
        if (! Schema::hasTable('plan_worker_barriers')) {
            Schema::create('plan_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    /** @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'upg-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/upgrade_request_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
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

    /** @return array{0: \App\Models\Business, 1: User, 2: User, 3: array<string, mixed>, 4: BusinessSubscription} */
    private function world(): array
    {
        $current = $this->publishedVersion(['ai_bot', 'order_placement'], [], 300000, 'WhatsApp');
        $target = $this->publishedVersion(['public_storefront', 'web_ordering'], [], 400000, 'QR and Web');
        SubscriptionPlan::query()->whereKey($target->plan_id)->update(['current_version_id' => $target->id]);
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $subscription = app(SubscriptionService::class)->start($business, $current, CarbonImmutable::now());
        app(SubscriptionService::class)->grantComplimentary($subscription->id, 1, 'fixture coverage', (string) Str::uuid(), null, CarbonImmutable::now());   // a boundary to schedule against

        return [$business, $owner, $admin, ['plan_id' => $target->plan_id, 'version_id' => $target->id, 'price' => 400000], $subscription];
    }

    private function job(User $user, string $method, string $path, $business = null, array $body = []): array
    {
        return ['user_id' => $user->id, 'method' => $method, 'path' => $path, 'business_id' => $business?->id, 'body' => $body];
    }

    public function test_simultaneous_asks_from_one_restaurant_leave_exactly_one_pending_request(): void
    {
        foreach (range(1, 4) as $round) {
            [$business, $owner, , $target] = $this->world();
            $ask = $this->job($owner, 'POST', 'billing/subscription/upgrade-requests', $business, ['feature' => 'plan_change', 'plan_version_id' => $target['version_id']]);
            $results = $this->workers([$ask, $ask, $ask, $ask]);

            $this->assertSame(1, SubscriptionUpgradeRequest::query()->where('business_id', $business->id)->where('status', 'pending')->count(), "round {$round}: one pending request, never two");
            $this->assertCount(1, array_filter($results, fn ($r) => $r['status'] === 201), "round {$round}: exactly one create; the others replay it");
        }
    }

    public function test_an_approval_racing_a_rejection_and_a_withdrawal_ends_in_one_terminal_state_consistent_with_the_schedule(): void
    {
        foreach (range(1, 8) as $round) {
            [$business, $owner, $admin, $target, $subscription] = $this->world();
            $request = SubscriptionUpgradeRequest::query()->create([
                'business_id' => $business->id, 'feature_key' => 'plan_change', 'requested_plan_id' => $target['plan_id'], 'requested_plan_version_id' => $target['version_id'],
                'accepted_price_minor' => $target['price'], 'status' => SubscriptionUpgradeRequest::PENDING, 'requested_by' => $owner->id,
            ]);
            $this->workers([
                $this->job($admin, 'POST', "superadmin/subscription-billing/upgrade-requests/{$request->id}/approve", null, ['note' => 'race approve']),
                $this->job($admin, 'POST', "superadmin/subscription-billing/upgrade-requests/{$request->id}/reject", null, ['note' => 'race reject']),
                $this->job($owner, 'DELETE', "billing/subscription/upgrade-requests/{$request->id}", $business),
                $this->job($admin, 'POST', "superadmin/subscription-billing/upgrade-requests/{$request->id}/approve", null, ['note' => 'race approve again']),
            ]);

            $final = $request->fresh();
            $this->assertContains($final->status, ['approved', 'declined', 'withdrawn'], "round {$round}: decided exactly once");
            $scheduled = $subscription->fresh()->scheduled_plan_version_id;
            if ($final->status === 'approved') {
                $this->assertSame($target['version_id'], $scheduled, "round {$round}: approved means the plan change is scheduled");
            } else {
                $this->assertNull($scheduled, "round {$round}: {$final->status} means nothing was scheduled");
            }
        }
    }
}
