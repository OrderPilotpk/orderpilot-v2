<?php

namespace Tests\PostgresConcurrency;

use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\CommercialBilling\Contribution\RestaurantContributionService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\AiProviderCall;
use App\Models\AiProviderInvoiceRecord;
use App\Models\Business;
use App\Models\FxRateSnapshot;
use App\Models\User;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 4 on real PostgreSQL: the contribution report's AI cost equals the database's own exact sum of the source rows, parallel
 * financialization counts every call exactly once, and one provider invoice reference is recorded once.
 * Run with: php vendor/bin/phpunit -c phpunit.pgsql.xml --filter PostgresAiCostAccountingTest
 *
 * The suites share one database without refresh, so every assertion is scoped to this test's own restaurants and a period
 * (2025) no other suite writes calls in.
 */
class PostgresAiCostAccountingTest extends TestCase
{
    private const START = '2025-03-01 00:00:00';

    private const END = '2025-04-01 00:00:00';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('ai_provider_invoice_records'), 'Run the migrations on the disposable database first.');
        if (! Schema::hasTable('wallet_worker_barriers')) {
            Schema::create('wallet_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_the_report_equals_the_exact_database_sum_of_provider_costs(): void
    {
        $businesses = collect(range(1, 3))->map(fn () => $this->business());
        // random_int, not a seeded mt_rand: seeding the global generator would also make Faker repeat user emails across runs.
        foreach ($businesses as $business) {
            foreach (range(1, 120) as $n) {
                $usd = sprintf('0.%012d', random_int(1, 999_999_999_999));
                $pkr = DecimalMath::multiply($usd, '279.873456120001');
                $this->aiCall($business, ['provider_cost_usd' => $usd, 'provider_cost_pkr' => $pkr, 'financial_status' => 'internal_only', 'started_at' => Carbon::parse(self::START)->addMinutes($n * 337)]);
            }
            $this->aiCall($business, ['provider_mode' => 'business_api', 'provider_cost_usd' => '7', 'provider_cost_pkr' => '1959', 'financial_status' => 'not_billable', 'started_at' => self::START]);
        }

        $rows = collect(app(RestaurantContributionService::class)->forPeriod(Carbon::parse(self::START), Carbon::parse(self::END))['rows'])->keyBy('business.id');

        foreach ($businesses as $business) {
            $sql = DB::selectOne("SELECT COALESCE(SUM(provider_cost_pkr), 0)::text AS pkr, COUNT(*) AS n FROM ai_provider_calls WHERE business_id = ? AND provider_mode = 'managed' AND COALESCE(started_at, created_at) >= ? AND COALESCE(started_at, created_at) < ?", [$business->id, self::START, self::END]);
            $row = $rows[(string) $business->id];
            $this->assertSame(DecimalMath::normalize($sql->pkr), $row['ai_cost']['estimated_pkr_exact'], 'bcmath sum = PostgreSQL numeric sum, to 12 decimals');
            $this->assertSame((int) $sql->n, $row['ai_cost']['calls']['resolved']);
            $this->assertSame(DecimalMath::toMinorUnitsHalfUp($sql->pkr), $row['ai_cost']['estimated']['minor']);
            $this->assertSame(1, $row['ai_cost']['calls']['restaurant_paid_byok']);
        }
    }

    public function test_parallel_financialization_counts_every_call_exactly_once(): void
    {
        $business = $this->business();
        // One snapshot for March 2025, reused on a rerun: two overlapping snapshots would (correctly) make the FX unresolvable.
        FxRateSnapshot::query()->firstOrCreate(
            ['base_currency' => 'USD', 'quote_currency' => 'PKR', 'effective_from' => '2025-03-01 00:00:00'],
            ['rate' => '280.25', 'effective_until' => '2025-04-01 00:00:00', 'source' => 'manual', 'source_reference' => 'pg-ai-cost-test'],
        );
        $expected = '0';
        foreach (range(1, 40) as $n) {
            $usd = '0.0'.str_pad((string) ($n * 37), 4, '0', STR_PAD_LEFT);
            $expected = DecimalMath::add($expected, DecimalMath::multiply($usd, '280.25'));
            $this->aiCall($business, ['provider_cost_usd' => $usd, 'provider_cost_pkr' => null, 'financial_status' => 'pending', 'started_at' => Carbon::parse('2025-03-10 00:00:00')->addMinutes($n)]);
        }
        $walletRows = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count();

        $results = $this->workers(array_fill(0, 6, ['action' => 'financialize_ai_calls']));

        $this->assertTrue(collect($results)->every(fn (array $r) => $r['ok'] === true), json_encode($results));
        $this->assertSame(40, AiProviderCall::withoutGlobalScopes()->where('business_id', $business->id)->where('financial_status', 'internal_only')->whereNotNull('provider_cost_pkr')->count());
        $row = app(RestaurantContributionService::class)->forPeriod(Carbon::parse(self::START), Carbon::parse(self::END), (string) $business->id)['rows'][0];
        $this->assertSame([40, 0, DecimalMath::normalize($expected)], [$row['ai_cost']['calls']['resolved'], $row['ai_cost']['calls']['unconverted'], $row['ai_cost']['estimated_pkr_exact']], 'no call counted twice, none lost');
        $this->assertSame($walletRows, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'AI cost never reaches a wallet');
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);
    }

    public function test_one_invoice_reference_recorded_in_parallel_is_stored_once(): void
    {
        $reference = 'PG-INV-'.Str::upper(Str::random(8));
        $results = $this->workers(array_fill(0, 6, [
            'action' => 'record_ai_invoice', 'provider' => 'gemini', 'period_start' => self::START, 'period_end' => self::END,
            'amount_usd' => '12.5', 'reference' => $reference, 'admin_id' => (string) $this->admin->id,
        ]));

        $this->assertCount(1, collect($results)->where('ok', true), json_encode($results));
        $this->assertTrue(collect($results)->where('ok', false)->every(fn (array $r) => str_contains((string) $r['error'], 'AI_PROVIDER_INVOICE_DUPLICATE')), json_encode($results));
        $this->assertSame(1, AiProviderInvoiceRecord::query()->where('invoice_reference', $reference)->count());
    }

    // --------------------------------------------------------------------------------------------------------------

    private function business(): Business
    {
        return Business::create([
            'name' => 'PG AI Cost '.uniqid(), 'slug' => 'pg-ai-cost-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    private function aiCall(Business $business, array $overrides): AiProviderCall
    {
        return AiProviderCall::withoutGlobalScopes()->create($overrides + [
            'business_id' => $business->id, 'provider' => 'gemini', 'call_type' => 'generate_content', 'provider_mode' => 'managed',
            'requested_model' => 'gemini-3.6-flash', 'status' => 'success', 'metering_state' => 'finalized', 'cost_status' => 'calculated',
        ]);
    }

    /** @param  list<array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function workers(array $jobs): array
    {
        $barrier = 'aicost-'.str_replace('-', '', (string) Str::uuid());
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
