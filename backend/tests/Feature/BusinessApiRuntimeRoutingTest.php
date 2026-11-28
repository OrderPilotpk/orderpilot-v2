<?php

namespace Tests\Feature;

use App\Domain\AI\Api\AiBillingApiService;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\GeminiProviderCallRecorder;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingEvent;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class BusinessApiRuntimeRoutingTest extends TestCase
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
            'effective_from' => now()->subDays(5),
            'status' => 'active',
            'pricing_data' => [
                'input_text_per_million' => '1.000000',
                'output_per_million' => '2.000000',
            ],
        ]);

        FxRateSnapshot::create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => '278.500000000000',
            'effective_from' => now()->subDays(5),
            'source' => 'test',
        ]);
    }

    // ==========================================
    // PART AA: CREDENTIAL ROUTING & HEADERS
    // ==========================================

    public function test_managed_runtime_uses_platform_key_in_header_never_in_url(): void
    {
        $business = $this->createBusiness('managed', true);
        $this->attachManagedBilling($business);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', null, null, self::MODEL_ID));

        Http::assertSent(function (Request $request) {
            $this->assertSame(self::PLATFORM_KEY, $request->header('x-goog-api-key')[0] ?? null);
            $this->assertStringNotContainsString(self::PLATFORM_KEY, $request->url());
            $this->assertStringNotContainsString('key=', $request->url());

            return true;
        });
    }

    public function test_business_api_runtime_uses_business_owned_key_and_does_not_use_platform_key(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        Http::assertSent(function (Request $request) {
            $sentKey = $request->header('x-goog-api-key')[0] ?? null;
            $this->assertSame(self::BUSINESS_KEY, $sentKey);
            $this->assertNotSame(self::PLATFORM_KEY, $sentKey);
            $this->assertStringNotContainsString(self::BUSINESS_KEY, $request->url());
            $this->assertStringNotContainsString('key=', $request->url());

            return true;
        });
    }

    public function test_credential_never_persists_in_ai_provider_calls_table_or_metadata(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $rawAttributes = json_encode($call->getAttributes());

        $this->assertStringNotContainsString(self::BUSINESS_KEY, $rawAttributes);
        $this->assertStringNotContainsString(self::PLATFORM_KEY, $rawAttributes);
    }

    public function test_missing_business_credential_fails_closed_before_http(): void
    {
        $business = $this->createBusiness('business_api', true);
        // No credential attached

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
            $this->fail('Expected BusinessApiCredentialRequiredException was not thrown.');
        } catch (BusinessApiCredentialRequiredException $e) {
            $this->assertSame(BusinessApiCredentialRequiredException::ERROR_CODE, $e::ERROR_CODE);
            $this->assertSame('Business API credential is required before AI can run.', $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame(0, AiProviderCall::where('business_id', $business->id)->count());
        $this->assertSame(0, AiSpendReservation::where('business_id', $business->id)->count());
    }

    public function test_deleted_credential_fails_closed_before_http(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        // Delete credential
        $business->aiCredential()->delete();

        Http::fake();

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
            $this->fail('Expected BusinessApiCredentialRequiredException after credential deletion.');
        } catch (BusinessApiCredentialRequiredException $e) {
            $this->assertSame(BusinessApiCredentialRequiredException::ERROR_CODE, $e::ERROR_CODE);
        }

        Http::assertNothingSent();
    }

    public function test_replaced_credential_is_used_on_next_request_without_stale_cache(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        // Rotate/replace credential
        $newKey = 'new-rotated-key-77777';
        $cred = $business->aiCredential()->firstOrFail();
        $cred->forceFill(['encrypted_secret' => $newKey, 'key_last_four' => '7777', 'rotated_at' => now()])->save();

        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $requests = Http::recorded();
        $this->assertCount(2, $requests);
        $this->assertSame(self::BUSINESS_KEY, $requests[0][0]->header('x-goog-api-key')[0] ?? null);
        $this->assertSame($newKey, $requests[1][0]->header('x-goog-api-key')[0] ?? null);
    }

    // ==========================================
    // PART AB: FINANCIAL & METERING SEMANTICS
    // ==========================================

    public function test_byok_provider_call_is_durably_metered_with_zero_managed_fee_and_zero_billable_total(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();

        $this->assertSame('business_api', $call->provider_mode);
        $this->assertSame(self::MODEL_ID, $call->requested_model);
        $this->assertSame(self::MODEL_ID, $call->actual_model);
        $this->assertSame('success', $call->status);
        $this->assertSame('finalized', $call->metering_state);
        $this->assertNull($call->spend_reservation_id);

        // Provider costing (calculated for analytics visibility)
        $this->assertSame('calculated', $call->cost_status);
        $this->assertNotNull($call->provider_cost_usd);
        $this->assertTrue(bccomp((string) $call->provider_cost_usd, '0', 8) > 0);

        // PKR estimation exists for business visibility
        $this->assertNotNull($call->provider_cost_pkr);
        $this->assertTrue(bccomp((string) $call->provider_cost_pkr, '0', 4) > 0);

        // STRICT BYOK GUARANTEES: Managed Service Fee = 0, Billable Total = 0, Not Billable
        $this->assertSame('0.000000000000', (string) $call->managed_service_fee_pkr);
        $this->assertSame('0.000000000000', (string) $call->billable_ai_total_pkr);
        $this->assertSame('not_billable', $call->financial_status);
        $this->assertFalse($call->financial_breakdown['orderpilot_billable'] ?? true);
        $this->assertSame('not_applicable', $call->managed_fee_mode_snapshot);
    }

    public function test_byok_bypasses_spend_authorization_and_leaves_prepaid_balance_untouched(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        // Give business prepaid funds
        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'prepaid',
            'hard_stop_enabled' => true,
        ]);
        BusinessAiBudgetEntry::create([
            'business_id' => $business->id,
            'entry_type' => 'top_up',
            'amount_minor' => 500000, // 5000 PKR
            'currency' => 'PKR',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        // ZERO spend reservations created
        $this->assertSame(0, AiSpendReservation::where('business_id', $business->id)->count());

        // Prepaid balance untouched (remains exactly 500,000 minor units)
        $topUpSum = BusinessAiBudgetEntry::where('business_id', $business->id)->sum('amount_minor');
        $this->assertSame(500000, (int) $topUpSum);
    }

    public function test_byok_does_not_accrue_postpaid_debt_or_trigger_threshold_events(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'postpaid',
            'custom_spend_limit_minor' => 1000000,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $this->assertSame(0, AiSpendReservation::where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessAiBillingEvent::where('business_id', $business->id)->count());
    }

    public function test_billing_statements_exclude_byok_calls_from_payable_receivable(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'postpaid',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        // Generate draft statement
        $service = app(BusinessAiBillingStatementService::class);
        $statement = $service->generateDraft($business->id);

        $this->assertSame(0, (int) ($statement->usage_summary['calls_count'] ?? 0));
        $this->assertSame('0.000000000000', (string) $statement->billable_ai_total_pkr);
        $this->assertSame('0.000000000000', (string) $statement->provider_cost_pkr);
        $this->assertSame('0.000000000000', (string) $statement->managed_service_fee_pkr);
        $this->assertSame(0, (int) $statement->final_payable_amount_minor);
    }

    // ==========================================
    // PART AC: FAILURE PATHS & SAFETY
    // ==========================================

    public function test_invalid_business_key_causes_durable_failure_row_without_platform_key_retry(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, 'invalid-key-xyz');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => [
                    'code' => 400,
                    'message' => 'API key not valid. Please pass a valid API key.',
                    'status' => 'INVALID_ARGUMENT',
                ],
            ], 400),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
            $this->fail('Expected RuntimeException on invalid key.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('400', $e->getMessage());
        }

        // Must record 1 failed durable call
        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('business_api', $call->provider_mode);
        $this->assertSame('failed', $call->status);
        $this->assertSame(400, $call->http_status);
        $this->assertNull($call->spend_reservation_id);
        $this->assertSame(0, AiSpendReservation::where('business_id', $business->id)->count());

        // HTTP assertion: exactly 1 request made, using business key, NEVER platform key
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->header('x-goog-api-key')[0] === 'invalid-key-xyz');
    }

    public function test_provider_fallback_candidate_model_still_uses_business_key(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        // First call to primary model fails with 404 (load / deprecated), triggers candidate failover
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/'.self::MODEL_ID.':generateContent' => Http::response(['error' => ['code' => 404, 'message' => 'model not found']], 404),
            'generativelanguage.googleapis.com/v1beta/models/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $requests = Http::recorded();
        $this->assertGreaterThanOrEqual(2, count($requests));

        foreach ($requests as [$request]) {
            $this->assertSame(self::BUSINESS_KEY, $request->header('x-goog-api-key')[0] ?? null);
            $this->assertNotSame(self::PLATFORM_KEY, $request->header('x-goog-api-key')[0] ?? null);
        }
    }

    public function test_local_metering_finalization_failure_does_not_resend_gemini_request(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY);

        $failingRecorder = new class extends GeminiProviderCallRecorder
        {
            protected function persistFinalization(AiProviderCall $call, array $values): AiProviderCall
            {
                throw new RuntimeException('DB write failure during finalize');
            }
        };

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID, null, null, $failingRecorder);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
            $this->fail('Expected AiProviderAttemptFinalizationException was not thrown.');
        } catch (AiProviderAttemptFinalizationException) {
            // Expected
        }

        // Only 1 HTTP request made! No duplicate retry due to ledger failure!
        Http::assertSentCount(1);
    }

    public function test_ai_disabled_blocks_byok_execution(): void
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

    public function test_missing_credential_marks_attention_and_sends_one_fallback_reply_with_one_incident(): void
    {
        $business = $this->createBusiness('business_api', true);
        // No credential

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Missing Cred Cust', 'phone' => '+923000000002']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hello']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);
        Queue::fake([SendWhatsAppMessage::class]);

        $job = new ProcessConversationMessage($conversation->id, $message->id);
        $job->handle(app(NativeChatbotEngine::class));

        // BYOK now fails closed; it must never fall back to the platform credential.
        $this->assertSame('needs_attention', $conversation->fresh()->ai_status);
        Http::assertNothingSent();
        // The customer is not left in silence any more: exactly one fallback reply and one incident are recorded,
        // and a repeat of the job adds neither.
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
        $this->assertSame(1, \App\Models\BusinessIncident::where('business_id', $business->id)->count());
        $job->handle(app(NativeChatbotEngine::class));
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
        $this->assertSame(1, \App\Models\BusinessIncident::where('business_id', $business->id)->count());
    }

    // ==========================================
    // PART AD: SECURITY & RBAC
    // ==========================================

    public function test_tenant_isolation_business_a_cannot_resolve_business_b_credential(): void
    {
        $businessA = $this->createBusiness('business_api', true);
        $businessB = $this->createBusiness('business_api', true);

        $this->attachBusinessCredential($businessA, 'business-a-secret-1111');
        // Business B has no credential

        $resolver = new BusinessAiCredentialResolver;

        $this->assertSame('business-a-secret-1111', $resolver->resolve($businessA->id));

        $this->expectException(BusinessApiCredentialRequiredException::class);
        $resolver->resolve($businessB->id);
    }

    public function test_credential_serialization_remains_hidden_from_json_and_array(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, 'super-secret-key-999');

        $asArray = $credential->toArray();
        $asJson = json_encode($credential);

        $this->assertArrayNotHasKey('encrypted_secret', $asArray);
        $this->assertStringNotContainsString('super-secret-key-999', $asJson);

        // Stored value in DB is encrypted
        $rawValue = DB::table('business_ai_credentials')->where('id', $credential->id)->value('encrypted_secret');
        $this->assertNotSame('super-secret-key-999', $rawValue);
    }

    public function test_owner_and_super_admin_save_credential_preserves_role_without_exposing_raw_secret(): void
    {
        $business = $this->createBusiness('business_api', true);
        $owner = User::factory()->create();
        $admin = User::factory()->create();

        $apiService = app(AiBillingApiService::class);

        // 1. Owner saves credential
        $ownerCred = $apiService->saveCredential($business, 'owner-secret-key-8888', 'owner', (string) $owner->id);
        $this->assertSame('owner', $ownerCred->configured_by_type);
        $this->assertSame('8888', $ownerCred->key_last_four);
        $this->assertArrayNotHasKey('encrypted_secret', $ownerCred->toArray());

        $providerData = $apiService->provider($business->aiSetting, $ownerCred);
        $this->assertSame('business_api', $providerData['provider_mode']);
        $this->assertSame('operational', $providerData['runtime_state']);
        $this->assertTrue($providerData['credential']['configured']);
        $this->assertSame('8888', $providerData['credential']['last_four']);
        $this->assertSame('owner', $providerData['credential']['configured_by']);
        $this->assertArrayNotHasKey('encrypted_secret', $providerData['credential']);

        // 2. Super Admin saves credential (rotates/updates)
        $adminCred = $apiService->saveCredential($business, 'admin-secret-key-9999', 'super_admin', (string) $admin->id);
        $this->assertSame('super_admin', $adminCred->configured_by_type);
        $this->assertSame('9999', $adminCred->key_last_four);
        $this->assertArrayNotHasKey('encrypted_secret', $adminCred->toArray());

        $providerDataAdmin = $apiService->provider($business->aiSetting, $adminCred);
        $this->assertSame('business_api', $providerDataAdmin['provider_mode']);
        $this->assertSame('super_admin', $providerDataAdmin['credential']['configured_by']);
        $this->assertArrayNotHasKey('encrypted_secret', $providerDataAdmin['credential']);
    }

    public function test_logs_and_exceptions_never_contain_the_secret(): void
    {
        $business = $this->createBusiness('business_api', true);
        $secret = 'AIzaSyTestGoogleApiKey01234567890123456';
        $this->attachBusinessCredential($business, $secret);

        Log::spy();

        // Simulate provider error
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => [
                    'code' => 400,
                    'message' => "Invalid key: {$secret}",
                ],
            ], 400),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
        } catch (RuntimeException $e) {
            // Exception message must NOT contain raw secret
            $this->assertStringNotContainsString($secret, $e->getMessage());
        }

        // Check logged messages
        Log::shouldHaveReceived('error')->atLeast()->once()->withArgs(function (string $message, array $context = []) use ($secret): bool {
            return ! str_contains($message, $secret)
                && ! str_contains(json_encode($context), $secret);
        });
    }

    // ==========================================
    // HELPERS
    // ==========================================

    private function createBusiness(string $mode, bool $aiEnabled): Business
    {
        $business = Business::create([
            'name' => 'BYOK Test '.uniqid(),
            'slug' => 'byok-test-'.uniqid(),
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

    private function attachManagedBilling(Business $business): void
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
            'amount_minor' => 1000000,
            'currency' => 'PKR',
        ]);
    }

    /** @return array<string, mixed> */
    private function geminiSuccessPayload(): array
    {
        return [
            'responseId' => 'resp-'.uniqid(),
            'modelVersion' => self::MODEL_ID,
            'usageMetadata' => [
                'promptTokenCount' => 100,
                'candidatesTokenCount' => 50,
                'totalTokenCount' => 150,
            ],
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'Hello! How can I help you today?'],
                        ],
                    ],
                    'finishReason' => 'STOP',
                ],
            ],
        ];
    }
}
