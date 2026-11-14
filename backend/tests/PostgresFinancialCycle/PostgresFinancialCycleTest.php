<?php

namespace Tests\PostgresFinancialCycle;

use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\GeminiProviderCallRecorder;
use App\Domain\AI\Pricing\OfficialGeminiPricingCatalog;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Domain\AI\Statements\BusinessAiStatementCollectionService;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessAiSetting;
use App\Models\BusinessAiStatementCollection;
use App\Models\BusinessMember;
use App\Models\FxRateSnapshot;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PostgresFinancialCycleTest extends TestCase
{
    private const MODEL_ID = 'gemini-3.1-flash-lite';

    private const FX_RATE = '280.000000000000';

    private const MANAGED_FEE_PERCENT = '15.000';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');

        if (! Schema::hasTable('system_settings')) {
            Schema::create('system_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique();
                $table->text('value')->nullable();
                $table->string('type')->default('string');
                $table->timestamps();
            });
        }

        $this->seedOfficialPricingCatalog();
        $this->seedFxRateSnapshot();
        $this->configureGlobalManagedFee(self::MANAGED_FEE_PERCENT);
    }

    /**
     * Parts A–J, O: Prepaid Full Financial Lifecycle + Exact Token Costing + FX + Managed Fee + Usage Summary
     */
    public function test_prepaid_full_cycle_end_to_end_with_exact_accounting_and_usage_summary(): void
    {
        // 1. Create managed prepaid business with Rs 100.00 budget (10,000 minor units)
        $business = $this->createManagedBusiness('prepaid', null, 10000);
        $accountService = app(BusinessAiBillingAccountService::class);

        $beforeSnapshot = $accountService->snapshot($business->id);
        $this->assertSame('100.000000000000', $beforeSnapshot['allocated_budget']);
        $this->assertSame('0.000000000000', $beforeSnapshot['consumed']);
        $this->assertSame('100.000000000000', $beforeSnapshot['remaining_balance']);
        $this->assertSame('100.000000000000', $beforeSnapshot['available_to_authorize']);

        // 2. Setup mock Gemini HTTP response: 10,000 prompt tokens, 2,000 candidate tokens
        $responseId = 'resp-prepaid-'.uniqid();
        $mockPayload = $this->makeGeminiSuccessPayload(10000, 2000, $responseId);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($mockPayload, 200),
        ]);

        // 3. Execute real Gemini runtime client
        // The statement below covers 2026-09-01..2026-10-01, so the call must happen inside that period: pin the clock to it
        // (the test previously used the real clock and silently stopped matching once that period was in the past).
        Carbon::setTestNow(Carbon::parse('2026-09-24T12:00:00Z'));
        $client = app(GeminiLlmClient::class);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID);
        $result = $client->generateContent([], [], null, $context);
        Carbon::setTestNow();

        $this->assertNotNull($result);
        Http::assertSentCount(1);

        // 4. Verify durable provider call persisted values
        $call = AiProviderCall::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame(AiProviderCall::STATUS_SUCCESS, $call->status);
        $this->assertSame(AiProviderCall::METERING_STATE_FINALIZED, $call->metering_state);
        $this->assertSame('managed', $call->provider_mode);
        $this->assertSame(self::MODEL_ID, $call->requested_model);
        $this->assertSame(self::MODEL_ID, $call->actual_model);
        $this->assertSame($responseId, $call->response_id);

        // 5. Verify token metering
        $this->assertSame(10000, $call->input_tokens);
        $this->assertSame(2000, $call->output_tokens);
        $this->assertSame(12000, $call->total_tokens);

        // 6. Verify Pricing (10,000 * 0.25 / 1M = 0.0025; 2,000 * 1.50 / 1M = 0.0030 => 0.0055 USD)
        $this->assertSame('calculated', $call->cost_status);
        $this->assertSame('0.005500000000', (string) $call->provider_cost_usd);

        // 7. Verify FX (0.0055 * 280 = 1.540000000000 PKR)
        $this->assertSame('calculated', $call->financial_status);
        $this->assertSame('1.540000000000', (string) $call->provider_cost_pkr);

        // 8. Verify Managed Fee (15% of 1.54 = 0.231000000000 PKR) & Billable Total (1.771000000000 PKR)
        $this->assertSame('15.000', (string) $call->managed_fee_percent_snapshot);
        $this->assertSame('0.231000000000', (string) $call->managed_service_fee_pkr);
        $this->assertSame('1.771000000000', (string) $call->billable_ai_total_pkr);

        // 9. The managed runtime is decoupled from the legacy spend-reservation gate (commit 26d9a7a, AiSpendAuthorizationService::
        //    authorizeManagedRuntime): no reservation is created or settled; the accounting is the financialized provider call itself.
        $this->assertNull($call->spend_reservation_id);
        $this->assertSame(0, AiSpendReservation::query()->where('business_id', $business->id)->count());

        $afterSnapshot = $accountService->snapshot($business->id);
        $this->assertSame('100.000000000000', $afterSnapshot['allocated_budget']);
        $this->assertSame('1.771000000000', $afterSnapshot['consumed']);
        $this->assertSame('98.229000000000', $afterSnapshot['remaining_balance']);
        $this->assertSame('98.229000000000', $afterSnapshot['available_to_authorize']);

        // 10. Generate Prepaid Statement / Usage Summary
        $statementService = app(BusinessAiBillingStatementService::class);
        $start = Carbon::parse('2026-09-01T00:00:00Z');
        $end = Carbon::parse('2026-10-01T00:00:00Z');
        $draft = $statementService->generateDraft($business->id, $start, $end);

        $this->assertSame(BusinessAiBillingStatement::TYPE_PREPAID_SUMMARY, $draft->statement_type);
        $this->assertSame('1.540000000000', (string) $draft->provider_cost_pkr);
        $this->assertSame('0.231000000000', (string) $draft->managed_service_fee_pkr);
        $this->assertSame('1.771000000000', (string) $draft->billable_ai_total_pkr);
        $this->assertSame(0, $draft->final_payable_amount_minor);
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_NOT_APPLICABLE, $draft->collection_status);
    }

    /**
     * Parts K–N, O: Postpaid Full Lifecycle + Finalization + Partial/Final Collections + Single Half-Up Rounding
     */
    public function test_postpaid_full_cycle_statement_finalization_and_collections(): void
    {
        // 1. Create managed postpaid business with Rs 500.00 limit (50,000 minor units), anchor day 1
        $business = $this->createManagedBusiness('postpaid', 50000);
        $accountService = app(BusinessAiBillingAccountService::class);

        // 2. Setup closed historical billing period: 2026-09-01 to 2026-10-01 (postpaid anchor 1 matches full calendar month)
        $start = Carbon::parse('2026-09-01T00:00:00Z');
        $end = Carbon::parse('2026-10-01T00:00:00Z');
        $callTime = Carbon::parse('2026-09-24T12:00:00Z');

        // 3. Run mock provider call timestamped inside closed period
        $responseId = 'resp-postpaid-'.uniqid();
        $mockPayload = $this->makeGeminiSuccessPayload(10000, 2000, $responseId);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($mockPayload, 200),
        ]);

        Carbon::setTestNow($callTime);
        $client = app(GeminiLlmClient::class);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID);
        $client->generateContent([], [], null, $context);
        Carbon::setTestNow(); // reset

        $call = AiProviderCall::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('1.771000000000', (string) $call->billable_ai_total_pkr);

        // 4. Verify Postpaid Accrued Charges in Account Snapshot
        $snapshot = $accountService->snapshot($business->id, $callTime);
        $this->assertSame('1.771000000000', $snapshot['current_accrued_charges']);
        $this->assertSame('500.000000000000', $snapshot['spend_limit']);
        $this->assertSame('498.229000000000', $snapshot['remaining_spend_limit']);

        // 5. Generate Draft Statement for closed period
        $statementService = app(BusinessAiBillingStatementService::class);
        $draft = $statementService->generateDraft($business->id, $start, $end);

        $this->assertSame(BusinessAiBillingStatement::STATUS_DRAFT, $draft->statement_status);
        $this->assertSame(BusinessAiBillingStatement::TYPE_POSTPAID_STATEMENT, $draft->statement_type);
        $this->assertSame('1.771000000000', (string) $draft->billable_ai_total_pkr);
        $this->assertSame(0, $draft->final_payable_amount_minor);

        // 6. Finalize Statement at 2026-10-02 (after period_end 2026-10-01)
        Carbon::setTestNow(Carbon::parse('2026-10-02T12:00:00Z'));
        $finalized = $statementService->finalize($draft);
        Carbon::setTestNow(); // reset
        $this->assertSame(BusinessAiBillingStatement::STATUS_FINALIZED, $finalized->statement_status);
        $this->assertSame(177, $finalized->final_payable_amount_minor);
        $this->assertSame(0, $finalized->settled_amount_minor);
        $this->assertSame(177, $finalized->outstanding_amount_minor);
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_UNPAID, $finalized->collection_status);

        // 7. Partial Collection: Collect 100 minor units (Rs 1.00)
        $collectionService = app(BusinessAiStatementCollectionService::class);
        $afterPartial = $collectionService->recordCollection($finalized->id, 100, 'bank_transfer', 'TX-PARTIAL-1');

        $this->assertSame(100, $afterPartial->settled_amount_minor);
        $this->assertSame(77, $afterPartial->outstanding_amount_minor);
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_PARTIALLY_PAID, $afterPartial->collection_status);
        $this->assertSame(1, $afterPartial->collections()->where('status', BusinessAiStatementCollection::STATUS_RECORDED)->count());

        // 8. Final Collection: Collect remaining 77 minor units (Rs 0.77)
        $afterFinal = $collectionService->recordCollection($finalized->id, 77, 'cash', 'TX-FINAL-2');

        $this->assertSame(177, $afterFinal->settled_amount_minor);
        $this->assertSame(0, $afterFinal->outstanding_amount_minor);
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_PAID, $afterFinal->collection_status);
        $this->assertSame(2, $afterFinal->collections()->where('status', BusinessAiStatementCollection::STATUS_RECORDED)->count());

        // 9. Verify provider call remains untouched by statement/collection operations
        $callFresh = $call->fresh();
        $this->assertSame('1.771000000000', (string) $callFresh->billable_ai_total_pkr);
        $this->assertSame('calculated', $callFresh->financial_status);
    }

    /**
     * Part O: Rounding Proof — Sub-Paisa Accumulation Sums Exact Values First Before Statement Rounding
     */
    public function test_sub_paisa_accumulation_sums_exact_values_first_before_statement_rounding(): void
    {
        $business = $this->createManagedBusiness('postpaid', 50000);
        $start = Carbon::parse('2026-05-01T00:00:00Z');
        $end = Carbon::parse('2026-06-01T00:00:00Z');

        // Create 2 calls with 1.775000000000 PKR each
        // If rounded prematurely: 1.775 => 178 + 178 = 356 minor units
        // If summed exact first: 1.775 + 1.775 = 3.550 => 355 minor units
        foreach (range(1, 2) as $i) {
            $reservation = AiSpendReservation::create([
                'business_id' => $business->id,
                'provider' => 'gemini',
                'provider_mode' => 'managed',
                'billing_type' => 'postpaid',
                'reserved_amount_pkr' => '0',
                'status' => 'settled',
                'actual_billable_amount_pkr' => '1.775000000000',
                'metadata' => [],
            ]);
            AiProviderCall::create([
                'business_id' => $business->id,
                'spend_reservation_id' => $reservation->id,
                'provider' => 'gemini',
                'call_type' => 'generate_content',
                'provider_mode' => 'managed',
                'requested_model' => self::MODEL_ID,
                'actual_model' => self::MODEL_ID,
                'status' => 'success',
                'metering_state' => 'finalized',
                'cost_status' => 'calculated',
                'financial_status' => 'calculated',
                'provider_cost_usd' => '0.005500000000',
                'provider_cost_pkr' => '1.540000000000',
                'managed_service_fee_pkr' => '0.235000000000',
                'billable_ai_total_pkr' => '1.775000000000',
                'started_at' => $start->copy()->addDays(2 * $i),
                'completed_at' => $start->copy()->addDays(2 * $i),
            ]);
        }

        $statementService = app(BusinessAiBillingStatementService::class);
        $draft = $statementService->generateDraft($business->id, $start, $end);
        $this->assertSame('3.550000000000', (string) $draft->billable_ai_total_pkr);

        $finalized = $statementService->finalize($draft);
        // 3.550000000000 * 100 = 355 minor units exactly! (Premature rounding would have produced 356)
        $this->assertSame(355, $finalized->final_payable_amount_minor);
    }

    /**
     * Part P: Historical Immutability — Later FX or Fee Changes Do Not Alter Historical Calls
     */
    public function test_historical_immutability_preserves_past_financialized_calls(): void
    {
        $business = $this->createManagedBusiness('prepaid', null, 10000);
        $responseId = 'resp-immut-'.uniqid();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->makeGeminiSuccessPayload(10000, 2000, $responseId), 200),
        ]);

        $client = app(GeminiLlmClient::class);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        $call = AiProviderCall::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('15.000', (string) $call->managed_fee_percent_snapshot);
        $this->assertSame('1.540000000000', (string) $call->provider_cost_pkr);
        $this->assertSame('1.771000000000', (string) $call->billable_ai_total_pkr);

        // Now mutate global fee and add a new FX rate
        $this->configureGlobalManagedFee('30.000');
        FxRateSnapshot::create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => '320.000000000000',
            'effective_from' => now()->subSecond(),
            'captured_at' => now(),
            'source' => 'test-mutated',
        ]);

        // Historical call remains 100% immutable
        $callFresh = $call->fresh();
        $this->assertSame('15.000', (string) $callFresh->managed_fee_percent_snapshot);
        $this->assertSame('1.540000000000', (string) $callFresh->provider_cost_pkr);
        $this->assertSame('1.771000000000', (string) $callFresh->billable_ai_total_pkr);
    }

    /**
     * Part Q: Business API Negative Control — Fails Closed Before Gemini HTTP
     */
    public function test_business_api_runtime_fails_closed_without_external_http_or_spend(): void
    {
        $business = Business::create([
            'name' => 'BYOK Test '.uniqid(),
            'slug' => 'byok-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001112233',
            'plan' => 'Business',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
        ]);
        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'prepaid',
        ]);

        Http::fake();

        $client = app(GeminiLlmClient::class);
        $this->expectException(BusinessApiCredentialRequiredException::class);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
        } finally {
            Http::assertNothingSent();
            $this->assertSame(0, AiProviderCall::query()->where('business_id', $business->id)->count());
            $this->assertSame(0, AiSpendReservation::query()->where('business_id', $business->id)->count());
        }
    }

    /**
     * Part R: Missing Billing Config — the legacy authorization still fails closed; the managed RUNTIME is decoupled from it.
     * (Until 26d9a7a the runtime refused to call Gemini without billing configuration. It is now a documented product decision that
     * the runtime is not gated by the legacy AI budget; whether it needs a replacement budget is a release blocker recorded in
     * docs/billing/PHASE_10_REPORT.md. This test keeps the legacy accounting contract and pins the current runtime contract.)
     */
    public function test_missing_billing_configuration_fails_closed_in_legacy_authorization_and_is_not_a_runtime_gate(): void
    {
        $business = Business::create([
            'name' => 'No Billing '.uniqid(),
            'slug' => 'no-bill-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001112244',
            'plan' => 'Business',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider_mode' => 'managed',
        ]);
        // Explicitly NO BusinessAiBillingSetting created
        $context = new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID);
        $service = app(AiSpendAuthorizationService::class);

        $legacy = $service->authorize($context, self::MODEL_ID);
        $this->assertFalse($legacy->authorized);
        $this->assertSame('billing_configuration_required', $legacy->reason);
        $this->assertNull($legacy->reservationId);

        $runtime = $service->authorizeManagedRuntime($context, self::MODEL_ID);
        $this->assertTrue($runtime->authorized);
        $this->assertSame('managed_runtime_authorized', $runtime->reason);
        $this->assertSame(0, AiSpendReservation::query()->where('business_id', $business->id)->count(), 'neither path leaves a reservation behind');
    }

    /**
     * Part S: Insufficient Prepaid — the legacy authorization denies; the managed runtime is decoupled (see Part R).
     */
    public function test_insufficient_prepaid_budget_is_denied_by_legacy_authorization_and_not_a_runtime_gate(): void
    {
        $business = $this->createManagedBusiness('prepaid', null, 0); // 0 budget allocated
        $context = new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID);
        $service = app(AiSpendAuthorizationService::class);

        $legacy = $service->authorize($context, self::MODEL_ID);
        $this->assertFalse($legacy->authorized);
        $this->assertNull($legacy->reservationId);
        $this->assertSame(0, AiSpendReservation::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, AiProviderCall::query()->where('business_id', $business->id)->count(), 'a denial records no provider call');

        $this->assertTrue($service->authorizeManagedRuntime($context, self::MODEL_ID)->authorized);
    }

    /**
     * Part T: Incomplete Metering Negative Control — Finalization Failure Retains Incomplete Attempt
     */
    public function test_incomplete_metering_lifecycle_retains_the_attempt_and_prevents_billing(): void
    {
        $business = $this->createManagedBusiness('prepaid', null, 10000);
        $mockPayload = $this->makeGeminiSuccessPayload(10000, 2000, 'resp-fail-'.uniqid());
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($mockPayload, 200),
        ]);

        // Inject fault on persistFinalization
        $failingRecorder = new class extends GeminiProviderCallRecorder
        {
            protected function persistFinalization(AiProviderCall $call, array $values): AiProviderCall
            {
                throw new \RuntimeException('simulated database finalization failure');
            }
        };

        $client = new GeminiLlmClient(
            apiKey: 'fake-key',
            timeout: 30,
            providerCallRecorder: $failingRecorder
        );

        $this->expectException(AiProviderAttemptFinalizationException::class);
        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));
        } finally {
            Http::assertSentCount(1);

            $call = AiProviderCall::query()->where('business_id', $business->id)->firstOrFail();
            $this->assertSame(AiProviderCall::METERING_STATE_INCOMPLETE, $call->metering_state);
            $this->assertSame('finalize_failed', $call->failure_stage);
            $this->assertSame('pending', $call->financial_status);

            // There is no reservation (runtime decoupled); the incomplete attempt itself must survive stale cleanup and bill nothing.
            $this->assertNull($call->spend_reservation_id);
            app(BusinessAiBillingAccountService::class)->releaseExpired($business->id, now()->addHour());
            $this->assertSame(AiProviderCall::METERING_STATE_INCOMPLETE, $call->fresh()->metering_state);
            $this->assertNull($call->fresh()->billable_ai_total_pkr);
        }
    }

    /**
     * Part U: Scheduled Commands Recovery Behavior — Idempotent and Non-Destructive
     */
    public function test_scheduled_commands_are_idempotent_and_safe_against_financialized_state(): void
    {
        $business = $this->createManagedBusiness('prepaid', null, 10000);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->makeGeminiSuccessPayload(10000, 2000, 'resp-rec-'.uniqid()), 200),
        ]);

        $client = app(GeminiLlmClient::class);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        $call = AiProviderCall::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('calculated', $call->financial_status);
        $this->assertSame('1.771000000000', (string) $call->billable_ai_total_pkr);

        // Run financialization reconciliation command — should safely skip already calculated call
        $exitCode = Artisan::call('ai:financialize-provider-calls');
        $this->assertSame(0, $exitCode);
        $this->assertSame('1.771000000000', (string) $call->fresh()->billable_ai_total_pkr);

        // Run stale reservation release command — nothing to release, and it must not touch the financialized call
        $releaseCode = Artisan::call('ai:release-stale-reservations');
        $this->assertSame(0, $releaseCode);
        $this->assertNull($call->spend_reservation_id);
        $this->assertSame('1.771000000000', (string) $call->fresh()->billable_ai_total_pkr);
        $this->assertSame(1, AiProviderCall::query()->where('business_id', $business->id)->count(), 'the commands created no duplicate call');
    }

    /**
     * Part V: Statement Draft Generation Is Idempotent
     */
    public function test_statement_draft_generation_is_idempotent(): void
    {
        $business = $this->createManagedBusiness('postpaid', 50000);
        $start = Carbon::parse('2026-08-01T00:00:00Z');
        $end = Carbon::parse('2026-09-01T00:00:00Z');

        $statementService = app(BusinessAiBillingStatementService::class);
        $draft1 = $statementService->generateDraft($business->id, $start, $end);
        $draft2 = $statementService->generateDraft($business->id, $start, $end);

        $this->assertSame($draft1->id, $draft2->id);
        $this->assertSame(1, BusinessAiBillingStatement::query()->where('business_id', $business->id)->count());
    }

    /**
     * Part W: API Read Verification — Authoritative Financial Data via Task 10A Endpoints
     */
    public function test_api_endpoints_return_authoritative_financial_data_to_owner_and_admin(): void
    {
        $business = $this->createManagedBusiness('prepaid', null, 10000);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->makeGeminiSuccessPayload(10000, 2000, 'resp-api-'.uniqid()), 200),
        ]);

        $client = app(GeminiLlmClient::class);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        // 1. Owner API: /api/v1/ai/usage
        $ownerUsage = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/ai/usage');
        $ownerUsage->assertOk();
        $this->assertSame('prepaid', $ownerUsage->json('data.billing.billing_type'));
        $this->assertSame('1.771000000000', $ownerUsage->json('data.billing.consumed.amount'));

        // 2. Owner API: /api/v1/ai/provider-calls
        $ownerCalls = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/ai/provider-calls');
        $ownerCalls->assertOk();
        $this->assertNotEmpty($ownerCalls->json('data'));
        // The restaurant sees the call and its provider cost, but never the managed service fee or the billable total.
        $this->assertSame('calculated', $ownerCalls->json('data.0.financial_status'));
        $this->assertArrayNotHasKey('billable_ai_total_pkr', $ownerCalls->json('data.0'));
        $this->assertArrayNotHasKey('managed_service_fee_pkr', $ownerCalls->json('data.0'));

        // 3. Super Admin API: /api/v1/superadmin/ai/overview
        $admin = User::factory()->create(['is_superadmin' => true]);
        $adminOverview = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/overview');
        $adminOverview->assertOk();
        // The SuperAdmin overview reports the INTERNAL provider cost (the managed fee/billable total is no longer a customer charge).
        // (The suite's tests share one database without refresh, so totals include the other tests' calls: assert presence, not equality.)
        $this->assertGreaterThanOrEqual(1, $adminOverview->json('data.calls.total'));
        $this->assertNotNull($adminOverview->json('data.provider_costs.managed.pkr'));
        $this->assertGreaterThanOrEqual(1, $adminOverview->json('data.provider_costs.calculated_call_count'));
    }

    private function createManagedBusiness(string $billingType, ?int $limit = null, ?int $budget = null): Business
    {
        $business = Business::create([
            'name' => 'FC Test '.uniqid(),
            'slug' => 'fc-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'plan' => 'Business',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider_mode' => 'managed',
            'selected_model_id' => AiModel::query()->where('provider_model_id', self::MODEL_ID)->firstOrFail()->id,
        ]);
        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => $billingType,
            'postpaid_spend_limit_minor' => $limit,
            'hard_stop_enabled' => true,
            'billing_cycle_anchor' => 1,
            'currency' => 'PKR',
            'alert_thresholds' => [50, 80, 90, 95, 100],
        ]);
        if ($budget !== null) {
            BusinessAiBudgetEntry::create([
                'business_id' => $business->id,
                'entry_type' => 'top_up',
                'amount_minor' => $budget,
                'currency' => 'PKR',
            ]);
        }

        return $business;
    }

    private function seedOfficialPricingCatalog(): void
    {
        $definitions = OfficialGeminiPricingCatalog::definitions();
        foreach ($definitions as $entry) {
            $modelData = $entry['model'];
            $model = AiModel::query()->firstOrCreate(
                ['provider' => 'gemini', 'provider_model_id' => $modelData['provider_model_id']],
                $modelData
            );
            foreach ($entry['pricing_versions'] as $versionData) {
                AiModelPricingVersion::query()->firstOrCreate(
                    ['ai_model_id' => $model->id, 'version' => $versionData['version']],
                    $versionData
                );
            }
        }
    }

    private function seedFxRateSnapshot(): void
    {
        FxRateSnapshot::query()->where('base_currency', 'USD')->where('quote_currency', 'PKR')->delete();
        FxRateSnapshot::query()->create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => self::FX_RATE,
            'effective_from' => '2026-01-01 00:00:00',
            'effective_until' => null,
            'captured_at' => now(),
            'source' => 'test-manual',
        ]);
    }

    private function configureGlobalManagedFee(string $percent): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'ai.managed_service_fee_percent'],
            ['value' => json_encode(['percent' => $percent]), 'updated_at' => now(), 'created_at' => now()]
        );
    }

    /** @return array<string, mixed> */
    private function makeGeminiSuccessPayload(int $promptTokens, int $candidateTokens, string $responseId): array
    {
        return [
            'responseId' => $responseId,
            'modelVersion' => self::MODEL_ID,
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'OrderPilot verified AI answer.'],
                        ],
                        'role' => 'model',
                    ],
                    'finishReason' => 'STOP',
                ],
            ],
            'usageMetadata' => [
                'promptTokenCount' => $promptTokens,
                'candidatesTokenCount' => $candidateTokens,
                'totalTokenCount' => $promptTokens + $candidateTokens,
            ],
        ];
    }
}
