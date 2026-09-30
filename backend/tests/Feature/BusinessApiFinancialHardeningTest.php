<?php

namespace Tests\Feature;

use App\Domain\AI\Accounting\AiSpendAuthorizationDeniedException;
use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Financial\AiProviderCallFinancializer;
use App\Domain\AI\Financial\FxRateResolutionException;
use App\Domain\AI\Financial\FxRateSnapshotResolver;
use App\Domain\AI\Financial\ManagedFeePolicyResolver;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\GeminiProviderCallRecorder;
use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\AI\Pricing\ProviderCallPricingService;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Statements\BillingStatementException;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Domain\AI\Statements\BusinessAiStatementCollectionService;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingEvent;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\Message;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class BusinessApiFinancialHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_KEY = 'platform-managed-gemini-key-12345';
    private const BUSINESS_KEY = 'business-owned-gemini-key-99999';
    private const MODEL_ID = 'gemini-2.5-flash';

    protected function setUp(): void
    {
        parent::setUp();

        $model = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => self::MODEL_ID,
            'display_name' => 'Gemini 2.5 Flash',
            'tier' => 'flash',
            'status' => 'active',
            'enabled_for_businesses' => true,
            'is_default' => true,
        ]);

        AiModelPricingVersion::create([
            'ai_model_id' => $model->id,
            'version' => 'v1',
            'currency' => 'USD',
            'effective_from' => now()->subDays(30),
            'status' => 'active',
            'pricing_data' => [
                'input_text_per_million' => '1.000000',
                'output_per_million' => '2.000000',
            ],
        ]);

        FxRateSnapshot::create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => '280.000000000000',
            'effective_from' => now()->subDays(30),
            'source' => 'test',
        ]);
    }

    // =========================================================================
    // 1. HISTORICAL PROVIDER-MODE IMMUTABILITY & MODE SWITCHING
    // =========================================================================

    public function test_managed_to_byok_switch_preserves_historical_managed_billability(): void
    {
        $business = $this->createBusiness('managed', true);
        $this->attachManagedPrepaidBilling($business, 1000000); // 10,000 PKR

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(1000, 500), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // 1. Call occurs while managed
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        $managedCall = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('managed', $managedCall->provider_mode);
        $this->assertSame('calculated', $managedCall->financial_status);
        $this->assertTrue(bccomp((string) $managedCall->billable_ai_total_pkr, '0', 6) > 0);

        // 2. Business switches to business_api
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);
        $business->aiSetting()->update(['provider_mode' => 'business_api']);

        // 3. Re-financialize / re-check historical managed call
        $freshCall = $managedCall->fresh();
        $this->assertSame('managed', $freshCall->provider_mode);
        $this->assertTrue(bccomp((string) $freshCall->billable_ai_total_pkr, '0', 6) > 0);

        // Account snapshot still includes the historical managed call
        $account = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame((string) $freshCall->billable_ai_total_pkr, (string) $account['consumed']);
    }

    public function test_byok_to_managed_switch_preserves_historical_byok_non_billability(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(1000, 500), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // 1. Call occurs while BYOK
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $byokCall = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('business_api', $byokCall->provider_mode);
        $this->assertSame('not_billable', $byokCall->financial_status);
        $this->assertSame('0.000000000000', (string) $byokCall->billable_ai_total_pkr);
        $this->assertSame('0.000000000000', (string) $byokCall->managed_service_fee_pkr);

        // 2. Business switches to managed
        $this->attachManagedPrepaidBilling($business, 1000000);
        $business->aiSetting()->update(['provider_mode' => 'managed']);

        // 3. Historical BYOK call must remain non-billable
        $freshCall = $byokCall->fresh();
        $this->assertSame('business_api', $freshCall->provider_mode);
        $this->assertSame('not_billable', $freshCall->financial_status);
        $this->assertSame('0.000000000000', (string) $freshCall->billable_ai_total_pkr);

        // Account snapshot has consumed = 0.000000000000 (BYOK is not counted)
        $account = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame('0.000000000000', (string) $account['consumed']);
    }

    // =========================================================================
    // 2. MIXED MANAGED / BYOK HISTORY & ACCOUNTING COEXISTENCE
    // =========================================================================

    public function test_mixed_history_accounting_and_statements_strictly_isolate_managed_charges(): void
    {
        $business = $this->createBusiness('managed', true);
        $this->attachManagedPostpaidBilling($business, 5000000); // 50,000 PKR spend limit
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(10000, 5000), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // Call 1 (Managed)
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        // Call 2 (Managed)
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        // Switch to BYOK
        $business->aiSetting()->update(['provider_mode' => 'business_api']);

        // Call 3 (BYOK)
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        // Call 4 (BYOK)
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        // Switch back to Managed
        $business->aiSetting()->update(['provider_mode' => 'managed']);

        // Call 5 (Managed)
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        $allCalls = AiProviderCall::where('business_id', $business->id)->orderBy('created_at')->get();
        $this->assertCount(5, $allCalls);

        $managedCalls = $allCalls->filter(fn ($c) => $c->provider_mode === 'managed');
        $byokCalls = $allCalls->filter(fn ($c) => $c->provider_mode === 'business_api');

        $this->assertCount(3, $managedCalls);
        $this->assertCount(2, $byokCalls);

        // Compute expected managed billable sum
        $expectedManagedSum = '0.000000000000';
        foreach ($managedCalls as $c) {
            $expectedManagedSum = DecimalMath::add($expectedManagedSum, (string) $c->billable_ai_total_pkr);
        }

        // 1. Account Snapshot
        $account = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame($expectedManagedSum, (string) $account['current_accrued_charges']);
        $this->assertSame($expectedManagedSum, (string) $account['consumed']);

        // 2. Draft Statement
        $statementService = app(BusinessAiBillingStatementService::class);
        $statement = $statementService->generateDraft($business->id);

        $this->assertSame(3, (int) ($statement->usage_summary['provider_calls'] ?? 0));
        $this->assertSame($expectedManagedSum, (string) $statement->billable_ai_total_pkr);

        // 3. Finalize Statement & Collect
        Carbon::setTestNow(now()->addMonths(2));
        $finalized = $statementService->finalize($statement->id);
        Carbon::setTestNow();

        $this->assertSame('finalized', $finalized->statement_status);
        $this->assertSame(DecimalMath::toMinorUnitsHalfUp($expectedManagedSum), (int) $finalized->final_payable_amount_minor);

        // Collection is strictly for the managed amount
        $collectionService = app(BusinessAiStatementCollectionService::class);
        $collected = $collectionService->recordCollection($finalized->id, $finalized->final_payable_amount_minor, 'cash', 'test_ref', 'test notes', 'super_admin', null);
        $this->assertSame('paid', $collected->collection_status);
        $this->assertSame(0, (int) $collected->outstanding_amount_minor);
    }

    // =========================================================================
    // 3. PREPAID & POSTPAID BALANCE INTEGRITY ACROSS MODE SWITCHES
    // =========================================================================

    public function test_prepaid_balance_is_not_consumed_by_byok_and_resumes_correctly_on_managed_switch(): void
    {
        $business = $this->createBusiness('managed', true);
        $this->attachManagedPrepaidBilling($business, 100000); // 1,000 PKR
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(5000, 2000), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // Managed Call 1
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        $managedCall = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $account1 = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $initialConsumed = (string) $account1['consumed'];
        $initialRemaining = (string) $account1['remaining_balance'];

        // Switch to BYOK
        $business->aiSetting()->update(['provider_mode' => 'business_api']);

        // Execute 5 BYOK calls
        for ($i = 0; $i < 5; $i++) {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
        }

        // Remaining balance must remain EXACTLY identical
        $account2 = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame($initialConsumed, (string) $account2['consumed']);
        $this->assertSame($initialRemaining, (string) $account2['remaining_balance']);

        // Switch back to Managed
        $business->aiSetting()->update(['provider_mode' => 'managed']);

        // Managed Call 2 resumes deducting from original balance
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        $managedCalls = AiProviderCall::where('business_id', $business->id)->where('provider_mode', 'managed')->get();
        $this->assertCount(2, $managedCalls);

        $expectedFinalConsumed = DecimalMath::add((string) $managedCalls[0]->billable_ai_total_pkr, (string) $managedCalls[1]->billable_ai_total_pkr);
        $account3 = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame($expectedFinalConsumed, (string) $account3['consumed']);
    }

    public function test_postpaid_spend_limit_and_hard_stop_are_untouched_by_byok(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        // Attach postpaid setting with tiny spend limit (10 PKR) and hard stop enabled
        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'postpaid',
            'postpaid_spend_limit_minor' => 1000, // 10 PKR
            'hard_stop_enabled' => true,
        ]);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(50000, 20000), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // Large BYOK call that would far exceed the 10 PKR managed limit if it were managed
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        // BYOK call succeeds, zero postpaid accrual, zero threshold events
        $account = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame('0.000000000000', (string) $account['current_accrued_charges']);
        $this->assertSame('10.000000000000', (string) $account['remaining_spend_limit']);
        $this->assertSame(0, BusinessAiBillingEvent::where('business_id', $business->id)->count());
    }

    // =========================================================================
    // 4. MISSING FX & PRICING RESILIENCE
    // =========================================================================

    public function test_byok_missing_fx_does_not_create_receivable_and_does_not_block_statement_finalization(): void
    {
        // 1. Create a business with mixed calls
        $business = $this->createBusiness('managed', true);
        $this->attachManagedPostpaidBilling($business, 5000000);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(1000, 500), 200)]);
        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // Managed Call (has FX available)
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        // Switch to BYOK
        $business->aiSetting()->update(['provider_mode' => 'business_api']);

        // Delete FX snapshot so future resolution fails
        FxRateSnapshot::query()->delete();

        // BYOK Call without FX
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $byokCall = AiProviderCall::where('business_id', $business->id)->where('provider_mode', 'business_api')->firstOrFail();
        $this->assertSame('unresolved_fx', $byokCall->financial_status);
        $this->assertNull($byokCall->billable_ai_total_pkr);

        // Switch back to managed
        $business->aiSetting()->update(['provider_mode' => 'managed']);

        // Re-create FX for statement generation
        FxRateSnapshot::create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => '280.000000000000',
            'effective_from' => now()->subDays(30),
            'source' => 'test',
        ]);

        // Managed statement draft generation and finalization must SUCCEED without being blocked by the unresolved BYOK FX
        $statementService = app(BusinessAiBillingStatementService::class);
        $statement = $statementService->generateDraft($business->id);

        Carbon::setTestNow(now()->addMonths(2));
        $finalized = $statementService->finalize($statement->id);
        Carbon::setTestNow();

        $this->assertSame('finalized', $finalized->statement_status);
        $this->assertSame(0, (int) ($finalized->diagnostics['unresolved_calls_at_finalization'] ?? 0));
    }

    public function test_byok_missing_pricing_does_not_create_debt_or_block_statement(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        // Call with an unpriced model ID
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(1000, 500, 'unpriced-custom-model'), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, 'unpriced-custom-model');
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, 'unpriced-custom-model'));

        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('unresolved', $call->cost_status);
        $this->assertSame('no_provider_cost', $call->financial_status);
        $this->assertNull($call->billable_ai_total_pkr);
        $this->assertSame('0.000000000000', (string) ($call->managed_service_fee_pkr ?? '0.000000000000'));

        // Account snapshot remains cleanly 0
        $account = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame('0.000000000000', (string) $account['consumed']);
    }

    // =========================================================================
    // 5. HISTORICAL SNAPSHOT IMMUTABILITY (PRICING, FX, FEE)
    // =========================================================================

    public function test_subsequent_pricing_and_fx_and_fee_changes_do_not_mutate_historical_byok_snapshots(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(10000, 5000), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $originalUsd = (string) $call->provider_cost_usd;
        $originalPkr = (string) $call->provider_cost_pkr;

        // 1. Add a new pricing version with 10x higher prices
        $model = AiModel::where('provider_model_id', self::MODEL_ID)->firstOrFail();
        AiModelPricingVersion::create([
            'ai_model_id' => $model->id,
            'version' => 'v2-expensive',
            'currency' => 'USD',
            'effective_from' => now()->addMinute(),
            'status' => 'active',
            'pricing_data' => ['input_text_per_million' => '10.000000', 'output_per_million' => '20.000000'],
        ]);

        // 2. Add a new FX snapshot with 2x higher rate
        FxRateSnapshot::create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => '560.000000000000',
            'effective_from' => now()->addMinute(),
            'source' => 'test',
        ]);

        // 3. Update global managed fee
        app(\App\Domain\AI\Api\AiBillingApiService::class)->updateGlobalFee('25.000');

        // 4. Run pricing and financializer on the historical call
        app(ProviderCallPricingService::class)->price($call);
        app(AiProviderCallFinancializer::class)->financialize($call->fresh());

        $freshCall = $call->fresh();

        // Historical snapshots MUST NOT mutate
        $this->assertSame($originalUsd, (string) $freshCall->provider_cost_usd);
        $this->assertSame($originalPkr, (string) $freshCall->provider_cost_pkr);
        $this->assertSame('0.000000000000', (string) $freshCall->managed_service_fee_pkr);
        $this->assertSame('0.000000000000', (string) $freshCall->billable_ai_total_pkr);
        $this->assertSame('not_billable', $freshCall->financial_status);
    }

    // =========================================================================
    // 6. BACKFILL IDEMPOTENCY & FINANCIALIZATION
    // =========================================================================

    public function test_financialization_backfill_command_is_idempotent_and_preserves_byok_zero_receivable(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(1000, 500), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('not_billable', $call->financial_status);

        // Run artisan financialization backfill twice
        Artisan::call('ai:financialize-provider-calls');
        Artisan::call('ai:financialize-provider-calls');

        $freshCall = $call->fresh();
        $this->assertSame('not_billable', $freshCall->financial_status);
        $this->assertSame('0.000000000000', (string) $freshCall->managed_service_fee_pkr);
        $this->assertSame('0.000000000000', (string) $freshCall->billable_ai_total_pkr);
        $this->assertNull($freshCall->spend_reservation_id);
    }

    // =========================================================================
    // 7. IN-FLIGHT IMMUTABILITY (MODE SWITCH & CREDENTIAL ROTATION DURING RUN)
    // =========================================================================

    public function test_in_flight_provider_attempt_preserves_its_started_provider_mode(): void
    {
        $business = $this->createBusiness('managed', true);
        $this->attachManagedPrepaidBilling($business, 1000000);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        // Prepare context with managed mode
        $context = new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID);

        // Simulate admin changing setting to business_api before finalization
        Http::fake(function () use ($business) {
            $business->aiSetting()->update(['provider_mode' => 'business_api']);
            return Http::response($this->geminiSuccessPayload(1000, 500), 200);
        });

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, $context);

        // The in-flight call must finalize as managed because its context was managed
        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('managed', $call->provider_mode);
        $this->assertSame('calculated', $call->financial_status);
        $this->assertTrue(bccomp((string) $call->billable_ai_total_pkr, '0', 6) > 0);
    }

    public function test_credential_deletion_does_not_corrupt_or_mutate_historical_byok_calls(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(1000, 500), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $callId = $call->id;

        // Delete credential completely
        $business->aiCredential()->delete();

        // Historical call remains intact, queryable, with its full provider cost analytics
        $freshCall = AiProviderCall::findOrFail($callId);
        $this->assertSame('business_api', $freshCall->provider_mode);
        $this->assertSame('not_billable', $freshCall->financial_status);
        $this->assertNotNull($freshCall->provider_cost_usd);
        $this->assertNotNull($freshCall->provider_cost_pkr);
    }

    // =========================================================================
    // 8. GLOBAL AI ENABLEMENT VS MANAGED BILLING CONFIGURATION
    // =========================================================================

    public function test_byok_does_not_require_managed_billing_configuration_to_execute(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);
        // NO BusinessAiBillingSetting created

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(1000, 500), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // Must run successfully without throwing billing_configuration_required
        $result = $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $this->assertNotNull($result['text'] ?? null);
        $this->assertSame(1, AiProviderCall::where('business_id', $business->id)->count());
    }

    public function test_global_ai_disabled_blocks_all_execution_regardless_of_byok(): void
    {
        $business = $this->createBusiness('business_api', false); // ai_enabled = false
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Disabled Cust', 'phone' => '+923000000001']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hello']);

        Http::fake();
        Queue::fake([SendWhatsAppMessage::class]);

        $job = new ProcessConversationMessage($conversation->id, $message->id);
        $job->handle(app(NativeChatbotEngine::class));

        Http::assertNothingSent();
        $this->assertSame(0, AiProviderCall::where('business_id', $business->id)->count());
    }

    // =========================================================================
    // 9. API REPRESENTATION OF BYOK VS MANAGED TOTALS
    // =========================================================================

    public function test_api_owner_and_admin_distinguish_provider_cost_from_orderpilot_receivable(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(10000, 5000), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $apiService = app(\App\Domain\AI\Api\AiBillingApiService::class);

        // Owner Overview
        $ownerOverview = $apiService->ownerOverview($business);
        $this->assertSame('business_api', $ownerOverview['ai']['provider']['provider_mode']);
        $this->assertSame('operational', $ownerOverview['ai']['provider']['runtime_state']);
        $this->assertSame('0.000000000000', $ownerOverview['billing']['consumed']['amount']);

        $callData = $ownerOverview['recent_provider_calls']['data'][0];
        $this->assertSame('business_api', $callData['provider_mode']);
        // Customer-facing managed-fee/billable fields were retired with AI customer billing.
        $this->assertArrayNotHasKey('managed_service_fee_pkr', $callData);
        $this->assertArrayNotHasKey('billable_ai_total_pkr', $callData);
        $this->assertTrue(bccomp($callData['provider_cost_pkr']['amount'], '0', 2) > 0);

        // SuperAdmin sees real internal provider cost, never a customer receivable.
        $adminRequest = new \Illuminate\Http\Request(['date_from' => now()->subDay()->toDateTimeString(), 'date_to' => now()->addMinute()->toDateTimeString()]);
        $adminOverview = app(\App\Http\Controllers\Api\V1\AiBillingController::class)->adminOverview($adminRequest)->getData(true)['data'];
        $this->assertArrayNotHasKey('financial', $adminOverview);
        $this->assertTrue(bccomp($adminOverview['internal_provider_cost']['pkr']['amount'], '0', 2) > 0);
        $this->assertSame(0, $adminOverview['unresolved_cost_calls']);
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    private function createBusiness(string $mode, bool $aiEnabled): Business
    {
        $business = Business::create([
            'name' => 'Hardening Test '.uniqid(),
            'slug' => 'hardening-test-'.uniqid(),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'phone' => '+92300'.rand(1000000, 9999999),
            'plan' => 'Business',
            'ai_enabled' => $aiEnabled,
            'is_active' => true,
            'approval_status' => 'approved',
        ]);

        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => $mode,
        ]);

        return $business;
    }

    private function attachBusinessCredential(Business $business, string $secret): BusinessAiCredential
    {
        return BusinessAiCredential::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'credential_type' => 'api_key',
            'encrypted_secret' => $secret,
            'key_last_four' => substr($secret, -4),
            'status' => 'valid',
            'configured_by_type' => 'owner',
        ]);
    }

    private function attachManagedPrepaidBilling(Business $business, int $topUpMinor): void
    {
        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'prepaid',
            'hard_stop_enabled' => true,
            'managed_fee_mode' => 'global',
        ]);

        BusinessAiBudgetEntry::create([
            'business_id' => $business->id,
            'entry_type' => 'top_up',
            'amount_minor' => $topUpMinor,
            'currency' => 'PKR',
        ]);
    }

    private function attachManagedPostpaidBilling(Business $business, int $limitMinor): void
    {
        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'postpaid',
            'postpaid_spend_limit_minor' => $limitMinor,
            'hard_stop_enabled' => true,
            'managed_fee_mode' => 'global',
        ]);
    }

    /** @return array<string, mixed> */
    private function geminiSuccessPayload(int $promptTokens = 100, int $candidateTokens = 50, ?string $modelVersion = null): array
    {
        return [
            'responseId' => 'resp-'.uniqid(),
            'modelVersion' => $modelVersion ?? self::MODEL_ID,
            'usageMetadata' => [
                'promptTokenCount' => $promptTokens,
                'candidatesTokenCount' => $candidateTokens,
                'totalTokenCount' => $promptTokens + $candidateTokens,
            ],
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'Hardening verification response.'],
                        ],
                    ],
                    'finishReason' => 'STOP',
                ],
            ],
        ];
    }
}
