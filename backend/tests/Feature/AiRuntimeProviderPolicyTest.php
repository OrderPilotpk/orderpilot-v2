<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Runtime\BusinessApiRuntimeNotEnabledException;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiModel;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiSetting;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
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

    public function test_business_api_runtime_denial_does_not_send_a_legacy_or_fallback_ai_reply(): void
    {
        $business = $this->business();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Runtime Policy Customer', 'phone' => '+923001234567']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hello']);
        Queue::fake([SendWhatsAppMessage::class]);
        $engine = new class implements ChatbotEngine {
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

        $this->assertSame('needs_attention', $conversation->fresh()->ai_status);
        $this->assertSame(0, Message::query()->where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
        Queue::assertNotPushed(SendWhatsAppMessage::class);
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
