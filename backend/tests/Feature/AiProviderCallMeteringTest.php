<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderCallMeteringTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_call_records_provider_usage_and_safe_metadata(): void
    {
        $business = $this->business();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'responseId' => 'resp_123',
                'modelVersion' => 'gemini-3.1-flash-lite-001',
                'usageMetadata' => [
                    'promptTokenCount' => 11,
                    'candidatesTokenCount' => 7,
                    'thoughtsTokenCount' => 3,
                    'cachedContentTokenCount' => 2,
                    'toolUsePromptTokenCount' => 1,
                    'totalTokenCount' => 24,
                ],
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => 'Hello']]],
                ]],
            ], 200),
        ]);

        $result = (new GeminiLlmClient('test-key', 'gemini-3.1-flash-lite'))
            ->generateContent([], [], null, new AiProviderCallContext($business->id, null, null, 'managed', 2));

        $call = AiProviderCall::query()->firstOrFail();
        $this->assertSame('Hello', $result['text']);
        $this->assertSame('success', $call->status);
        $this->assertSame('managed', $call->provider_mode);
        $this->assertSame('gemini-3.1-flash-lite', $call->requested_model);
        $this->assertSame('gemini-3.1-flash-lite-001', $call->actual_model);
        $this->assertSame('resp_123', $call->response_id);
        $this->assertSame(2, $call->turn_index);
        $this->assertSame(1, $call->attempt_index);
        $this->assertSame(11, $call->input_tokens);
        $this->assertSame(7, $call->output_tokens);
        $this->assertSame(3, $call->thinking_tokens);
        $this->assertSame(2, $call->cached_input_tokens);
        $this->assertSame(1, $call->tool_use_prompt_tokens);
        $this->assertSame(24, $call->total_tokens);
        $this->assertNull($call->audio_input_tokens);
        $this->assertSame('STOP', $call->raw_response_metadata['finish_reason']);
        $this->assertStringNotContainsString('test-key', json_encode($call->toArray()));
        $this->assertNotNull($call->started_at);
        $this->assertNotNull($call->completed_at);
    }

    public function test_voice_and_hybrid_modality_details_are_captured_without_rewriting_prompt_total(): void
    {
        $business = $this->business();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'usageMetadata' => [
                'promptTokenCount' => 4000,
                'candidatesTokenCount' => 100,
                'totalTokenCount' => 4100,
                'promptTokensDetails' => [
                    ['modality' => 'TEXT', 'tokenCount' => 500],
                    ['modality' => 'AUDIO', 'tokenCount' => 3500],
                ],
                'candidatesTokensDetails' => [
                    ['modality' => 'TEXT', 'tokenCount' => 80],
                    ['modality' => 'AUDIO', 'tokenCount' => 20],
                ],
            ],
            'candidates' => [['content' => ['parts' => [['text' => 'hybrid']]]]],
        ], 200)]);

        (new GeminiLlmClient('modality-secret', 'gemini-test'))
            ->generateContent([], [], null, new AiProviderCallContext($business->id));

        $call = AiProviderCall::query()->firstOrFail();
        $this->assertSame(4000, $call->input_tokens);
        $this->assertSame(3500, $call->audio_input_tokens);
        $this->assertSame(20, $call->audio_output_tokens);
        $this->assertSame(3500, $call->raw_usage_metadata['promptTokensDetails'][1]['tokenCount']);
        $this->assertStringNotContainsString('modality-secret', json_encode($call->toArray()));
    }

    public function test_generate_content_uses_header_auth_and_not_query_string(): void
    {
        $business = $this->business();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'usageMetadata' => ['totalTokenCount' => 1],
            'candidates' => [['content' => ['parts' => [['text' => 'ok']]]]],
        ], 200)]);

        (new GeminiLlmClient('header-only-secret', 'gemini-test'))
            ->generateContent([], [], null, new AiProviderCallContext($business->id));

        Http::assertSent(function ($request): bool {
            return ! str_contains($request->url(), '?key=')
                && $request->header('x-goog-api-key') === ['header-only-secret'];
        });
    }

    public function test_vector_search_uses_header_auth_and_not_query_string(): void
    {
        putenv('GEMINI_API_KEY=vector-header-secret');
        try {
            config([
                'services.gemini.api_key' => 'vector-header-secret',
                'ai.gemini.api_key' => 'vector-header-secret',
            ]);
            Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
                'embedding' => ['values' => array_fill(0, 768, 0.1)],
                'usageMetadata' => ['promptTokenCount' => 1],
            ], 200)]);

            $result = app(GeminiEmbeddingClient::class)->embedResult('vector test');

            $this->assertSame('gemini', $result['provider']);
            Http::assertSent(function ($request): bool {
                return ! str_contains($request->url(), '?key=')
                    && $request->header('x-goog-api-key') === ['vector-header-secret'];
            });
        } finally {
            putenv('GEMINI_API_KEY');
        }
    }

    public function test_failed_attempt_has_no_fake_usage_and_fallback_creates_two_rows(): void
    {
        $business = $this->business();
        Http::fakeSequence()
            ->push(['error' => ['status' => 'NOT_FOUND', 'message' => 'model unavailable']], 404)
            ->push([
                'responseId' => 'resp_fallback',
                'modelVersion' => 'gemini-3.5-flash-lite-001',
                'usageMetadata' => ['promptTokenCount' => 4, 'candidatesTokenCount' => 2, 'totalTokenCount' => 6],
                'candidates' => [['content' => ['parts' => [['text' => 'Fallback']]]]],
            ], 200);

        (new GeminiLlmClient('secret-key', 'gemini-3.1-flash-lite'))
            ->generateContent([], [], null, new AiProviderCallContext($business->id));

        $calls = AiProviderCall::query()->orderBy('attempt_index')->get();
        $this->assertCount(2, $calls);
        $this->assertSame('failed', $calls[0]->status);
        $this->assertSame('gemini-3.1-flash-lite', $calls[0]->requested_model);
        $this->assertNull($calls[0]->input_tokens);
        $this->assertNull($calls[0]->total_tokens);
        $this->assertSame('NOT_FOUND', $calls[0]->provider_error_code);
        $this->assertSame('success', $calls[1]->status);
        $this->assertSame('gemini-3.5-flash-lite', $calls[1]->requested_model);
        $this->assertSame(6, $calls[1]->total_tokens);
        $this->assertStringNotContainsString('secret-key', json_encode($calls->toArray()));
    }

    public function test_ai_run_and_conversation_attribution_are_persisted_when_context_is_provided(): void
    {
        $business = $this->business();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Metering Customer', 'phone' => '+923001234567']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $conversationId = (string) $conversation->id;
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hello']);
        $run = AiRun::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'message_id' => $message->id, 'status' => 'running']);
        $runId = (string) $run->id;
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'usageMetadata' => ['totalTokenCount' => 1],
            'candidates' => [['content' => ['parts' => [['text' => 'ok']]]]],
        ], 200)]);

        (new GeminiLlmClient('key', 'gemini-test'))->generateContent(
            [], [], null, new AiProviderCallContext($business->id, $runId, $conversationId, null, 1)
        );

        $call = AiProviderCall::query()->firstOrFail();
        $this->assertSame($business->id, $call->business_id);
        $this->assertSame($runId, $call->ai_run_id);
        $this->assertSame($conversationId, $call->conversation_id);
    }

    private function business(): Business
    {
        $business = Business::create([
            'name' => 'Metering Test Business',
            'slug' => 'metering-test-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
        ]);
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'postpaid']);

        return $business;
    }
}
