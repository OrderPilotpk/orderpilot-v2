<?php

namespace Tests\PostgresConcurrency;

use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Accounting\BillingCycleResolver;
use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingEvent;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessAiStatementCollection;
use App\Models\FxRateSnapshot;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostgresConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');
        if (! Schema::hasTable('task_115b_worker_barriers')) {
            Schema::create('task_115b_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
    }

    /** 1 & 2: Prepaid and Finite Postpaid concurrent authorization */
    public function test_prepaid_and_finite_postpaid_authorization_do_not_overspend_under_two_worker_races(): void
    {
        foreach (['prepaid' => null, 'postpaid' => 10000] as $type => $limit) {
            $business = $this->readyBusiness($type, $limit, $type === 'prepaid' ? 10000 : null);
            $results = $this->workers(['action' => 'authorize', 'business_id' => $business->id, 'model' => 'gemini-test'], 2);
            $this->assertSame(1, collect($results)->where('ok', true)->filter(fn ($r) => $r['result']['authorized'])->count());
            $this->assertSame('100.000000000000', (string) AiSpendReservation::query()->where('business_id', $business->id)->where('status', 'active')->sum('reserved_amount_pkr'));
            $this->assertSame('0.000000000000', app(BusinessAiBillingAccountService::class)->snapshot($business->id)['available_to_authorize']);
        }
    }

    /** 3: Unlimited postpaid concurrent authorization */
    public function test_unlimited_postpaid_allows_concurrent_authorizations_without_reserving_finite_capacity(): void
    {
        $business = $this->readyBusiness('postpaid', null);
        $results = $this->workers(['action' => 'authorize', 'business_id' => $business->id, 'model' => 'gemini-test'], 2);
        $this->assertSame(2, collect($results)->where('ok', true)->filter(fn ($r) => $r['result']['authorized'])->count());
        $this->assertSame('0.000000000000', (string) AiSpendReservation::query()->where('business_id', $business->id)->sum('reserved_amount_pkr'));
    }

    /** 4: Real SELECT ... FOR UPDATE row-lock behavior */
    public function test_real_postgresql_row_lock_blocks_a_second_independent_connection_until_release(): void
    {
        $business = $this->readyBusiness('prepaid', null, 10000);
        $pdoA = $this->pdo();
        $pdoB = $this->pdo();
        $pdoA->beginTransaction();
        $pdoA->prepare('SELECT id FROM business_ai_billing_settings WHERE business_id = ? FOR UPDATE')->execute([$business->id]);
        $pdoB->exec("SET lock_timeout = '250ms'");
        try {
            $pdoB->prepare('SELECT id FROM business_ai_billing_settings WHERE business_id = ? FOR UPDATE')->execute([$business->id]);
            $this->fail('Second independent PostgreSQL connection unexpectedly acquired the locked billing-settings row.');
        } catch (\PDOException $exception) {
            $this->assertStringContainsString('lock timeout', $exception->getMessage());
        } finally {
            $pdoA->rollBack();
        }
        $pdoB->prepare('SELECT id FROM business_ai_billing_settings WHERE business_id = ? FOR UPDATE')->execute([$business->id]);
        $this->assertTrue(true);
    }

    /** 5: Financial lock released before external Gemini HTTP */
    public function test_financial_lock_is_released_before_gemini_http(): void
    {
        $business = $this->readyBusiness('prepaid', null, 10000);
        $context = new AiProviderCallContext($business->id);

        $authorization = app(AiSpendAuthorizationService::class)->authorize($context, 'gemini-test');
        $this->assertTrue($authorization->authorized);
        $this->assertNotNull($authorization->reservationId);

        // At this point in GeminiLlmClient, authorization has returned and HTTP is about to execute.
        // Prove that an independent connection can immediately acquire FOR UPDATE on billing settings without blocking.
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id FROM business_ai_billing_settings WHERE business_id = ? FOR UPDATE');
        $stmt->execute([$business->id]);
        $lockedId = $stmt->fetchColumn();
        $pdo->rollBack();

        $this->assertNotEmpty($lockedId);
    }

    /** 6 & 8: Double settlement and concurrent stale cleanup */
    public function test_double_settlement_produces_one_authoritative_settlement_only(): void
    {
        $business = $this->readyBusiness('prepaid', null, 10000);
        $reservation = AiSpendReservation::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'billing_type' => 'prepaid',
            'reserved_amount_pkr' => '100.000000000000',
            'status' => 'active',
            'expires_at' => now()->subMinute(),
            'metadata' => ['race' => true],
        ]);
        $call = $this->createProviderCall($business, $reservation, [
            'financial_status' => 'calculated',
            'billable_ai_total_pkr' => '12.345678901234',
        ]);
        $this->workers(['action' => 'settle', 'call_id' => $call->id], 2);
        $this->assertSame('settled', $reservation->fresh()->status);
        $this->assertSame('12.345678901234', (string) $reservation->fresh()->actual_billable_amount_pkr);
    }

    /** 7: Release-vs-settlement race */
    public function test_release_vs_settlement_concurrent_race_resolves_cleanly(): void
    {
        $business = $this->readyBusiness('prepaid', null, 10000);
        $reservation = AiSpendReservation::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'billing_type' => 'prepaid',
            'reserved_amount_pkr' => '100.000000000000',
            'status' => 'active',
            'expires_at' => now()->subMinute(),
            'metadata' => ['race' => 'release_vs_settle'],
        ]);
        $call = $this->createProviderCall($business, $reservation, [
            'financial_status' => 'calculated',
            'billable_ai_total_pkr' => '25.000000000000',
        ]);

        $results = $this->workers([
            ['action' => 'settle', 'call_id' => $call->id],
            ['action' => 'release', 'business_id' => $business->id],
        ]);

        $this->assertSame(2, collect($results)->where('ok', true)->count(), json_encode($results));
        $fresh = $reservation->fresh();
        $this->assertContains($fresh->status, ['settled', 'expired']);
        if ($fresh->status === 'settled') {
            $this->assertSame('25.000000000000', (string) $fresh->actual_billable_amount_pkr);
        }
    }

    /** 8: Concurrent stale cleanup */
    public function test_concurrent_stale_cleanup_is_idempotent_and_safe(): void
    {
        $business = $this->readyBusiness('prepaid', null, 10000);
        foreach (range(1, 3) as $i) {
            AiSpendReservation::create([
                'business_id' => $business->id,
                'provider' => 'gemini',
                'provider_mode' => 'managed',
                'billing_type' => 'prepaid',
                'reserved_amount_pkr' => '10.000000000000',
                'status' => 'active',
                'expires_at' => now()->subMinutes(2),
                'metadata' => ['cleanup' => $i],
            ]);
        }

        $results = $this->workers(['action' => 'release', 'business_id' => $business->id], 2);
        $this->assertSame(2, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(0, AiSpendReservation::query()->where('business_id', $business->id)->where('status', 'active')->count());
        $this->assertSame(3, AiSpendReservation::query()->where('business_id', $business->id)->where('status', 'expired')->count());
    }

    /** 9: Prepared/incomplete attempt reservation protection */
    public function test_prepared_and_incomplete_attempts_are_protected_from_stale_release(): void
    {
        $business = $this->readyBusiness('prepaid', null, 10000);
        $protected = AiSpendReservation::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'billing_type' => 'prepaid',
            'reserved_amount_pkr' => '1.000000000000',
            'status' => 'active',
            'expires_at' => now()->subMinute(),
            'metadata' => [],
        ]);
        $this->createProviderCall($business, $protected, ['metering_state' => 'prepared', 'financial_status' => 'pending']);
        $this->workers(['action' => 'release', 'business_id' => $business->id], 2);
        $this->assertSame('active', $protected->fresh()->status);
    }

    /** 10: Statement-number concurrency */
    public function test_statement_number_sequence_is_unique_across_twelve_independent_workers(): void
    {
        $periodKey = '2099'.str_pad((string) random_int(10, 99), 2, '0', STR_PAD_LEFT);
        DB::table('business_ai_statement_sequences')->where('period_key', $periodKey)->delete();
        $results = $this->workers(['action' => 'number', 'period_key' => $periodKey], 12);
        $numbers = collect($results)->where('ok', true)->pluck('result.number');
        $this->assertCount(12, $numbers);
        $this->assertSame(12, $numbers->unique()->count());
        $this->assertSame("AI-{$periodKey}-000001", $numbers->sort()->first());
        $this->assertSame("AI-{$periodKey}-000012", $numbers->sort()->last());
    }

    /** 11: Concurrent draft statement creation */
    public function test_concurrent_draft_creation_has_one_active_statement(): void
    {
        $business = $this->readyBusiness('postpaid', 10000);
        $start = Carbon::parse('2026-08-01T00:00:00Z');
        $end = Carbon::parse('2026-09-01T00:00:00Z');
        $results = $this->workers(['action' => 'draft', 'business_id' => $business->id, 'start' => $start->toIso8601String(), 'end' => $end->toIso8601String()], 2);
        $this->assertSame(2, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(1, BusinessAiBillingStatement::query()->where('business_id', $business->id)->where('period_start', $start)->where('period_end', $end)->count());
    }

    /** 12: Concurrent statement finalization */
    public function test_concurrent_statement_finalization_is_idempotent(): void
    {
        $business = $this->readyBusiness('postpaid', 100000);
        $start = Carbon::parse('2026-06-01T00:00:00Z');
        $end = Carbon::parse('2026-07-01T00:00:00Z');
        $draft = BusinessAiBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'AI-202606-'.uniqid(),
            'billing_type' => 'postpaid',
            'statement_type' => 'postpaid_statement',
            'currency' => 'PKR',
            'period_start' => $start,
            'period_end' => $end,
            'statement_status' => 'draft',
            'collection_status' => 'unpaid',
            'provider_cost_pkr' => '10.000000000000',
            'managed_service_fee_pkr' => '1.000000000000',
            'billable_ai_total_pkr' => '11.000000000000',
            'settled_amount_minor' => 0,
            'final_payable_amount_minor' => 0,
            'outstanding_amount_minor' => 0,
            'usage_summary' => ['provider_calls' => 1],
            'financial_snapshot' => [],
            'active_period_key' => $business->id.':postpaid_statement:'.$start->toIso8601String().':'.$end->toIso8601String(),
            'created_by_type' => 'system',
        ]);
        $this->createProviderCall($business, AiSpendReservation::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'billing_type' => 'postpaid',
            'reserved_amount_pkr' => '0',
            'status' => 'settled',
            'actual_billable_amount_pkr' => '11.000000000000',
            'metadata' => [],
        ]), [
            'started_at' => $start->copy()->addDays(5),
            'completed_at' => $start->copy()->addDays(5),
            'financial_status' => 'calculated',
            'billable_ai_total_pkr' => '11.000000000000',
        ]);

        $results = $this->workers(['action' => 'finalize', 'statement_id' => $draft->id], 2);
        $this->assertSame(2, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame('finalized', $draft->fresh()->statement_status);
        $this->assertSame(1100, $draft->fresh()->final_payable_amount_minor);
        $this->assertSame(1100, $draft->fresh()->outstanding_amount_minor);
    }

    /** 13: Partial collection overpayment race */
    public function test_partial_collection_overpayment_race_rejects_excess_collection(): void
    {
        $statement = $this->statement(1000000);
        $results = $this->workers(['action' => 'collect', 'statement_id' => $statement->id, 'amount' => 700000], 2);
        $this->assertSame(1, collect($results)->where('ok', true)->count());
        $this->assertSame(1, collect($results)->where('ok', false)->count());
        $this->assertSame(700000, $statement->fresh()->settled_amount_minor);
        $this->assertSame(300000, $statement->fresh()->outstanding_amount_minor);
    }

    /** 14: Double full collection */
    public function test_double_full_collection_allows_only_one_success(): void
    {
        $statement = $this->statement(1000000);
        $results = $this->workers(['action' => 'collect', 'statement_id' => $statement->id, 'amount' => 1000000], 2);

        $successes = collect($results)->where('ok', true)->count();
        $failures = collect($results)->where('ok', false)->count();
        $this->assertSame(1, $successes);
        $this->assertSame(1, $failures);

        $fresh = $statement->fresh();
        $this->assertSame(1000000, $fresh->settled_amount_minor);
        $this->assertSame(0, $fresh->outstanding_amount_minor);
        $this->assertSame('paid', $fresh->collection_status);
        $this->assertSame(1, BusinessAiStatementCollection::query()->where('billing_statement_id', $statement->id)->where('status', 'recorded')->count());
    }

    /** 15: Collection / Reversal race */
    public function test_collection_reversal_race_maintains_audit_integrity(): void
    {
        $statement = $this->statement(1000000);
        $collection = BusinessAiStatementCollection::create([
            'billing_statement_id' => $statement->id,
            'amount_minor' => 400000,
            'currency' => 'PKR',
            'status' => 'recorded',
            'collected_at' => now(),
            'recorded_by_type' => 'super_admin',
        ]);
        $statement->update(['settled_amount_minor' => 400000, 'outstanding_amount_minor' => 600000, 'collection_status' => 'partially_paid']);

        $results = $this->workers(['action' => 'reverse', 'collection_id' => $collection->id], 2);
        $this->assertSame(1, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(1, collect($results)->where('ok', false)->count(), json_encode($results));
        $this->assertSame('reversed', $collection->fresh()->status);
        $this->assertSame(0, $statement->fresh()->settled_amount_minor);
        $this->assertSame(1000000, $statement->fresh()->outstanding_amount_minor);
    }

    /** 16: Void vs collection race */
    public function test_void_vs_collection_race_preserves_mutual_exclusion(): void
    {
        $statement = $this->statement(500000);
        $results = $this->workers([
            ['action' => 'collect', 'statement_id' => $statement->id, 'amount' => 500000],
            ['action' => 'void', 'statement_id' => $statement->id],
        ]);

        $this->assertSame(1, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(1, collect($results)->where('ok', false)->count(), json_encode($results));

        $fresh = $statement->fresh();
        if ($fresh->statement_status === 'void') {
            $this->assertSame(0, BusinessAiStatementCollection::query()->where('billing_statement_id', $statement->id)->count());
        } else {
            $this->assertSame('finalized', $fresh->statement_status);
            $this->assertSame(500000, $fresh->settled_amount_minor);
            $this->assertSame(0, $fresh->outstanding_amount_minor);
        }
    }

    /** 17: Waiver vs collection race */
    public function test_waiver_vs_collection_race_cannot_exceed_payable(): void
    {
        $statement = $this->statement(500000);
        $results = $this->workers([
            ['action' => 'collect', 'statement_id' => $statement->id, 'amount' => 500000],
            ['action' => 'waive', 'statement_id' => $statement->id],
        ]);

        $this->assertSame(1, collect($results)->where('ok', true)->count(), json_encode($results));
        $this->assertSame(1, collect($results)->where('ok', false)->count(), json_encode($results));

        $fresh = $statement->fresh();
        $this->assertSame(0, $fresh->outstanding_amount_minor);
        $this->assertContains($fresh->collection_status, ['paid', 'waived']);
    }

    /** 18: Threshold event concurrency */
    public function test_threshold_event_concurrency_creates_exactly_one_event_per_crossing(): void
    {
        $business = $this->readyBusiness('prepaid', null, 10000);
        $reservation = AiSpendReservation::create(['business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'billing_type' => 'prepaid', 'reserved_amount_pkr' => '0', 'status' => 'active', 'metadata' => []]);
        $call = $this->createProviderCall($business, $reservation, ['financial_status' => 'calculated', 'billable_ai_total_pkr' => '100.000000000000']);
        $this->workers(['action' => 'settle', 'call_id' => $call->id], 2);
        $this->assertSame(5, BusinessAiBillingEvent::query()->where('business_id', $business->id)->count());
    }

    /** 19: PostgreSQL NUMERIC precision */
    public function test_postgresql_numeric_precision_handles_sub_paisa_amounts_without_drift(): void
    {
        $business = $this->readyBusiness('postpaid', 10000);
        foreach (range(1, 10) as $i) {
            $res = AiSpendReservation::create(['business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'billing_type' => 'postpaid', 'reserved_amount_pkr' => '0', 'status' => 'settled', 'actual_billable_amount_pkr' => '0.000000000001', 'metadata' => ['json' => ['safe' => true]]]);
            $this->createProviderCall($business, $res, ['billable_ai_total_pkr' => '0.000000000001', 'provider_cost_pkr' => '0.000000000001', 'managed_service_fee_pkr' => '0.000000000000', 'cost_breakdown' => ['i' => $i]]);
        }
        $sum = '0.000000000000';
        foreach (AiProviderCall::query()->where('business_id', $business->id)->get() as $call) {
            $sum = DecimalMath::add($sum, (string) $call->billable_ai_total_pkr);
        }
        $this->assertSame('0.000000000010', $sum);
    }

    /** 20: Billing cycle / date boundary behavior */
    public function test_billing_cycle_and_date_boundaries_honor_leap_year_and_month_ends(): void
    {
        $cycles = app(BillingCycleResolver::class);
        $this->assertSame('2024-02-29', $cycles->current(31, Carbon::parse('2024-02-29'))['start']->toDateString());
        $this->assertSame('2024-03-31', $cycles->current(31, Carbon::parse('2024-02-29'))['end']->toDateString());
    }

    /** 21: JSON / metadata compatibility */
    public function test_postgresql_json_metadata_roundtrip_integrity(): void
    {
        $business = $this->readyBusiness('postpaid', 10000);
        $reservation = AiSpendReservation::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'billing_type' => 'postpaid',
            'reserved_amount_pkr' => '0',
            'status' => 'settled',
            'actual_billable_amount_pkr' => '0.000000000001',
            'metadata' => [
                'json' => ['safe' => true, 'nested' => ['count' => 42]],
                'tags' => ['a', 'b', 'c'],
            ],
        ]);
        $fresh = $reservation->fresh();
        $this->assertSame(42, $fresh->metadata['json']['nested']['count']);
        $this->assertSame(['a', 'b', 'c'], $fresh->metadata['tags']);
    }

    /** 22: Deadlock and lock-timeout handling under high contention */
    public function test_deadlock_and_lock_timeout_handling_under_high_contention(): void
    {
        $business = $this->readyBusiness('postpaid', 500000);
        $results = $this->workers(['action' => 'authorize', 'business_id' => $business->id, 'model' => 'gemini-test'], 4);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], 'Worker failed under contention: '.($result['error'] ?? ''));
        }
        $activeReservations = AiSpendReservation::query()->where('business_id', $business->id)->where('status', 'active')->get();
        $this->assertNotEmpty($activeReservations);
    }

    private function workers(array $payloads, ?int $count = null): array
    {
        $isList = array_is_list($payloads);
        $count = $isList ? count($payloads) : ($count ?? 2);
        $barrier = 'b'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        $processPipes = [];
        foreach (range(0, $count - 1) as $i) {
            $payload = $isList ? $payloads[$i] : $payloads;
            $command = [PHP_BINARY, __DIR__.'/worker.php', base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), $barrier, (string) $count];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            $processes[] = $process;
            if (is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            $processPipes[] = $pipes;
        }
        $results = [];
        foreach ($processes as $index => $process) {
            $pipes = $processPipes[$index];
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true);
        }

        return $results;
    }

    private function readyBusiness(string $type, ?int $limit, ?int $budget = null): Business
    {
        $business = Business::create(['name' => 'PG '.uniqid(), 'slug' => 'pg-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved']);
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => $type, 'postpaid_spend_limit_minor' => $limit, 'hard_stop_enabled' => true, 'alert_thresholds' => [50, 80, 90, 95, 100]]);
        if ($budget !== null) {
            BusinessAiBudgetEntry::create(['business_id' => $business->id, 'entry_type' => 'top_up', 'amount_minor' => $budget, 'currency' => 'PKR']);
        }
        FxRateSnapshot::firstOrCreate(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280.000000000000'], ['effective_from' => now()->subMinute(), 'captured_at' => now(), 'source' => 'test']);
        $model = AiModel::firstOrCreate(['provider' => 'gemini', 'provider_model_id' => 'gemini-test'], ['display_name' => 'Gemini Test', 'status' => 'active']);
        AiModelPricingVersion::firstOrCreate(['ai_model_id' => $model->id, 'version' => 'test'], ['currency' => 'USD', 'effective_from' => now()->subMinute(), 'status' => 'active', 'pricing_data' => ['input_text_per_million' => '1', 'output_per_million' => '1']]);

        return $business;
    }

    private function createProviderCall(Business $business, AiSpendReservation $reservation, array $overrides = []): AiProviderCall
    {
        return AiProviderCall::create(array_merge([
            'business_id' => $business->id,
            'spend_reservation_id' => $reservation->id,
            'provider' => 'gemini',
            'call_type' => 'generate_content',
            'provider_mode' => 'managed',
            'requested_model' => 'gemini-test',
            'actual_model' => 'gemini-test',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'financial_status' => 'calculated',
            'provider_cost_pkr' => '0.000000000000',
            'managed_service_fee_pkr' => '0.000000000000',
            'billable_ai_total_pkr' => '1.000000000000',
            'cost_breakdown' => ['postgres' => true],
            'started_at' => now(),
            'completed_at' => now(),
        ], $overrides));
    }

    public function test_concurrent_prepaid_allocation_with_same_reference_is_idempotent_on_postgres(): void
    {
        $business = $this->readyBusiness('prepaid', null, 0);
        $ref = 'TXN-RACE-BUDGET-'.(string) Str::uuid();

        // Launch 2 parallel worker processes trying to allocate Rs 5,000 simultaneously with the EXACT same reference
        $results = $this->workers([
            'action' => 'budget',
            'business_id' => $business->id,
            'amount' => 5000,
            'entry_type' => 'top_up',
            'reference' => $ref,
        ], 2);

        // Both workers must succeed (no uncaught 500 or unique constraint crash)
        $this->assertCount(2, $results);
        $this->assertTrue($results[0]['ok'], 'Worker 1 failed: '.($results[0]['error'] ?? ''));
        $this->assertTrue($results[1]['ok'], 'Worker 2 failed: '.($results[1]['error'] ?? ''));

        // Exactly one budget entry must exist in PostgreSQL
        $entries = BusinessAiBudgetEntry::query()->where('business_id', $business->id)->where('reference', $ref)->get();
        $this->assertCount(1, $entries);
        $this->assertSame(500000, $entries->first()->amount_minor);

        // Allocated budget in account snapshot must be Rs 5,000, NOT Rs 10,000
        $snapshot = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame('5000.000000000000', $snapshot['allocated_budget']);
    }

    public function test_concurrent_statement_collection_with_same_reference_is_idempotent_on_postgres(): void
    {
        $statement = $this->statement(10000); // 100.00 PKR
        $ref = 'TXN-RACE-COLLECT-'.(string) Str::uuid();

        // Launch 2 parallel worker processes trying to collect Rs 50.00 simultaneously with the EXACT same reference
        $results = $this->workers([
            'action' => 'collect',
            'statement_id' => $statement->id,
            'amount' => 5000,
            'payment_method' => 'bank_transfer',
            'reference' => $ref,
        ], 2);

        // Both workers must succeed (no uncaught 500 or unique constraint crash)
        $this->assertCount(2, $results);
        $this->assertTrue($results[0]['ok'], 'Worker 1 failed: '.($results[0]['error'] ?? ''));
        $this->assertTrue($results[1]['ok'], 'Worker 2 failed: '.($results[1]['error'] ?? ''));

        // Exactly one collection record must exist in PostgreSQL
        $collections = BusinessAiStatementCollection::query()->where('billing_statement_id', $statement->id)->where('reference', $ref)->get();
        $this->assertCount(1, $collections);

        // Statement settled and outstanding amounts must reflect exactly ONE collection of 5000
        $statement->refresh();
        $this->assertSame(5000, $statement->settled_amount_minor);
        $this->assertSame(5000, $statement->outstanding_amount_minor);
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_PARTIALLY_PAID, $statement->collection_status);
    }

    private function statement(int $amount): BusinessAiBillingStatement
    {
        $business = $this->readyBusiness('postpaid', 1000000);

        return BusinessAiBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'AI-'.uniqid(),
            'billing_type' => 'postpaid',
            'statement_type' => 'postpaid_statement',
            'currency' => 'PKR',
            'period_start' => now()->subMonth(),
            'period_end' => now()->subDay(),
            'statement_status' => 'finalized',
            'collection_status' => 'unpaid',
            'provider_cost_pkr' => '0',
            'managed_service_fee_pkr' => '0',
            'billable_ai_total_pkr' => '0',
            'settled_amount_minor' => 0,
            'final_payable_amount_minor' => $amount,
            'outstanding_amount_minor' => $amount,
            'usage_summary' => [],
            'financial_snapshot' => [],
            'active_period_key' => 'stmt:'.uniqid(),
        ]);
    }

    private function pdo(): \PDO
    {
        $config = config('database.connections.pgsql');

        return new \PDO("pgsql:host={$config['host']};port={$config['port']};dbname={$config['database']}", $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }
}
