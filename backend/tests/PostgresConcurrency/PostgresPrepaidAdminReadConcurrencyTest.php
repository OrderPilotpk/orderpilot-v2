<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Admin\PrepaidAdminReadService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 9 on real PostgreSQL: the SuperAdmin PAYG reports are read in ONE consistent snapshot, so they never show a false
 * "ledger mismatch" while money moves; and after a burst of parallel financial actions (including a double-submitted
 * verification) every reported figure equals the immutable ledger summed independently in SQL.
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresPrepaidAdminReadConcurrencyTest
 *
 * The suites share one database without refresh: every restaurant is unique to the run.
 */
class PostgresPrepaidAdminReadConcurrencyTest extends TestCase
{
    private const CONFIG = ['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('commercial_finance_incidents'), 'Run the migrations on the disposable database first.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
        config(self::CONFIG);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_reports_never_show_a_false_ledger_mismatch_while_money_moves(): void
    {
        $business = $this->restaurant();
        $this->verified($business, 100_000);
        $pending = $this->pending($business, 50_000);
        $id = (string) $business->id;

        $jobs = [['action' => 'verify_topup', 'topup_id' => $pending, 'admin_id' => (string) $this->admin->id, 'config' => self::CONFIG]];
        foreach (range(1, 3) as $i) {
            $jobs[] = ['action' => 'ledger_churn', 'business_id' => $id, 'rounds' => 120, 'config' => self::CONFIG];
        }
        foreach (range(1, 3) as $i) {
            $jobs[] = ['action' => 'read_prepaid', 'business_id' => $id, 'reads' => 25, 'config' => self::CONFIG];
        }
        $results = collect($this->workers($jobs));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $readers = $results->slice(4, 3);
        $this->assertSame([75, 0], [$readers->sum('result.reads'), $readers->sum('result.inconsistent')], 'every read saw the wallet and its ledger agree: '.json_encode($readers->all()));
        $this->assertSame(360, $results->slice(1, 3)->sum('result.rounds'));

        // At rest, the report equals the canonical wallet and the ledger.
        $detail = app(PrepaidAdminReadService::class)->detail($business->fresh());
        $summary = app(WalletService::class)->summary($id);
        $this->assertSame($summary, $detail['wallet']);
        $this->assertTrue($detail['ledger']['matches_wallet'] && $detail['ledger']['integrity']['ok']);
        $this->assertSame(150_000 - 100 * 180, $summary['balance_minor'], '180 settled holds of 100; the other 180 were released; the 50,000 top-up credited once');
        $this->assertSame(0, $summary['reserved_minor']);
    }

    public function test_after_parallel_financial_actions_every_reported_figure_equals_the_ledger_summed_in_sql(): void
    {
        $business = $this->restaurant();
        $t0 = $this->verified($business, 60_000);   // recalled below
        $this->verified($business, 10_000);          // never recalled: the holds of the churn worker stay affordable in any order
        $t1 = $this->pending($business, 40_000);
        $t2 = $this->pending($business, 20_000);
        $id = (string) $business->id;
        $admin = (string) $this->admin->id;

        $jobs = [
            ['action' => 'verify_topup', 'topup_id' => $t1, 'admin_id' => $admin, 'config' => self::CONFIG],
            ['action' => 'verify_topup', 'topup_id' => $t2, 'admin_id' => $admin, 'config' => self::CONFIG],
            ['action' => 'verify_topup', 'topup_id' => $t2, 'admin_id' => $admin, 'config' => self::CONFIG], // a double submission
            ['action' => 'verify_topup', 'topup_id' => $t2, 'admin_id' => $admin, 'config' => self::CONFIG],
            ['action' => 'reverse_topup', 'topup_id' => $t0, 'admin_id' => $admin, 'config' => self::CONFIG],
            ['action' => 'reverse_topup', 'topup_id' => $t0, 'admin_id' => $admin, 'config' => self::CONFIG], // a double submission
            ['action' => 'ledger_churn', 'business_id' => $id, 'rounds' => 40, 'config' => self::CONFIG],
            ['action' => 'read_prepaid', 'business_id' => $id, 'reads' => 10, 'config' => self::CONFIG],
        ];
        $results = collect($this->workers($jobs));

        $this->assertTrue($results->every(fn (array $r) => $r['ok'] === true), json_encode($results->all()));
        $this->assertSame(0, $results->last()['result']['inconsistent']);

        // The truth, summed independently from the immutable rows.
        $ledger = DB::table('wallet_transactions')->where('business_id', $id);
        $credits = fn (string $topUp) => (clone $ledger)->where('type', 'credit')->where('source_id', $topUp)->count();
        $this->assertSame([1, 1, 1], [$credits($t0), $credits($t1), $credits($t2)], 'each top-up was credited exactly once, double submissions included');
        $this->assertSame(1, (clone $ledger)->where('type', 'reversal')->where('source_id', $t0)->count(), 'the recalled top-up was reversed once');
        $balanceFromRows = (int) (clone $ledger)->sum('balance_delta_minor');
        $creditSum = (int) (clone $ledger)->where('type', 'credit')->sum('amount_minor');
        $reversalSum = (int) (clone $ledger)->where('type', 'reversal')->sum('amount_minor');
        $debitSum = (int) (clone $ledger)->where('type', 'debit')->sum('amount_minor');

        $detail = app(PrepaidAdminReadService::class)->detail($business->fresh());
        $this->assertSame($balanceFromRows, $detail['wallet']['balance_minor']);
        $this->assertSame([$creditSum, $reversalSum, $debitSum], [$detail['ledger']['breakdown']['topup_credits_minor'], $detail['ledger']['breakdown']['topup_reversals_minor'], $detail['ledger']['breakdown']['commission_debits_minor']]);
        $this->assertSame([130_000, 60_000, 2_000], [$creditSum, $reversalSum, $debitSum], '20 of the 40 churn holds were settled at 100 each');
        $this->assertSame(130_000 - 60_000 - $debitSum, $detail['wallet']['balance_minor']);
        $this->assertSame(['verified' => 3, 'reversed' => 1, 'pending' => 0], [
            'verified' => $detail['topups']['verified']['count'], 'reversed' => $detail['topups']['reversed']['count'], 'pending' => $detail['topups']['pending']['count'],
        ]);
        $this->assertTrue($detail['ledger']['matches_wallet'] && $detail['ledger']['integrity']['ok']);

        $row = collect(app(PrepaidAdminReadService::class)->restaurants(['search' => $business->name])->items())->firstWhere('id', $id);
        $this->assertSame(app(WalletService::class)->summary($id)['available_minor'], $row['wallet']['available_minor']);
        $this->assertNotContains($id, app(PrepaidAdminReadService::class)->mismatchedBusinessIds());
    }

    // --------------------------------------------------------------------------------------------------------------

    private function restaurant(): Business
    {
        $business = Business::create([
            'name' => 'PG Admin '.uniqid(), 'slug' => 'pg-admin-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $start = now()->subDays(40)->startOfSecond();
        app(BillingModeService::class)->assignToNewBusiness($business);
        // An explicit override at the Phase 3 terms, so no global price leaks into later suites sharing this database.
        app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 500, 'minimum_fee_minor' => null, 'maximum_fee_minor' => null, 'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR',
            'effective_from' => $start->copy()->addDays(14), 'pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE,
        ]);
        $business->forceFill(['trial_started_at' => $start, 'trial_ends_at' => $start->copy()->addDays(14)])->save();

        return $business->fresh();
    }

    private function pending(Business $business, int $amountMinor): string
    {
        $owner = User::factory()->create();
        $unique = Str::lower(Str::random(12));

        return (string) WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_PENDING,
            'idempotency_key' => 'pg-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
            'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
            'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ])->id;
    }

    private function verified(Business $business, int $amountMinor): string
    {
        $id = $this->pending($business, $amountMinor);
        app(WalletTopUpService::class)->verify($id, (string) $this->admin->id);

        return $id;
    }

    /** @param  list<array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'padmin-'.str_replace('-', '', (string) Str::uuid());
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
