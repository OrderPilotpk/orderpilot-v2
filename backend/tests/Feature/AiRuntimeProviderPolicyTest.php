<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Clients\ModeAwareAiEmbeddingClient;
use App\Domain\AI\Clients\ModeAwareAiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiModel;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiRuntimeProviderPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_managed_runtime_uses_bedrock_for_text_and_retains_gemini_for_transitional_voice(): void
    {
        $business = $this->business();
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'postpaid']);
        $selected = $this->model('gemini-selected', true);
        $approvedDefault = $this->model('gemini-approved-default', true, true);
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'selected_model_id' => $selected->id,
        ]);

        $selection = app(BusinessAiRuntimePolicyResolver::class)->resolve($business);

        $this->assertSame('managed', $selection->providerMode);
        $this->assertSame('bedrock', $selection->runtimeProvider);
        $this->assertSame(config('ai.bedrock.managed_model'), $selection->requestedModel);
        $this->assertSame($selected->provider_model_id, $selection->transitionalVoiceModel);
    }

    public function test_managed_without_selection_resolves_bedrock_text_model(): void
    {
        $business = $this->business();
        $catalogDefault = $this->model('gemini-catalog-default', true, true);

        $selection = app(BusinessAiRuntimePolicyResolver::class)->resolve($business);

        $this->assertSame('managed', $selection->providerMode);
        $this->assertSame('bedrock', $selection->runtimeProvider);
        $this->assertSame(config('ai.bedrock.managed_model'), $selection->requestedModel);
        $this->assertSame('gemini-catalog-default', $selection->transitionalVoiceModel);
    }

    public function test_managed_voice_text_only_follow_up_internal_call_stays_on_gemini(): void
    {
        $mockBedrock = $this->createMock(BedrockLlmClient::class);
        $mockBedrock->expects($this->never())->method('generateContent');

        $mockGemini = $this->createMock(GeminiLlmClient::class);
        $mockGemini->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse(
                text: 'Managed voice follow-up response',
                httpStatus: 200,
                provider: 'gemini',
                model: 'gemini-3.6-flash'
            ));

        $client = new ModeAwareAiLlmClient($mockBedrock, $mockGemini);

        // Turn 2 of a managed voice run: messages array contains ONLY text (no audio part)
        $textOnlyMessages = [
            AiMessage::user([AiMessagePart::text('Follow-up text message without audio part')]),
        ];

        $voiceContext = new AiProviderCallContext(
            businessId: 'test-business-id',
            aiRunId: 'test-run-id',
            conversationId: 'test-conv-id',
            providerMode: BusinessAiSetting::PROVIDER_MODE_MANAGED,
            turnIndex: 2,
            requestedModel: 'apac.amazon.nova-lite-v1:0',
            transitionalVoiceModel: 'gemini-3.6-flash',
            inputModality: 'voice'
        );

        $response = $client->generateContent($textOnlyMessages, [], null, $voiceContext);

        $this->assertSame('gemini', $response->provider);
        $this->assertSame('Managed voice follow-up response', $response->text);
    }

    public function test_managed_voice_uses_platform_credential_path_and_never_business_credential_resolver(): void
    {
        $business = $this->business();
        $mockResolver = $this->createMock(BusinessAiCredentialResolver::class);
        $mockResolver->expects($this->never())->method('resolve');

        $mockCall = new AiProviderCall(['id' => 'call-123']);
        $mockRecorder = $this->createMock(\App\Domain\AI\Metering\GeminiProviderCallRecorder::class);
        $mockRecorder->expects($this->once())
            ->method('prepare')
            ->willReturn($mockCall);
        $mockRecorder->expects($this->once())
            ->method('finalize')
            ->willReturn($mockCall);

        $geminiClient = new GeminiLlmClient(
            apiKey: 'platform-gemini-key',
            model: 'gemini-3.6-flash',
            providerCallRecorder: $mockRecorder,
            credentialResolver: $mockResolver
        );

        $managedVoiceContext = new AiProviderCallContext(
            businessId: $business->id,
            aiRunId: 'run-123',
            conversationId: 'conv-123',
            providerMode: BusinessAiSetting::PROVIDER_MODE_MANAGED,
            turnIndex: 1,
            requestedModel: 'gemini-3.6-flash',
            inputModality: 'voice'
        );

        // Http fake for Gemini API endpoint
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->successPayload(), 200)]);

        $response = $geminiClient->generateContent(
            [AiMessage::user([AiMessagePart::text('Hello')])],
            [],
            null,
            $managedVoiceContext
        );

        $this->assertSame('gemini', $response->provider);
    }

    public function test_byok_text_and_voice_and_embeddings_use_business_credential(): void
    {
        $business = $this->business();
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
        ]);
        BusinessAiCredential::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'credential_type' => 'api_key',
            'encrypted_secret' => 'business-encrypted-key',
            'key_last_four' => 'y123',
            'status' => 'valid',
        ]);

        $mockResolver = $this->createMock(BusinessAiCredentialResolver::class);
        $mockResolver->expects($this->atLeastOnce())
            ->method('resolve')
            ->with($business->id)
            ->willReturn('business-encrypted-key');

        $geminiClient = new GeminiLlmClient(
            apiKey: 'platform-key-must-not-be-used',
            model: 'gemini-3.6-flash',
            credentialResolver: $mockResolver
        );

        $byokContext = new AiProviderCallContext(
            businessId: $business->id,
            providerMode: BusinessAiSetting::PROVIDER_MODE_BUSINESS_API
        );

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            if (str_contains($request->url(), 'embedContent')) {
                return Http::response([
                    'embedding' => ['values' => array_fill(0, 768, 0.01)],
                ], 200);
            }

            return Http::response($this->successPayload(), 200);
        });

        $res = $geminiClient->generateContent([AiMessage::user([AiMessagePart::text('BYOK test')])], [], null, $byokContext);
        $this->assertSame('gemini', $res->provider);

        // BYOK Embeddings
        GeminiEmbeddingClient::enableTestSemanticFallback(true);
        $geminiEmbeddingClient = new GeminiEmbeddingClient(
            apiKey: 'platform-key-must-not-be-used',
            credentialResolver: $mockResolver
        );
        $embeddingRes = $geminiEmbeddingClient->embedResult('BYOK embedding test', $business->id);
        $this->assertSame('gemini', $embeddingRes->provider);
        $this->assertSame(768, $embeddingRes->dimension);
    }

    public function test_voice_placeholder_is_not_treated_as_english(): void
    {
        $resolver = new CustomerLanguageResolver();
        $placeholderText = '🎤 [Voice Note / Audio Message]';

        // Raw resolver resolves text string, but NativeChatbotEngine bypasses it for audio messages
        $business = $this->business();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Voice Customer', 'phone' => '+923001112233']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'handling_mode' => 'ai']);

        $audioMessage = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'audio',
            'content' => $placeholderText,
            'metadata' => [
                'audio_base64' => base64_encode('dummy_audio'),
            ],
        ]);

        $mockClient = $this->createMock(\App\Domain\AI\Contracts\AiLlmClient::class);
        $mockClient->expects($this->once())
            ->method('generateContent')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function ($prompt) {
                    return str_contains($prompt, 'VOICE LANGUAGE DIRECTIVE:');
                }),
                $this->callback(function ($ctx) {
                    return $ctx instanceof AiProviderCallContext && $ctx->inputModality === 'voice';
                })
            )
            ->willReturn(new AiLlmResponse(text: 'Assalam-o-Alaikum! Aap ka order receive ho gaya hai.', httpStatus: 200, provider: 'gemini', model: 'gemini-3.6-flash'));

        $engine = new NativeChatbotEngine(
            new \App\Domain\AI\Runtime\AgentRuntime($mockClient, app(\App\Domain\AI\Tools\AiToolRegistry::class)),
            app(\App\Domain\AI\Profiles\AiProfileResolver::class)
        );

        $response = $engine->respond($conversation, $audioMessage);
        $this->assertTrue($response['success']);
        $this->assertNull($response['target_language']);
    }

    public function test_business_api_mode_requires_business_credential_before_provider_request(): void
    {
        $business = $this->business();
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
        ]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->successPayload(), 200)]);

        $selection = app(BusinessAiRuntimePolicyResolver::class)->resolve($business);
        $this->assertSame('business_api', $selection->providerMode);
        $this->expectException(BusinessApiCredentialRequiredException::class);
        (new GeminiLlmClient('platform-key', $selection->requestedModel))->generateContent([], [], null,
            new AiProviderCallContext($business->id, null, null, $selection->providerMode, null, null, $selection->requestedModel));
    }

    public function test_business_api_with_credential_resolves_and_encrypts_secret(): void
    {
        $business = $this->business();
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
        ]);
        BusinessAiCredential::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'credential_type' => 'api_key',
            'encrypted_secret' => 'business-owned-secret',
            'key_last_four' => 'cret',
            'status' => 'valid',
        ]);

        $selection = app(BusinessAiRuntimePolicyResolver::class)->resolve($business);
        $this->assertSame('business_api', $selection->providerMode);

        $credential = $business->aiCredential()->firstOrFail();
        $this->assertNotSame('business-owned-secret', $credential->getRawOriginal('encrypted_secret'));
        $this->assertArrayNotHasKey('encrypted_secret', $credential->toArray());
    }

    public function test_business_api_runtime_denial_sends_one_fallback_reply_and_records_one_incident(): void
    {
        $business = $this->business();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Runtime Policy Customer', 'phone' => '+923001234567']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hello']);
        Queue::fake([SendWhatsAppMessage::class]);
        $engine = new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                return [
                    'success' => false,
                    'error' => 'Business API credential is required before AI can run.',
                    'error_code' => BusinessApiCredentialRequiredException::ERROR_CODE,
                ];
            }
        };

        (new ProcessConversationMessage($conversation->id, $message->id))->handle($engine);

        // WA-005 (was: no customer reply at all): the customer gets the generic fallback once, the owner gets one incident,
        // and a retry of the same job neither answers nor records again.
        $this->assertSame('needs_attention', $conversation->fresh()->ai_status);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
        $this->assertSame(1, \App\Models\BusinessIncident::where('business_id', $business->id)->count());
        (new ProcessConversationMessage($conversation->id, $message->id))->handle($engine);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
        $this->assertSame(1, (int) \App\Models\BusinessIncident::where('business_id', $business->id)->value('occurrences'));
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    public function test_add_to_cart_handles_non_uuid_item_string_without_throwing_exception(): void
    {
        $business = $this->business();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Non UUID Customer', 'phone' => '+923009998877']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'handling_mode' => 'ai']);

        $tool = app(\App\Domain\AI\Tools\AddToCartTool::class);
        $result = $tool->execute([
            'item_id' => 'Chicken...',
            'quantity' => 1,
        ], [
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'incoming_text' => 'I want Chicken...',
        ]);

        $this->assertFalse($result['success'] ?? true);
        $this->assertNotEmpty($result['error'] ?? null);
    }

    public function test_voice_note_message_media_url_and_path_resolution(): void
    {
        $business = $this->business();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Audio Customer', 'phone' => '+923005554433']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'handling_mode' => 'ai']);
        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'audio',
            'content' => '🎤 [Voice Note / Audio Message]',
            'metadata' => [
                'voice_file_path' => 'whatsapp_voices/test_voice.ogg',
            ],
        ]);

        $formatted = app(\App\Services\ConversationService::class)->formatMessage($message);
        $this->assertNotNull($formatted['mediaUrl']);
        $this->assertStringContainsString("/api/v1/conversations/{$conversation->id}/messages/{$message->id}/media", $formatted['mediaUrl']);
    }

    private function business(): Business
    {
        return Business::create([
            'name' => 'Runtime Policy Business '.uniqid(),
            'slug' => 'runtime-policy-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'plan' => 'Business',
            'ai_enabled' => true,
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
    }

    private function model(string $providerModelId, bool $enabledForBusinesses, bool $isDefault = false): AiModel
    {
        return AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => $providerModelId,
            'display_name' => $providerModelId,
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => $enabledForBusinesses,
            'is_default' => $isDefault,
        ]);
    }

    /** @return array<string, mixed> */
    private function successPayload(): array
    {
        return [
            'modelVersion' => 'gemini-selected-001',
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
            'candidates' => [['content' => ['parts' => [['text' => 'ok']]]]],
        ];
    }
}
