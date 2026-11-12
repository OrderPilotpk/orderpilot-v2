<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 6 on real PostgreSQL: paid add-on purchases (enabled only inside these worker processes, with TEST-ONLY terms) are
 * serialized per restaurant. A retried request with one idempotency key debits once; concurrent distinct purchases never
 * overspend the wallet and produce contiguous, non-overlapping periods; and the ledger stays consistent.
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresAddonEntitlementConcurrencyTest
 *
 * The suites share one database without refresh: every restaurant and SKU is unique to the run.
 */
class PostgresAddonEntitlementConcurrencyTest extends TestCase
{
    private const PRICE = 99_900;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('business_addon_purchases'), 'Run the migrations on the disposable database first.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_six_retries_of_one_purchase_debit_the_wallet_once(): void
    {
        $sku = $this->sku();
        $business = $this->fundedRestaurant(500_000);
        $key = 'retry-'.Str::random(8);

        $results = collect($this->workers(array_fill(0, 6, ['action' => 'purchase_addon', 'business_id' => (string) $business->id, 'sku' => $sku, 'key' => $key,
            'config' => ['commercial_billing.addon_purchases_enabled' => true, 'commercial_billing.prepaid_enabled' => true]])));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame(1, $results->pluck('result.id')->unique()->count(), 'every retry returns the same period');
        $this->assertSame([1, 5], [$results->where('result.replayed', false)->count(), $results->where('result.replayed', true)->count()]);
        $this->assertSame(1, BusinessAddonPurchase::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('source_type', WalletService::SOURCE_ADDON)->where('type', WalletTransaction::TYPE_DEBIT)->count());
        $this->assertSame(500_000 - self::PRICE, app(WalletService::class)->summary((string) $business->id)['balance_minor']);
        $this->assertTrue(app(WalletService::class)->verifyIntegrity((string) $business->id)['ok']);
    }

    public function test_concurrent_distinct_purchases_never_overspend_and_periods_are_contiguous(): void
    {
        $sku = $this->sku();
        $business = $this->fundedRestaurant(2 * self::PRICE + 50_000); // enough for exactly two periods

        $results = collect($this->workers(array_map(fn (int $n) => ['action' => 'purchase_addon', 'business_id' => (string) $business->id, 'sku' => $sku, 'key' => "k{$n}-".Str::random(6),
            'config' => ['commercial_billing.addon_purchases_enabled' => true, 'commercial_billing.prepaid_enabled' => true]], range(1, 6))));

        $this->assertSame(2, $results->where('ok', true)->count(), json_encode($results->all()));
        $this->assertTrue($results->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'ADDON_INSUFFICIENT_FUNDS')), json_encode($results->all()));
        $periods = BusinessAddonPurchase::query()->where('business_id', $business->id)->orderBy('period_starts_at')->get();
        $this->assertSame(['purchase', 'renewal'], $periods->pluck('kind')->all());
        $this->assertEquals($periods[0]->period_ends_at, $periods[1]->period_starts_at, 'contiguous, never overlapping');
        $summary = app(WalletService::class)->summary((string) $business->id);
        $this->assertSame([50_000, 0], [$summary['balance_minor'], $summary['reserved_minor']], 'two exact debits, nothing left held');
        $this->assertGreaterThanOrEqual(0, $summary['available_minor']);
        $this->assertTrue(app(WalletService::class)->verifyIntegrity((string) $business->id)['ok']);
    }

    /** Review P1: no paid purchase while the trial covers the add-on, even under concurrent retries; nothing held or debited. */
    public function test_parallel_purchases_during_the_trial_are_all_refused_and_touch_nothing(): void
    {
        $sku = $this->sku();
        $business = $this->fundedRestaurant(500_000);
        $start = now()->subDays(3)->startOfSecond();
        $business->forceFill(['trial_started_at' => $start, 'trial_ends_at' => $start->copy()->addDays(14)])->save();
        $walletRows = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count();

        $results = collect($this->workers(array_map(fn (int $n) => ['action' => 'purchase_addon', 'business_id' => (string) $business->id, 'sku' => $sku, 'key' => "t{$n}-".Str::random(6),
            'config' => ['commercial_billing.addon_purchases_enabled' => true, 'commercial_billing.prepaid_enabled' => true]], range(1, 6))));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === false && str_contains((string) $r['error'], 'ADDON_TRIAL_ACTIVE')), json_encode($results->all()));
        $this->assertSame(0, BusinessAddonPurchase::query()->where('business_id', $business->id)->count());
        $this->assertSame($walletRows, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'nothing held or debited');
        $this->assertSame([500_000, 0], [app(WalletService::class)->summary((string) $business->id)['balance_minor'], app(WalletService::class)->summary((string) $business->id)['reserved_minor']]);
        $fresh = $business->fresh();
        $this->assertSame([$start->toDateTimeString(), $start->copy()->addDays(14)->toDateTimeString()], [$fresh->trial_started_at->toDateTimeString(), $fresh->trial_ends_at->toDateTimeString()], 'trial dates untouched');
    }

    public function test_core_entitlements_never_touch_the_wallet_under_load(): void
    {
        $business = $this->fundedRestaurant(100_000);
        $before = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count();
        foreach (range(1, 50) as $i) {
            $this->assertSame(Entitlement::CORE, app(EntitlementResolver::class)->resolve($business->fresh(), 'ai_bot')->state);
        }
        $this->assertSame($before, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    // --------------------------------------------------------------------------------------------------------------

    /** A TEST-ONLY approved SKU unique to this run (real SKUs and prices await product approval). */
    private function sku(): string
    {
        $sku = 'pgtest_'.Str::lower(Str::random(10));
        app(AddonCatalogService::class)->recordVersion($sku, 'PG test '.$sku, ['table_ordering'], self::PRICE, 30, 'approved', now()->subDay(), 'TEST-ONLY', null, (string) $this->admin->id);

        return $sku;
    }

    private function fundedRestaurant(int $amountMinor): Business
    {
        $business = Business::create([
            'name' => 'PG Addon '.uniqid(), 'slug' => 'pg-addon-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        app(BillingModeService::class)->assignToNewBusiness($business);
        $owner = User::factory()->create();
        $unique = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_PENDING,
            'idempotency_key' => 'pg-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
            'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
            'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ]);
        app(WalletTopUpService::class)->verify($topUp->id, (string) $this->admin->id);

        return $business->fresh();
    }

    /** @param  list<array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'addon-'.str_replace('-', '', (string) Str::uuid());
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
