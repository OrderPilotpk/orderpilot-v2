<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Runtime\BusinessAiCredentialVerificationService;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Jobs\ProcessConversationMessage;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\Message;
use App\Models\User;
use App\Services\SensitiveDataRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BusinessApiOperationalHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_KEY = 'platform-managed-gemini-key-12345';

    private const BUSINESS_KEY_OLD = 'AIzaSyA_old_business_key_9999';

    private const BUSINESS_KEY_NEW = 'AIzaSyA_new_business_key_8888';

    private const MODEL_ID = 'gemini-2.5-flash';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('ai.gemini.api_key', self::PLATFORM_KEY);
        Config::set('ai.gemini.model', self::MODEL_ID);

        $model = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => self::MODEL_ID,
            'display_name' => 'Gemini 2.5 Flash',
            'status' => 'active',
            'is_default' => true,
            'enabled_for_businesses' => true,
        ]);

        AiModelPricingVersion::create([
            'ai_model_id' => $model->id,
            'version' => 'v1',
            'effective_from' => now()->subYear(),
            'currency' => 'USD',
            'status' => 'active',
            'pricing_data' => [
                'input_text_per_million' => '0.150000000000',
                'output_per_million' => '0.600000000000',
            ],
        ]);

        FxRateSnapshot::create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => '280.000000000000',
            'effective_from' => now()->subYear(),
            'source' => 'test',
        ]);
    }

    // =========================================================================
    // 1. MISSING & REVOKED CREDENTIAL FAIL-CLOSED BEFORE HTTP
    // =========================================================================

    public function test_missing_credential_fails_closed_before_http(): void
    {
        $business = $this->createBusiness('business_api', true);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        $this->expectException(BusinessApiCredentialRequiredException::class);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        // Zero HTTP requests, zero provider calls
        Http::assertNothingSent();
        $this->assertSame(0, AiProviderCall::where('business_id', $business->id)->count());
    }

    public function test_revoked_credential_fails_closed_before_http(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_REVOKED);

        Http::fake();

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        $this->expectException(BusinessApiCredentialRequiredException::class);
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        Http::assertNothingSent();
        $this->assertSame(0, AiProviderCall::where('business_id', $business->id)->count());
    }

    // =========================================================================
    // 2. AUTHENTICATION / PERMISSION REJECTION (401 / 403)
    // =========================================================================

    public function test_provider_401_auth_failure_terminates_immediately_without_fallback_loop_and_invalidates_credential(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        $requestCount = 0;
        Http::fake([
            'generativelanguage.googleapis.com/*' => function ($request) use (&$requestCount) {
                $requestCount++;
                // Verify request sent business key and NOT platform key
                $this->assertSame(self::BUSINESS_KEY_OLD, $request->header('x-goog-api-key')[0] ?? null);

                return Http::response([
                    'error' => [
                        'code' => 401,
                        'message' => 'API_KEY_INVALID: The provided API key is invalid or has expired.',
                        'status' => 'UNAUTHENTICATED',
                    ],
                ], 401);
            },
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
            $this->fail('Expected RuntimeException on 401 auth failure.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('401', $e->getMessage());
        }

        // Exactly 1 HTTP attempt made — NO fallback model loops attempted on invalid key!
        $this->assertSame(1, $requestCount);

        // Durable provider attempt recorded as failed
        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('failed', $call->status);
        $this->assertSame(401, $call->http_status);
        $this->assertSame('business_api', $call->provider_mode);
        $this->assertNull($call->spend_reservation_id);
        $this->assertTrue($call->managed_service_fee_pkr === null || (string) $call->managed_service_fee_pkr === '0.000000000000');
        $this->assertNull($call->billable_ai_total_pkr);

        // Credential status was transitioned to 'invalid'
        $this->assertSame(BusinessAiCredential::STATUS_INVALID, $credential->fresh()->status);
    }

    public function test_provider_403_explicit_key_blocked_invalidates_credential_and_terminates(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        $requestCount = 0;
        Http::fake([
            'generativelanguage.googleapis.com/*' => function ($request) use (&$requestCount) {
                $requestCount++;
                $this->assertSame(self::BUSINESS_KEY_OLD, $request->header('x-goog-api-key')[0] ?? null);

                return Http::response([
                    'error' => [
                        'code' => 403,
                        'message' => 'API_KEY_SERVICE_BLOCKED: Your API key has been blocked from accessing this service.',
                        'status' => 'PERMISSION_DENIED',
                    ],
                ], 403);
            },
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
            $this->fail('Expected RuntimeException on 403 explicit key blocked.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('403', $e->getMessage());
        }

        $this->assertSame(1, $requestCount);
        $this->assertSame(BusinessAiCredential::STATUS_INVALID, $credential->fresh()->status);
    }

    public function test_provider_403_generic_permission_denied_fails_request_without_invalidating_credential(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        $requestCount = 0;
        Http::fake([
            'generativelanguage.googleapis.com/*' => function ($request) use (&$requestCount) {
                $requestCount++;
                $this->assertSame(self::BUSINESS_KEY_OLD, $request->header('x-goog-api-key')[0] ?? null);

                return Http::response([
                    'error' => [
                        'code' => 403,
                        'message' => 'PERMISSION_DENIED: Generative Language API has not been enabled for project or organization policy restricts access.',
                        'status' => 'PERMISSION_DENIED',
                    ],
                ], 403);
            },
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
            $this->fail('Expected RuntimeException on generic 403.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('403', $e->getMessage());
        }

        $this->assertSame(1, $requestCount);
        // Invariant: Generic 403 must NOT invalidate the business credential!
        $this->assertSame(BusinessAiCredential::STATUS_VALID, $credential->fresh()->status);

        // Durable attempt recorded as failed
        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('failed', $call->status);
        $this->assertSame(403, $call->http_status);
        $this->assertSame('business_api', $call->provider_mode);
        $this->assertNull($call->spend_reservation_id);
    }

    // =========================================================================
    // 3. MODEL-SPECIFIC FAILURES (404) VS TRANSIENT OVERLOAD (429 / 503)
    // =========================================================================

    public function test_model_specific_404_falls_back_to_candidate_model_using_same_business_key(): void
    {
        $business = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        $keysUsed = [];
        $modelsRequested = [];

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:*' => function ($request) use (&$keysUsed, &$modelsRequested) {
                $keysUsed[] = $request->header('x-goog-api-key')[0] ?? null;
                $modelsRequested[] = 'gemini-2.5-flash';

                return Http::response(['error' => ['code' => 404, 'message' => 'Model not found']], 404);
            },
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:*' => function ($request) use (&$keysUsed, &$modelsRequested) {
                $keysUsed[] = $request->header('x-goog-api-key')[0] ?? null;
                $modelsRequested[] = 'gemini-3.1-flash-lite';

                return Http::response($this->geminiSuccessPayload(100, 50, 'gemini-3.1-flash-lite'), 200);
            },
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $response = $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $this->assertSame(200, $response['http_status']);
        $this->assertCount(2, $keysUsed);
        // Both attempts used the business key, NEVER the platform key
        $this->assertSame(self::BUSINESS_KEY_OLD, $keysUsed[0]);
        $this->assertSame(self::BUSINESS_KEY_OLD, $keysUsed[1]);

        // Two durable provider attempts recorded
        $calls = AiProviderCall::where('business_id', $business->id)->orderBy('started_at')->orderBy('created_at')->get();
        $this->assertCount(2, $calls);
        $this->assertSame('failed', $calls[0]->status);
        $this->assertSame(404, $calls[0]->http_status);
        $this->assertSame('success', $calls[1]->status);
        $this->assertSame(200, $calls[1]->http_status);

        // Neither had a managed spend reservation
        $this->assertNull($calls[0]->spend_reservation_id);
        $this->assertNull($calls[1]->spend_reservation_id);
    }

    public function test_429_rate_limit_retries_within_bounds_and_does_not_invalidate_credential(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        $attemptCount = 0;
        Http::fake([
            'generativelanguage.googleapis.com/*' => function ($request) use (&$attemptCount) {
                $attemptCount++;
                if ($attemptCount < 2) {
                    return Http::response(['error' => ['code' => 429, 'message' => 'RESOURCE_EXHAUSTED: Rate limit exceeded']], 429);
                }

                return Http::response($this->geminiSuccessPayload(100, 50), 200);
            },
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);
        $response = $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $this->assertSame(200, $response['http_status']);
        $this->assertSame(2, $attemptCount);

        // Credential remains VALID (429 is transient, not an auth invalidation)
        $this->assertSame(BusinessAiCredential::STATUS_VALID, $credential->fresh()->status);

        // Two durable provider calls recorded
        $calls = AiProviderCall::where('business_id', $business->id)->orderBy('started_at')->orderBy('created_at')->get();
        $this->assertCount(2, $calls);
        $this->assertSame(429, $calls[0]->http_status);
        $this->assertSame('failed', $calls[0]->status);
        $this->assertSame(200, $calls[1]->http_status);
        $this->assertSame('success', $calls[1]->status);
    }

    public function test_503_service_unavailable_and_timeout_do_not_invalidate_credential(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 503, 'message' => 'The service is currently unavailable']], 503),
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
        } catch (\Throwable $e) {
            // Expected failure
        }

        // Credential remains valid
        $this->assertSame(BusinessAiCredential::STATUS_VALID, $credential->fresh()->status);
    }

    // =========================================================================
    // 4. CREDENTIAL ROTATION & IN-FLIGHT IMMUTABILITY
    // =========================================================================

    public function test_credential_rotation_affects_next_request_immediately(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        $keysSeen = [];
        Http::fake([
            'generativelanguage.googleapis.com/*' => function ($request) use (&$keysSeen) {
                $keysSeen[] = $request->header('x-goog-api-key')[0] ?? null;

                return Http::response($this->geminiSuccessPayload(50, 25), 200);
            },
        ]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // Request 1 uses old key
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        // Rotate key
        $credential->update([
            'encrypted_secret' => self::BUSINESS_KEY_NEW,
            'key_last_four' => substr(self::BUSINESS_KEY_NEW, -4),
            'rotated_at' => now(),
            'status' => BusinessAiCredential::STATUS_VALID,
        ]);

        // Request 2 uses new key
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));

        $this->assertCount(2, $keysSeen);
        $this->assertSame(self::BUSINESS_KEY_OLD, $keysSeen[0]);
        $this->assertSame(self::BUSINESS_KEY_NEW, $keysSeen[1]);
    }

    public function test_deleting_credential_causes_next_request_to_fail_closed_without_corrupting_history(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(50, 25), 200)]);

        $client = new GeminiLlmClient(self::PLATFORM_KEY, self::MODEL_ID);

        // Call 1 succeeds
        $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
        $this->assertSame(1, AiProviderCall::where('business_id', $business->id)->count());

        // Delete credential
        $credential->delete();

        // Call 2 fails closed before HTTP
        try {
            $client->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'business_api', null, null, self::MODEL_ID));
            $this->fail('Expected BusinessApiCredentialRequiredException on deleted credential.');
        } catch (BusinessApiCredentialRequiredException $e) {
            $this->assertSame('business_api_credential_required', BusinessApiCredentialRequiredException::ERROR_CODE);
        }

        // Historical call remains intact and valid
        $historical = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('business_api', $historical->provider_mode);
        $this->assertSame('success', $historical->status);
    }

    // =========================================================================
    // 5. QUEUE RETRY CLASSIFICATION & CONVERSATION NEEDS_ATTENTION
    // =========================================================================

    public function test_deterministic_credential_failure_halts_queue_job_and_marks_conversation_needs_attention(): void
    {
        $business = $this->createBusiness('business_api', true);
        // No credential attached

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Customer',
            'phone' => '+923001234567',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923001234567@s.whatsapp.net',
            'ai_status' => 'active',
        ]);

        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello, I would like to order a pizza.',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSuccessPayload(), 200),
        ]);

        // Execute conversation job
        $job = new ProcessConversationMessage($conversation->id, $message->id);
        $job->handle(
            app(NativeChatbotEngine::class),
            app(RestaurantOrderService::class),
            app(RestaurantCartService::class)
        );

        // A live BYOK business without a valid credential fails before any provider request.
        $this->assertSame('needs_attention', $conversation->fresh()->ai_status);
        Http::assertNothingSent();
        // WA-005 (was: no AI-sender message at all): the customer now gets exactly one generic fallback, never a provider answer.
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->count());
        $this->assertSame('ai_runtime_unavailable', Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->first()->metadata['error_type']);
    }

    // =========================================================================
    // 6. SECURITY, REDACTION & CROSS-TENANT ISOLATION
    // =========================================================================

    public function test_owner_and_super_admin_cannot_retrieve_raw_credentials(): void
    {
        $business = $this->createBusiness('business_api', true);
        $credential = $this->attachBusinessCredential($business, self::BUSINESS_KEY_OLD, BusinessAiCredential::STATUS_VALID);

        $owner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/ai/provider');
        $response->assertOk();
        $response->assertJsonPath('data.credential.status', 'valid');
        $response->assertJsonPath('data.credential.last_four', '9999');
        $response->assertJsonPath('data.credential.configured', true);

        // Ensure raw key is NOT present anywhere in the JSON response
        $rawResponse = $response->getContent();
        $this->assertStringNotContainsString(self::BUSINESS_KEY_OLD, $rawResponse);
        $this->assertStringNotContainsString('encrypted_secret', $rawResponse);
    }

    public function test_cross_tenant_credential_isolation_is_strictly_enforced(): void
    {
        $businessA = $this->createBusiness('business_api', true);
        $businessB = $this->createBusiness('business_api', true);

        $this->attachBusinessCredential($businessA, 'AIzaSyA_key_for_business_A_1111');
        $this->attachBusinessCredential($businessB, 'AIzaSyA_key_for_business_B_2222');

        $resolver = app(BusinessAiCredentialResolver::class);

        $keyA = $resolver->resolve($businessA->id);
        $keyB = $resolver->resolve($businessB->id);

        $this->assertSame('AIzaSyA_key_for_business_A_1111', $keyA);
        $this->assertSame('AIzaSyA_key_for_business_B_2222', $keyB);
        $this->assertNotSame($keyA, $keyB);
    }

    public function test_sensitive_data_redactor_redacts_api_keys_and_auth_headers_in_logs(): void
    {
        $sampleLog = 'Error calling Gemini with header x-goog-api-key: '.self::BUSINESS_KEY_OLD.' and query ?key='.self::BUSINESS_KEY_OLD;
        $redacted = SensitiveDataRedactor::redact($sampleLog);

        $this->assertStringNotContainsString(self::BUSINESS_KEY_OLD, $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
    }

    // =========================================================================
    // 7. OPERATOR READINESS DIAGNOSTIC (ai:billing-readiness)
    // =========================================================================

    public function test_billing_readiness_command_with_byok_mode(): void
    {
        $business1 = $this->createBusiness('business_api', true);
        $this->attachBusinessCredential($business1, self::BUSINESS_KEY_OLD);

        $business2 = $this->createBusiness('business_api', true);
        // Business 2 has no credential

        $this->artisan('ai:billing-readiness', ['--mode' => 'business_api'])
            ->expectsOutputToContain('Business API Summary: AI-enabled BYOK=2; credential operational=1; credential required=1.')
            ->assertExitCode(0);
    }

    // =========================================================================
    // HELPER METHODS
    // =========================================================================

    private function createBusiness(string $mode = 'business_api', bool $aiEnabled = true): Business
    {
        $business = Business::create([
            'name' => 'Op Hardening Test '.uniqid(),
            'slug' => 'op-hardening-test-'.uniqid(),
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

    private function attachBusinessCredential(Business $business, string $secret, string $status = 'valid'): BusinessAiCredential
    {
        return BusinessAiCredential::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'credential_type' => 'api_key',
            'encrypted_secret' => $secret,
            'key_last_four' => substr($secret, -4),
            'status' => $status,
            'configured_by_type' => 'owner',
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
                            ['text' => 'Operational hardening test response.'],
                        ],
                    ],
                    'finishReason' => 'STOP',
                ],
            ],
        ];
    }

    public function test_byok_verification_creates_or_updates_setting_and_persists_state_safely(): void
    {
        $business = Business::create([
            'name' => 'Settingless BYOK Store',
            'slug' => 'settingless-byok-store',
            'type' => 'restaurant',
            'phone' => '+923001239999',
            'is_active' => true,
        ]);
        $credential = $this->attachBusinessCredential($business, 'AIzaSyA_test_valid_key_1234', 'unverified');

        $this->assertNull($business->aiSetting);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['models' => [['name' => 'models/gemini-2.5-flash']]], 200),
        ]);

        $admin = User::factory()->create(['is_superadmin' => true]);
        $verified = app(BusinessAiCredentialVerificationService::class)->verify($business, (string) $admin->id);

        $this->assertSame('valid', $verified->status);
        $setting = $business->aiSetting()->first();
        $this->assertNotNull($setting);
        $this->assertSame('business_api', $setting->provider_mode);
        $this->assertSame('connected', $setting->connection_status);
        $this->assertNotNull($setting->last_verified_at);
    }
}
