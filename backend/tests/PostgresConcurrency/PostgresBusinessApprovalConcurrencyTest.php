<?php

namespace Tests\PostgresConcurrency;

use App\Domain\Business\Services\BusinessApprovalService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Database\Seeders\PlanSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 2 under real parallel load (separate PHP processes, one PostgreSQL database): one approval per business (D3), a
 * reject racing an approve, and top-up reversals racing 0% trial holds and paid holds (D5).
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresBusinessApprovalConcurrencyTest
 */
class PostgresBusinessApprovalConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasColumn('businesses', 'trial_started_at'), 'Run the migrations on the disposable database first.');
        $this->seed(PlanSeeder::class);

        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    public function test_parallel_approvals_of_one_business_approve_it_once(): void
    {
        $business = $this->pendingBusiness();
        $admin = User::factory()->create(['is_superadmin' => true]);

        $results = $this->workers(array_fill(0, 8, ['action' => 'approve_business', 'business_id' => $business->id, 'admin_id' => (string) $admin->id]));

        $won = collect($results)->where('ok', true);
        $this->assertCount(1, $won, json_encode($results));
        $this->assertTrue(collect($results)->where('ok', false)->every(fn (array $r) => ($r['class'] ?? '') === 'App\Domain\Business\Services\BusinessApprovalException' && str_contains((string) $r['error'], 'already approved')), json_encode($results));

        $fresh = $business->fresh();
        $this->assertSame('approved', $fresh->approval_status);
        $this->assertSame(14 * 86_400, (int) $fresh->trial_started_at->diffInSeconds($fresh->trial_ends_at, true));
        $this->assertSame($won->first()['result']['trial_ends_at'], $fresh->trial_ends_at->toIso8601String());
        $this->assertSame(2, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'one trial and one paid version');
        $this->assertSame(1, BusinessBillingMode::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, Subscription::where('business_id', $business->id)->count());
    }

    public function test_an_approval_racing_a_rejection_ends_in_exactly_one_consistent_state(): void
    {
        foreach (range(1, 3) as $round) {
            $business = $this->pendingBusiness();
            $admin = User::factory()->create(['is_superadmin' => true]);
            $jobs = [];
            foreach (range(1, 3) as $n) {
                $jobs[] = ['action' => 'approve_business', 'business_id' => $business->id, 'admin_id' => (string) $admin->id];
                $jobs[] = ['action' => 'reject_business', 'business_id' => $business->id];
            }

            $results = $this->workers($jobs);

            $this->assertCount(1, collect($results)->where('ok', true), "round {$round}: ".json_encode($results));
            $fresh = $business->fresh();
            $versions = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count();
            if ($fresh->approval_status === 'approved') {
                $this->assertSame([true, 2], [(bool) $fresh->is_active, $versions]);
                $this->assertNotNull($fresh->trial_started_at);
            } else {
                $this->assertSame('rejected', $fresh->approval_status);
                $this->assertSame([false, 0, null], [(bool) $fresh->is_active, $versions, $fresh->trial_started_at]);
                $this->assertFalse(Subscription::where('business_id', $business->id)->exists());
            }
        }
    }

    public function test_a_top_up_reversal_racing_trial_and_paid_holds_never_overspends_and_never_blocks_a_zero_hold(): void
    {
        [$business, $admin, $topUp] = $this->approvedFundedBusiness(60_000);
        $wallet = app(WalletService::class);
        $wallet->reserve($business->id, 50_000, WalletService::SOURCE_ORDER, 'settled-order', 'settled-order:reserve');
        $wallet->settle($business->id, WalletService::SOURCE_ORDER, 'settled-order', 50_000, 'settled-order:settle');
        $this->assertSame(10_000, $wallet->summary($business->id)['available_minor']);

        $jobs = [['action' => 'reverse_topup', 'topup_id' => $topUp->id, 'admin_id' => (string) $admin->id]];
        foreach (range(1, 6) as $n) {
            $jobs[] = ['action' => 'reserve', 'business_id' => $business->id, 'amount_minor' => 0, 'source_id' => "trial-order-{$n}", 'key' => "trial-order-{$n}:reserve"];
            $jobs[] = ['action' => 'reserve', 'business_id' => $business->id, 'amount_minor' => 5_000, 'source_id' => "paid-order-{$n}", 'key' => "paid-order-{$n}:reserve"];
        }

        $results = collect($this->workers($jobs));

        $this->assertTrue($results->first()['ok'], json_encode($results->first()));
        $zero = $results->slice(1)->filter(fn ($r, $i) => $i % 2 === 1);
        $paid = $results->slice(1)->filter(fn ($r, $i) => $i % 2 === 0);
        $this->assertTrue($zero->every(fn (array $r) => $r['ok'] === true), 'a zero hold is never refused, even on a negative wallet: '.json_encode($zero->values()));
        $paidOk = $paid->where('ok', true)->count();
        $this->assertLessThanOrEqual(2, $paidOk, 'at most the 10,000 that was available before the reversal can be held');
        $this->assertTrue($paid->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'WALLET_INSUFFICIENT_FUNDS')), json_encode($paid->values()));

        $summary = $wallet->summary($business->id);
        $this->assertSame(-50_000, $summary['balance_minor']);
        $this->assertSame(5_000 * $paidOk, $summary['reserved_minor']);
        $this->assertSame(6 + $paidOk, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->where('source_id', '!=', 'settled-order')->count());
        $this->assertSame(['ok' => true, 'issues' => []], $wallet->verifyIntegrity($business->id));
    }

    public function test_parallel_reversals_of_one_top_up_reverse_it_once(): void
    {
        [$business, $admin, $topUp] = $this->approvedFundedBusiness(100_000);

        $results = $this->workers(array_fill(0, 6, ['action' => 'reverse_topup', 'topup_id' => $topUp->id, 'admin_id' => (string) $admin->id]));

        $this->assertGreaterThanOrEqual(1, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->count());
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);
        $this->assertSame(WalletTopUp::STATUS_REVERSED, $topUp->fresh()->status);
        $this->assertSame(['ok' => true, 'issues' => []], app(WalletService::class)->verifyIntegrity($business->id));
    }

    private function pendingBusiness(): Business
    {
        return Business::create([
            'name' => 'PG Approval '.uniqid(), 'slug' => 'pg-approval-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => false, 'approval_status' => 'pending', 'requested_plan' => 'business',
        ]);
    }

    /** @return array{0: Business, 1: User, 2: WalletTopUp} */
    private function approvedFundedBusiness(int $amountMinor): array
    {
        $business = $this->pendingBusiness();
        $admin = User::factory()->create(['is_superadmin' => true]);
        app(BusinessApprovalService::class)->approve($business->id, [], (string) $admin->id);
        $owner = User::factory()->create();
        $unique = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_PENDING,
            'idempotency_key' => 'pg-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
            'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
            'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ]);
        app(WalletTopUpService::class)->verify($topUp->id, (string) $admin->id);

        return [$business->fresh(), $admin, $topUp->fresh()];
    }

    /** @param  list<array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'approval-'.str_replace('-', '', (string) Str::uuid());
        $count = count($jobs);
        $processes = [];
        $pipesByProcess = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/wallet_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) $count];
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
