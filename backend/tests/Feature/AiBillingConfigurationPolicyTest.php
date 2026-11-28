<?php

namespace Tests\Feature;

use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiSetting;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiBillingConfigurationPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_managed_billing_configuration_is_denied_before_any_reservation_or_accounting(): void
    {
        $business = $this->business(['ai_enabled' => true]);

        $result = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($business->id), 'gemini-test');

        $this->assertFalse($result->authorized);
        $this->assertSame('billing_configuration_required', $result->reason);
        $this->assertNull($result->reservationId);
        $this->assertSame(0, AiSpendReservation::query()->count());
        $this->assertSame('0.000000000000', app(BusinessAiBillingAccountService::class)->snapshot($business->id)['consumed']);
        $this->assertSame('0.000000000000', app(BusinessAiBillingAccountService::class)->snapshot($business->id)['current_accrued_charges']);
        $this->assertTrue((bool) $business->fresh()->ai_enabled);
    }

    public function test_missing_configuration_does_not_block_managed_gemini_or_durable_provider_attempt_creation(): void
    {
        $business = $this->business(['ai_enabled' => true]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
            'candidates' => [['content' => ['parts' => [['text' => 'managed reply']]]]],
        ], 200)]);

        $result = (new GeminiLlmClient('managed-test-key', 'gemini-test'))
            ->generateContent([], [], null, new AiProviderCallContext($business->id));

        $this->assertSame('managed reply', $result['text']);
        $this->assertSame(0, AiSpendReservation::query()->count());
        $this->assertSame(1, AiProviderCall::query()->count());
    }

    public function test_configured_prepaid_zero_balance_uses_existing_insufficient_budget_policy(): void
    {
        $business = $this->readyBusiness('prepaid');

        $result = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($business->id), 'gemini-test');

        $this->assertFalse($result->authorized);
        $this->assertSame('insufficient_available_budget', $result->reason);
    }

    public function test_configured_finite_and_unlimited_postpaid_remain_valid_existing_policies(): void
    {
        $finite = $this->readyBusiness('postpaid', 10000);
        $finiteResult = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($finite->id), 'gemini-test');
        $this->assertTrue($finiteResult->authorized);
        $this->assertNotNull($finiteResult->reservationId);

        $unlimited = $this->business();
        BusinessAiBillingSetting::create(['business_id' => $unlimited->id, 'billing_type' => 'postpaid', 'hard_stop_enabled' => true]);
        $unlimitedResult = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($unlimited->id), 'gemini-test');
        $this->assertTrue($unlimitedResult->authorized);
        $this->assertSame('authorized', $unlimitedResult->reason);
        $this->assertSame('0.000000000000', $unlimitedResult->reservedAmount);
    }

    public function test_business_api_mode_remains_business_api_at_runtime(): void
    {
        $business = $this->business(['ai_enabled' => true]);
        BusinessAiSetting::create(['business_id' => $business->id, 'provider_mode' => 'business_api']);

        $selection = app(BusinessAiRuntimePolicyResolver::class)->resolve($business);

        $this->assertSame(BusinessAiSetting::PROVIDER_MODE_BUSINESS_API, $selection->providerMode);
    }

    public function test_configuration_denial_marks_attention_and_sends_one_fallback_reply_with_one_incident(): void
    {
        $business = $this->business(['ai_enabled' => true, 'plan' => 'Business']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Billing Policy Customer', 'phone' => '+923008888888']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hello']);
        Queue::fake([SendWhatsAppMessage::class]);
        $engine = new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                return ['success' => false, 'error' => 'AI billing configuration is required before managed AI can run.', 'error_code' => 'billing_configuration_required'];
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

    public function test_legacy_ai_customer_billing_configuration_is_read_only_and_retired(): void
    {
        $business = $this->business(['ai_enabled' => true]);
        $owner = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/ai/usage')->assertOk()
            ->assertJsonPath('data.billing.billing_configuration_status', 'required')
            ->assertJsonPath('data.billing.billing_configured', false);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/ai/billing', ['billing_type' => 'prepaid'])
            ->assertNotFound();

        $this->actingAs($admin)->patchJson("/api/v1/superadmin/businesses/{$business->id}/ai/billing", [
            'billing_type' => 'postpaid', 'postpaid_spend_limit' => '100.00', 'hard_stop_enabled' => true,
            'alert_thresholds' => [80, 100], 'managed_fee_mode' => 'global', 'managed_fee_percent' => null,
            'billing_cycle_anchor' => 1,
        ])->assertStatus(410)->assertJsonPath('error.code', 'FEATURE_RETIRED');

        $this->assertNull($business->aiBillingSetting()->first());
    }

    public function test_billing_readiness_command_lists_only_ai_enabled_managed_businesses_without_valid_configuration(): void
    {
        $missing = $this->business(['ai_enabled' => true, 'name' => 'Missing Billing']);
        $configured = $this->business(['ai_enabled' => true, 'name' => 'Configured Billing']);
        BusinessAiBillingSetting::create(['business_id' => $configured->id, 'billing_type' => 'postpaid']);
        $businessApi = $this->business(['ai_enabled' => true, 'name' => 'Business API']);
        BusinessAiSetting::create(['business_id' => $businessApi->id, 'provider_mode' => 'business_api']);

        Artisan::call('ai:billing-readiness');

        $output = Artisan::output();
        $this->assertStringContainsString($missing->id, $output);
        $this->assertStringNotContainsString($configured->id, $output);
        $this->assertStringNotContainsString($businessApi->id, $output);
    }

    private function business(array $attributes = []): Business
    {
        return Business::create(array_merge([
            'name' => 'Billing Policy '.uniqid(), 'slug' => 'billing-policy-'.uniqid(), 'type' => 'restaurant',
            'phone' => '+923001234567', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
        ], $attributes));
    }

    private function readyBusiness(string $type, ?int $limit = null): Business
    {
        $business = $this->business();
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => $type, 'postpaid_spend_limit_minor' => $limit, 'hard_stop_enabled' => true]);
        FxRateSnapshot::create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280.000000000000', 'effective_from' => now()->subMinute()]);
        $model = AiModel::query()->firstOrCreate(['provider' => 'gemini', 'provider_model_id' => 'gemini-test'], ['display_name' => 'Gemini Test', 'status' => 'active']);
        AiModelPricingVersion::query()->firstOrCreate(['ai_model_id' => $model->id, 'version' => 'test'], ['currency' => 'USD', 'effective_from' => now()->subMinute(), 'status' => 'active', 'pricing_data' => ['input_text_per_million' => '1', 'output_per_million' => '1']]);

        return $business;
    }
}
