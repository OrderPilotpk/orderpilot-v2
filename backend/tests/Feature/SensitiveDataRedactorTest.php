<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Jobs\ProcessConversationMessage;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Services\SensitiveDataRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SensitiveDataRedactorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test 1: Query parameter keys (key, api_key, token, etc.) are redacted.
     */
    public function test_query_parameter_api_keys_are_redacted(): void
    {
        $input = 'cURL error 28: Operation timed out for https://example.com/generate?key=SECRET123&foo=bar&api_key=SECRET456';
        $redacted = SensitiveDataRedactor::redact($input);

        $this->assertStringContainsString('key=[REDACTED]', $redacted);
        $this->assertStringContainsString('api_key=[REDACTED]', $redacted);
        $this->assertStringContainsString('foo=bar', $redacted);
        $this->assertStringNotContainsString('SECRET123', $redacted);
        $this->assertStringNotContainsString('SECRET456', $redacted);
    }

    /**
     * Test 2: Authorization header and Bearer tokens are redacted.
     */
    public function test_authorization_bearer_tokens_are_redacted(): void
    {
        $input = 'Request failed with headers: Authorization: Bearer abcdef123456 on endpoint /v1beta/chat';
        $redacted = SensitiveDataRedactor::redact($input);

        $this->assertStringNotContainsString('abcdef123456', $redacted);
        $this->assertStringContainsString('Bearer [REDACTED]', $redacted);
        $this->assertStringContainsString('/v1beta/chat', $redacted);
    }

    public function test_google_api_header_is_redacted(): void
    {
        $redacted = SensitiveDataRedactor::redact('x-goog-api-key: header-secret-value');

        $this->assertStringContainsString('x-goog-api-key: [REDACTED]', $redacted);
        $this->assertStringNotContainsString('header-secret-value', $redacted);
    }

    /**
     * Test 3: Simulated Gemini/network exception containing secret URL does not leak into ai_runs or System Alerts.
     */
    public function test_simulated_gemini_exception_does_not_leak_secrets_into_db_and_alerts(): void
    {
        $business = Business::create([
            'id' => (string) Str::uuid(),
            'name' => 'Pizza House',
            'slug' => 'pizza-house',
            'type' => 'restaurant',
            'phone' => '+923001112233',
            'currency' => 'PKR',
            'plan' => 'Pro',
            'ai_enabled' => true,
        ]);

        $customer = Customer::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'name' => 'Ali Khan',
            'phone' => '+923009988776',
        ]);

        $conversation = Conversation::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'ai',
            'ai_status' => 'bot_active',
        ]);

        $incomingMsg = Message::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'msg_in_001',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello menu dikhao',
            'status' => 'received',
        ]);

        $secretApiKey = 'AIzaSyDUMMYSECRETKEY1234567890ABCDEF';
        $rawErrorWithSecret = "cURL error 6: Failed for https://generativelanguage.googleapis.com/chat?key={$secretApiKey}&model=gemini";

        // Mock ChatbotEngine that throws exception containing the raw secret URL
        $mockEngine = new class($rawErrorWithSecret) implements ChatbotEngine
        {
            public function __construct(private string $errorMsg) {}

            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                // Mimic NativeChatbotEngine catch behavior with sanitizer
                $sanitized = SensitiveDataRedactor::redact($this->errorMsg);
                AiRun::create([
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'request_id' => 'req_test_1',
                    'status' => 'failed',
                    'latency_ms' => 150,
                    'error_message' => $sanitized,
                ]);

                return [
                    'success' => false,
                    'error' => $sanitized,
                    'status_code' => null,
                    'raw_body' => null,
                ];
            }
        };

        $this->app->instance(ChatbotEngine::class, $mockEngine);
        $this->app->instance(NativeChatbotEngine::class, $mockEngine);

        $job = new ProcessConversationMessage($conversation->id, $incomingMsg->id);
        $job->handle($mockEngine);

        // 1. Verify ai_runs error_message has no secret
        $aiRun = AiRun::where('conversation_id', $conversation->id)->latest()->first();
        $this->assertNotNull($aiRun);
        $this->assertStringNotContainsString($secretApiKey, $aiRun->error_message);
        $this->assertStringContainsString('key=[REDACTED]', $aiRun->error_message);

        // 2. Verify System Alert message has no secret
        $systemAlert = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', 'system')
            ->first();
        $this->assertNotNull($systemAlert);
        $this->assertStringNotContainsString($secretApiKey, $systemAlert->content);
        $this->assertStringNotContainsString($secretApiKey, (string) json_encode($systemAlert->metadata));
        // The restaurant sees a generic message with no error text at all; the redacted reason goes to the platform owner.
        $this->assertStringNotContainsString('REDACTED', $systemAlert->content);
        $this->assertArrayNotHasKey('raw_error', $systemAlert->metadata ?? []);
        $incident = \App\Models\BusinessIncident::where('business_id', $conversation->business_id)->first();
        $this->assertNotNull($incident);
        $this->assertStringNotContainsString($secretApiKey, (string) $incident->technical_detail);
        $this->assertStringContainsString('key=[REDACTED]', (string) $incident->technical_detail);
    }

    /**
     * Test 4: Normal non-secret error text remains readable and is not destroyed.
     */
    public function test_normal_error_text_remains_readable_and_intact(): void
    {
        $normalError = 'Gemini API request failed with status 503: The model is currently experiencing high demand. Please try again later.';
        $redacted = SensitiveDataRedactor::redact($normalError);

        $this->assertEquals($normalError, $redacted);

        $timeoutError = 'Connection timed out after 30000 milliseconds while connecting to host generativelanguage.googleapis.com';
        $redactedTimeout = SensitiveDataRedactor::redact($timeoutError);

        $this->assertEquals($timeoutError, $redactedTimeout);
    }
}
