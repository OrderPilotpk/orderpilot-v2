<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\BedrockProviderCallRecorder;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\AiResponseQualityGuard;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Domain\AI\Tools\AiToolInterface;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiOutputQualityGateTest extends TestCase
{
    use RefreshDatabase;

    private CustomerLanguageResolver $languageResolver;
    private AiResponseQualityGuard $qualityGuard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->languageResolver = new CustomerLanguageResolver();
        $this->qualityGuard = new AiResponseQualityGuard();
    }

    private function createBedrockClientMock()
    {
        return $this->getMockBuilder(\Aws\BedrockRuntime\BedrockRuntimeClient::class)
            ->disableOriginalConstructor()
            ->addMethods(['converse'])
            ->getMock();
    }

    /** A. English target rejects Roman Urdu output and successfully repairs to English */
    public function test_english_target_rejects_roman_urdu_and_repairs_to_english(): void
    {
        $input = "Do you deliver to Qasimabad?";
        $resolvedLang = $this->languageResolver->resolve($input);
        $this->assertEquals('english', $resolvedLang);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertEquals('Yes, we deliver to Qasimabad.', $result['reply']);
        $this->assertTrue($result['quality_repair_attempted']);
        $this->assertTrue($result['quality_repair_succeeded']);
        $this->assertFalse($result['handoff_required']);
        $this->assertNull($result['quality_failure_reason']);
    }

    /** B. Roman Urdu valid response passes without repair */
    public function test_roman_urdu_valid_response_passes_without_repair(): void
    {
        $input = "Kya aap Qasimabad mein delivery karte hain?";
        $resolvedLang = $this->languageResolver->resolve($input);
        $this->assertEquals('roman_urdu', $resolvedLang);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertEquals('Ji bilkul, hum Qasimabad mein delivery karte hain.', $result['reply']);
        $this->assertFalse($result['quality_repair_attempted']);
        $this->assertFalse($result['quality_repair_succeeded']);
        $this->assertFalse($result['handoff_required']);
    }

    /** C. Urdu valid response passes without repair */
    public function test_urdu_valid_response_passes_without_repair(): void
    {
        $input = "کیا آپ قاسم آباد میں ڈیلیوری کرتے ہیں؟";
        $resolvedLang = $this->languageResolver->resolve($input, ['urdu' => true]);
        $this->assertEquals('urdu', $resolvedLang);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse('جی بالکل، ہم قاسم آباد میں ڈیلیوری کرتے ہیں۔', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertEquals('جی بالکل، ہم قاسم آباد میں ڈیلیوری کرتے ہیں۔', $result['reply']);
        $this->assertFalse($result['quality_repair_attempted']);
        $this->assertFalse($result['handoff_required']);
    }

    /** D. Sindhi leading question echo is removed */
    public function test_sindhi_leading_question_echo_is_removed(): void
    {
        $input = "توهان جي ٽائيمنگ ڇا آهي؟";
        $resolvedLang = $this->languageResolver->resolve($input);
        $this->assertEquals('sindhi', $resolvedLang);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $echoedResponse = "توهان جي ٽائيمنگ ڇا آهي؟ اسان روزانو صبح 11:00 کان رات 01:00 تائين کليل آهيون.";
        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse($echoedResponse, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertTrue($result['question_echo_removed']);
        $this->assertEquals('اسان روزانو صبح 11:00 کان رات 01:00 تائين کليل آهيون.', $result['reply']);
        $this->assertFalse($result['quality_repair_attempted']);
    }

    /** E. False-positive protection preserves legitimate content */
    public function test_echo_false_positive_protection_preserves_legitimate_content(): void
    {
        $input = "Menu";
        $resolvedLang = $this->languageResolver->resolve($input);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $validResponse = "Menu: We have Burgers, Karahi, and Drinks available.";
        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse($validResponse, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertFalse($result['question_echo_removed']);
        $this->assertEquals($validResponse, $result['reply']);
    }

    /** F. Full-answer-only echo triggers fail-safe fallback and handoff */
    public function test_full_answer_only_echo_triggers_fail_safe(): void
    {
        $input = "توهان جي ٽائيمنگ ڇا آهي؟";
        $resolvedLang = $this->languageResolver->resolve($input);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse($input, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse($input, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertNotEmpty($result['reply']);
        $this->assertStringContainsString('مهرباني', $result['reply']);
        $this->assertTrue($result['handoff_required']);
        $this->assertTrue($result['quality_repair_attempted']);
        $this->assertFalse($result['quality_repair_succeeded']);
        $this->assertEquals('empty_after_echo_removal', $result['quality_failure_reason']);
    }

    /** G. Reasoning sanitizer <thinking> remains active */
    public function test_thinking_reasoning_sanitizer_remains_active(): void
    {
        $input = "What time do you open?";
        $resolvedLang = $this->languageResolver->resolve($input);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $rawOutput = "<thinking>Analyzing store hours... We open at 11 AM.</thinking> We open at 11:00 AM daily.";

        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse($rawOutput, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertStringNotContainsString('<thinking>', $result['reply']);
        $this->assertStringNotContainsString('Analyzing store hours', $result['reply']);
        $this->assertEquals('We open at 11:00 AM daily.', $result['reply']);
    }

    /** H. Bedrock managed repair remains Bedrock-only */
    public function test_bedrock_repair_remains_bedrock_only(): void
    {
        $input = "Do you deliver to Qasimabad?";

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english'],
            [],
            null
        );

        $this->assertEquals('bedrock', $result['provider']);
        $this->assertEquals('apac.amazon.nova-lite-v1:0', $result['model']);
    }

    /** I. BYOK Gemini repair remains Gemini-only */
    public function test_gemini_repair_remains_gemini_only(): void
    {
        $input = "Do you deliver to Qasimabad?";

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('gemini-2.5-flash');

        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'gemini', 'gemini-2.5-flash', null, 200),
                new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'gemini', 'gemini-2.5-flash', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english'],
            [],
            null
        );

        $this->assertEquals('gemini', $result['provider']);
        $this->assertEquals('gemini-2.5-flash', $result['model']);
    }

    /** J. No cross-provider fallback during repair */
    public function test_no_cross_provider_fallback_during_repair(): void
    {
        $input = "Do you deliver to Qasimabad?";

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $callCount = 0;
        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnCallback(function ($messages, $tools, $instruction, $context) use (&$callCount) {
                $callCount++;
                if ($callCount === 2) {
                    $this->assertStringContainsString('ENGLISH', $instruction);
                    return new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200);
                }
                return new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200);
            });

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english'],
            [],
            null
        );

        $this->assertEquals('bedrock', $result['provider']);
        $this->assertTrue($result['quality_repair_succeeded']);
    }

    /** K. Provider metering: original & repair provider calls finalized with HTTP 200 */
    public function test_provider_metering_finalized_for_original_and_repair_turns(): void
    {
        $input = "Do you deliver to Qasimabad?";

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $meteringContext = $this->createMock(AiProviderCallContext::class);
        $meteringContext->expects($this->exactly(2))
            ->method('forTurn')
            ->willReturnOnConsecutiveCalls($meteringContext, $meteringContext);

        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english'],
            [],
            $meteringContext
        );

        $this->assertEquals(200, $result['http_status']);
        $this->assertTrue($result['quality_repair_succeeded']);
    }

    /** BLOCKER 1: Create_Order mutation success retains authoritative response when presentation repair fails */
    public function test_create_order_mutation_success_retains_authoritative_response_when_repair_fails(): void
    {
        $input = "Place my order";

        $mutationTool = $this->createMock(AiToolInterface::class);
        $mutationTool->method('getName')->willReturn('Create_Order');
        $mutationTool->method('execute')->willReturn([
            'success' => true,
            'order_number' => '1001',
            'subtotal' => 1200,
            'delivery_fee' => 150,
            'total' => 1350,
            'status' => 'new',
        ]);

        $toolRegistry = new AiToolRegistry();
        $toolRegistry->register($mutationTool);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->exactly(3))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse(
                    null,
                    [new AiToolCallDTO('Create_Order', [], 'call_order_1')],
                    null,
                    'bedrock',
                    'apac.amazon.nova-lite-v1:0',
                    null,
                    200
                ),
                new AiLlmResponse('Ji bilkul, hum order receive kar chukay hain. Order #1001 Total 1350 PKR. Shukriya!', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Ji bilkul, order receive ho gaya hai.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard, $this->languageResolver);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english', 'business_id' => 'b123'],
            ['Create_Order'],
            null
        );

        $this->assertStringContainsString('Order #1001', $result['reply']);
        $this->assertStringContainsString('1350 PKR', $result['reply']);
        $this->assertStringNotContainsString('Thank you for your message', $result['reply']);
        $this->assertEquals('authoritative_mutation_reply_preserved', $result['quality_failure_reason']);
        $this->assertFalse($result['handoff_required']);
        $this->assertTrue($result['quality_degraded']);
        $this->assertTrue($result['quality_repair_attempted']);
        $this->assertFalse($result['quality_repair_succeeded']);
    }

    /** BLOCKER 1: Add_To_Cart mutation success retains authoritative response when presentation repair fails */
    public function test_add_to_cart_mutation_success_retains_authoritative_response_when_repair_fails(): void
    {
        $input = "Add Zinger Burger to cart";

        $mutationTool = $this->createMock(AiToolInterface::class);
        $mutationTool->method('getName')->willReturn('Add_To_Cart');
        $mutationTool->method('execute')->willReturn([
            'success' => true,
            'added_item' => ['name' => 'Zinger Burger'],
            'total' => 650,
        ]);

        $toolRegistry = new AiToolRegistry();
        $toolRegistry->register($mutationTool);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->exactly(3))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse(
                    null,
                    [new AiToolCallDTO('Add_To_Cart', ['item_id' => '1'], 'call_cart_1')],
                    null,
                    'bedrock',
                    'apac.amazon.nova-lite-v1:0',
                    null,
                    200
                ),
                new AiLlmResponse('Item Zinger Burger note kar liya hai. Total 650 PKR.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Item cart mein add ho gaya hai.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard, $this->languageResolver);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english', 'business_id' => 'b123'],
            ['Add_To_Cart'],
            null
        );

        $this->assertStringContainsString('Zinger Burger', $result['reply']);
        $this->assertStringContainsString('650 PKR', $result['reply']);
        $this->assertStringNotContainsString('Thank you for your message', $result['reply']);
        $this->assertEquals('authoritative_mutation_reply_preserved', $result['quality_failure_reason']);
        $this->assertFalse($result['handoff_required']);
        $this->assertTrue($result['quality_degraded']);
    }

    /** BLOCKER 2 & 7: ProcessConversationMessage persists quality metadata including quality_degraded in outbound Message metadata */
    public function test_process_conversation_message_persists_quality_metadata_in_outbound_message(): void
    {
        $this->bindDeterministicGeminiRuntimeForNonProviderTest();
        Artisan::call('ai:sync-pricing-catalog');

        $business = Business::create([
            'name' => 'Observability Biz',
            'slug' => 'obs-biz-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Business',
            'phone' => '+923001112233',
            'currency' => 'PKR',
            'is_active' => true,
            'capabilities' => ['inbox', 'ai_bot', 'menu', 'orders', 'customers', 'knowledge', 'analytics', 'whatsapp_gateway'],
            'metadata' => [
                'ai_active' => true,
                'ai_languages' => ['english' => true, 'romanUrdu' => true, 'sindhi' => true],
            ],
        ]);

        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'prepaid',
            'hard_stop_enabled' => false,
            'managed_fee_mode' => 'global',
        ]);

        \App\Models\BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'connection_status' => 'connected',
        ]);

        \App\Models\BusinessAiCredential::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'encrypted_secret' => 'test-key',
            'status' => 'active',
        ]);

        BusinessAiBudgetEntry::create([
            'business_id' => $business->id,
            'entry_type' => 'top_up',
            'amount_minor' => 10000000,
            'currency' => 'PKR',
            'reference' => 'topup_' . uniqid(),
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Customer',
            'phone' => '+923001112233',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Do you deliver to Qasimabad?',
        ]);

        $responseFixture = Http::response([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'Yes, we deliver to Qasimabad.'],
                        ],
                    ],
                    'finishReason' => 'STOP',
                ],
            ],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
        ], 200);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => $responseFixture,
            'generativelanguage.googleapis.com/*' => $responseFixture,
        ]);

        $job = new ProcessConversationMessage($conversation->id, $message->id);
        $job->handle(app(\App\Domain\AI\Contracts\ChatbotEngine::class));

        $outboundMessage = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->latest('id')
            ->firstOrFail();

        $meta = $outboundMessage->metadata;

        $this->assertArrayHasKey('target_language', $meta);
        $this->assertArrayHasKey('question_echo_removed', $meta);
        $this->assertArrayHasKey('quality_repair_attempted', $meta);
        $this->assertArrayHasKey('quality_repair_succeeded', $meta);
        $this->assertArrayHasKey('quality_failure_reason', $meta);
        $this->assertArrayHasKey('quality_degraded', $meta);
        $this->assertEquals('english', $meta['target_language']);
        $this->assertFalse($meta['question_echo_removed']);
        $this->assertFalse($meta['quality_repair_attempted']);
        $this->assertFalse($meta['quality_degraded']);
    }

    /** BLOCKER 1 & 3: CustomerLanguageResolver legacy and new ai_languages policy */
    public function test_legacy_and_new_ai_languages_config_policy(): void
    {
        $inputSindhi = "ڇا توهان وٽ هي سروسز موجود آهن؟";

        // Legacy 3-key payload (sindhi absent) -> defaults to Sindhi enabled by platform legacy policy
        $resolvedLegacy = $this->languageResolver->resolve($inputSindhi, ['english' => true, 'romanUrdu' => true, 'urdu' => false]);
        $this->assertEquals('sindhi', $resolvedLegacy, "Legacy 3-key schema without sindhi key must treat Sindhi as permitted by default.");

        // New 4-key payload with Sindhi explicitly enabled
        $resolvedSindhiEnabled = $this->languageResolver->resolve($inputSindhi, ['english' => true, 'romanUrdu' => true, 'sindhi' => true]);
        $this->assertEquals('sindhi', $resolvedSindhiEnabled);

        // New 4-key payload with Sindhi explicitly disabled -> falls back to enabled language (English / Roman Urdu)
        $resolvedSindhiDisabled = $this->languageResolver->resolve($inputSindhi, ['english' => true, 'romanUrdu' => false, 'sindhi' => false]);
        $this->assertEquals('english', $resolvedSindhiDisabled, "Explicitly disabled Sindhi must fall back to permitted language.");
    }

    /** BLOCKER 2: WorkspaceController rejects invalid all-disabled language configuration */
    public function test_workspace_controller_rejects_all_disabled_languages(): void
    {
        $business = Business::create([
            'name' => 'Validation Biz',
            'slug' => 'val-biz-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Business',
            'phone' => '+923001112255',
            'currency' => 'PKR',
            'is_active' => true,
        ]);

        $user = \App\Models\User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($user);
        \App\Domain\MultiTenancy\CurrentBusinessResolver::set($business);

        $headers = ['X-Business-Id' => (string) $business->id];

        // Send all false -> must return HTTP 422
        $response = $this->patchJson('/api/v1/workspace', [
            'ai_languages' => [
                'english' => false,
                'urdu' => false,
                'romanUrdu' => false,
                'sindhi' => false,
            ],
        ], $headers);

        $response->assertStatus(422);
        $response->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Send unknown key -> must return HTTP 422
        $responseUnknown = $this->patchJson('/api/v1/workspace', [
            'ai_languages' => [
                'english' => true,
                'french' => true,
            ],
        ], $headers);

        $responseUnknown->assertStatus(422);
    }

    /** BLOCKER 4: Language validation word boundary safety ("Shanghai." passes English validation) */
    public function test_english_validation_does_not_reject_shanghai(): void
    {
        $text = "Shanghai is a wonderful city with great restaurants.";
        $isValid = $this->qualityGuard->validateLanguage($text, CustomerLanguageResolver::LANG_ENGLISH);
        $this->assertTrue($isValid, "English validation must not reject Shanghai due to substring 'hai.'");
    }

    /** BLOCKER 4: Roman Urdu validation rejects pure English sentences */
    public function test_roman_urdu_validation_rejects_pure_english_sentence(): void
    {
        $pureEnglishText1 = "Please visit tomorrow at 5 PM.";
        $this->assertFalse($this->qualityGuard->validateLanguage($pureEnglishText1, CustomerLanguageResolver::LANG_ROMAN_URDU));

        $pureEnglishText2 = "Our office opens tomorrow morning.";
        $this->assertFalse($this->qualityGuard->validateLanguage($pureEnglishText2, CustomerLanguageResolver::LANG_ROMAN_URDU));

        $pureEnglishText3 = "Your appointment has been scheduled.";
        $this->assertFalse($this->qualityGuard->validateLanguage($pureEnglishText3, CustomerLanguageResolver::LANG_ROMAN_URDU));

        $pureEnglishText4 = "Thank you for contacting our team.";
        $this->assertFalse($this->qualityGuard->validateLanguage($pureEnglishText4, CustomerLanguageResolver::LANG_ROMAN_URDU));

        // Valid Roman Urdu sentences MUST pass
        $validRU1 = "Aap kal 5 baje aa sakte hain.";
        $this->assertTrue($this->qualityGuard->validateLanguage($validRU1, CustomerLanguageResolver::LANG_ROMAN_URDU));

        $validRU2 = "Ji, appointment kal available hai.";
        $this->assertTrue($this->qualityGuard->validateLanguage($validRU2, CustomerLanguageResolver::LANG_ROMAN_URDU));

        $validRU3 = "Humari team aapki madad kar sakti hai.";
        $this->assertTrue($this->qualityGuard->validateLanguage($validRU3, CustomerLanguageResolver::LANG_ROMAN_URDU));

        // Proper nouns / numbers MUST NOT falsely fail
        $this->assertTrue($this->qualityGuard->validateLanguage("Dr Ahmed", CustomerLanguageResolver::LANG_ROMAN_URDU));
        $this->assertTrue($this->qualityGuard->validateLanguage("Hair Studio", CustomerLanguageResolver::LANG_ROMAN_URDU));
        $this->assertTrue($this->qualityGuard->validateLanguage("PKR 500", CustomerLanguageResolver::LANG_ROMAN_URDU));
        $this->assertTrue($this->qualityGuard->validateLanguage("Qasimabad", CustomerLanguageResolver::LANG_ROMAN_URDU));
    }

    /** BLOCKER 5: Single ambiguous loanwords resolve deterministically without false Roman Urdu bias */
    public function test_ambiguous_shared_words_resolution(): void
    {
        $this->assertEquals('english', $this->languageResolver->resolve('appointment?'));
        $this->assertEquals('english', $this->languageResolver->resolve('booking?'));
        $this->assertEquals('english', $this->languageResolver->resolve('timing?'));
        $this->assertEquals('english', $this->languageResolver->resolve('consultation?'));
    }

    /** BLOCKER 6: Echo guard hardening scenarios */
    public function test_echo_guard_hardening_scenarios(): void
    {
        // 1. Quoted echo removal
        $resQuoted = $this->qualityGuard->removeQuestionEcho('"What are your delivery charges?" Yes, we deliver for 150 PKR.', 'What are your delivery charges?');
        $this->assertTrue($resQuoted['echo_removed']);
        $this->assertEquals('Yes, we deliver for 150 PKR.', $resQuoted['clean_text']);

        // 2. Echo followed by newline
        $resNewline = $this->qualityGuard->removeQuestionEcho("What is your menu?\nHere is our menu catalog.", 'What is your menu?');
        $this->assertTrue($resNewline['echo_removed']);
        $this->assertEquals('Here is our menu catalog.', $resNewline['clean_text']);

        // 3. Harmless punctuation differences
        $resPunct = $this->qualityGuard->removeQuestionEcho("What are your hours! We are open 9 to 5.", "What are your hours?");
        $this->assertTrue($resPunct['echo_removed']);
        $this->assertEquals('We are open 9 to 5.', $resPunct['clean_text']);

        // 4. Middle-of-answer mention MUST NOT be removed
        $resMiddle = $this->qualityGuard->removeQuestionEcho("Regarding your query about delivery to Qasimabad, yes we deliver there.", "delivery to Qasimabad");
        $this->assertFalse($resMiddle['echo_removed']);
        $this->assertEquals("Regarding your query about delivery to Qasimabad, yes we deliver there.", $resMiddle['clean_text']);

        // 5. Short greeting MUST NOT be stripped
        $resGreeting = $this->qualityGuard->removeQuestionEcho("Hello! How can I help you?", "Hello");
        $this->assertFalse($resGreeting['echo_removed']);
    }

    /** BLOCKER 5: Domain-neutral cross-category language detection (Salon, Clinic, Agency, Ecommerce) */
    public function test_cross_domain_language_resolution_without_restaurant_keywords(): void
    {
        // Salon (English)
        $salonEng = "Can I book an appointment tomorrow for a haircut?";
        $this->assertEquals('english', $this->languageResolver->resolve($salonEng));

        // Salon (Roman Urdu)
        $salonRU = "Kya kal haircut ke liye appointment mil sakti hai?";
        $this->assertEquals('roman_urdu', $this->languageResolver->resolve($salonRU));

        // Clinic (English)
        $clinicEng = "What consultation services do you offer at your clinic?";
        $this->assertEquals('english', $this->languageResolver->resolve($clinicEng));

        // Clinic (Roman Urdu)
        $clinicRU = "Daktar se ilaj ke liye appointment mil sakti hai?";
        $this->assertEquals('roman_urdu', $this->languageResolver->resolve($clinicRU));

        // Agency (English)
        $agencyEng = "Can I speak to someone about your marketing pricing?";
        $this->assertEquals('english', $this->languageResolver->resolve($agencyEng));

        // Agency (Roman Urdu)
        $agencyRU = "Kya kisi manager se baat ho sakti hai?";
        $this->assertEquals('roman_urdu', $this->languageResolver->resolve($agencyRU));

        // Ecommerce (Urdu)
        $ecomUrdu = "کیا یہ سروسز اور معلومات دستیاب ہیں؟";
        $this->assertEquals('urdu', $this->languageResolver->resolve($ecomUrdu, ['urdu' => true]));

        // Ecommerce (Sindhi)
        $ecomSindhi = "ڇا توهان وٽ هي سروسز ۽ معلومات موجود آهن؟";
        $this->assertEquals('sindhi', $this->languageResolver->resolve($ecomSindhi));
    }

    /** BLOCKER 8: Real provider metering persisted in database with turn_index 1 and 2 */
    public function test_real_bedrock_provider_metering_persisted_in_database_for_both_turns(): void
    {
        $business = Business::create([
            'name' => 'Real Metering Biz',
            'slug' => 'metering-' . uniqid(),
            'phone' => '+923001112244',
            'currency' => 'PKR',
        ]);

        $callCount = 0;
        $mockAwsClient = $this->createBedrockClientMock();
        $mockAwsClient->expects($this->exactly(2))
            ->method('converse')
            ->will($this->returnCallback(function () use (&$callCount) {
                $callCount++;
                if ($callCount === 1) {
                    // Turn 1: returns Roman Urdu (rejected for English target)
                    return [
                        '@metadata' => ['statusCode' => 200, 'headers' => ['x-amzn-requestid' => 'req_turn_1']],
                        'stopReason' => 'end_turn',
                        'usage' => ['inputTokens' => 30, 'outputTokens' => 15, 'totalTokens' => 45],
                        'output' => [
                            'message' => [
                                'role' => 'assistant',
                                'content' => [['text' => 'Ji bilkul, hum Qasimabad mein delivery karte hain.']],
                            ],
                        ],
                    ];
                }

                // Turn 2 (repair): returns clean English
                return [
                    '@metadata' => ['statusCode' => 200, 'headers' => ['x-amzn-requestid' => 'req_turn_2']],
                    'stopReason' => 'end_turn',
                    'usage' => ['inputTokens' => 40, 'outputTokens' => 10, 'totalTokens' => 50],
                    'output' => [
                        'message' => [
                            'role' => 'assistant',
                            'content' => [['text' => 'Yes, we deliver to Qasimabad.']],
                        ],
                    ],
                ];
            }));

        $recorder = app(BedrockProviderCallRecorder::class);
        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockAwsClient, providerCallRecorder: $recorder);

        $toolRegistry = new AiToolRegistry();
        $runtime = new AgentRuntime($bedrockClient, $toolRegistry, $this->qualityGuard, $this->languageResolver);

        $meteringContext = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');

        $result = $runtime->run(
            'System Instruction',
            [],
            'Do you deliver to Qasimabad?',
            ['target_language' => 'english', 'business_id' => $business->id],
            [],
            $meteringContext
        );

        $this->assertEquals('Yes, we deliver to Qasimabad.', $result['reply']);
        $this->assertTrue($result['quality_repair_succeeded']);

        // Assert AiProviderCall database records persisted for BOTH turn index 1 and turn index 2!
        $providerCalls = AiProviderCall::where('business_id', $business->id)->orderBy('turn_index')->get();

        $this->assertCount(2, $providerCalls);

        $turn1Call = $providerCalls[0];
        $this->assertEquals('bedrock', $turn1Call->provider);
        $this->assertEquals(1, $turn1Call->turn_index);
        $this->assertEquals('success', $turn1Call->status);
        $this->assertEquals('finalized', $turn1Call->metering_state);
        $this->assertEquals(200, $turn1Call->http_status);
        $this->assertEquals('req_turn_1', $turn1Call->response_id);

        $turn2Call = $providerCalls[1];
        $this->assertEquals('bedrock', $turn2Call->provider);
        $this->assertEquals(2, $turn2Call->turn_index);
        $this->assertEquals('success', $turn2Call->status);
        $this->assertEquals('finalized', $turn2Call->metering_state);
        $this->assertEquals(200, $turn2Call->http_status);
        $this->assertEquals('req_turn_2', $turn2Call->response_id);
    }

    /** Fail-safe fallback message wording is neutral and does not promise response times */
    public function test_fail_safe_message_wording_is_neutral(): void
    {
        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Do you deliver to Qasimabad?', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Do you deliver to Qasimabad?', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = new AiToolRegistry();
        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard, $this->languageResolver);

        $result = $runtime->run(
            'System Instruction',
            [],
            'Do you deliver to Qasimabad?',
            ['target_language' => 'english'],
            [],
            null
        );

        $this->assertEquals('Thank you for your message. A staff member can assist with this request.', $result['reply']);
        $this->assertStringNotContainsString('shortly', $result['reply']);
        $this->assertTrue($result['handoff_required']);
    }

    /** Prompt Character Count Delta Verification */
    public function test_system_prompt_language_directive_character_count_remains_compact(): void
    {
        $composer = app(\App\Domain\AI\Services\SystemPromptComposer::class);
        $aiLangs = ['english' => true, 'romanUrdu' => true, 'urdu' => true, 'sindhi' => true];

        $instructionEng = $composer->buildLanguageInstruction($aiLangs, 'english');
        $instructionRU = $composer->buildLanguageInstruction($aiLangs, 'roman_urdu');

        $this->assertLessThan(600, strlen($instructionEng), "English language instruction must remain compact.");
        $this->assertLessThan(600, strlen($instructionRU), "Roman Urdu language instruction must remain compact.");
    }

    /** BLOCKER 1: Prove prompt ALLOWED and TARGET language consistency for legacy 3-key and null metadata */
    public function test_sindhi_prompt_and_target_consistency_for_legacy_and_null_config(): void
    {
        $businessLegacy = Business::create([
            'name' => 'Legacy Biz',
            'slug' => 'leg-biz-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Business',
            'phone' => '+923001112299',
            'currency' => 'PKR',
            'is_active' => true,
            'metadata' => [
                'ai_languages' => [
                    'english' => true,
                    'urdu' => false,
                    'romanUrdu' => true,
                ],
            ],
        ]);

        $customer = Customer::create([
            'business_id' => $businessLegacy->id,
            'name' => 'Sindhi Customer',
            'phone' => '+923001119988',
        ]);

        $conversation = Conversation::create([
            'business_id' => $businessLegacy->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        $sindhiMsg = Message::create([
            'business_id' => $businessLegacy->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ڇا توهان وٽ هي سروسز موجود آهن؟',
        ]);

        $targetLang = $this->languageResolver->resolve($sindhiMsg->content, $businessLegacy->metadata['ai_languages']);
        $this->assertEquals('sindhi', $targetLang);

        $composer = app(\App\Domain\AI\Services\SystemPromptComposer::class);
        $profile = app(\App\Domain\AI\Profiles\RestaurantAiProfile::class);

        $prompt = $composer->compose(
            $businessLegacy,
            $conversation,
            $sindhiMsg,
            $profile,
            [],
            ['target_language' => $targetLang]
        );

        $this->assertStringContainsString('ALLOWED COMMUNICATION LANGUAGES:', $prompt);
        $this->assertStringContainsString('Sindhi (Sindhi Script)', $prompt, "Prompt ALLOWED list MUST include Sindhi for legacy 3-key business when Sindhi is resolved as target.");
        $this->assertStringContainsString('STRICT TARGET RESPONSE LANGUAGE FOR THIS TURN: SINDHI', $prompt);

        // Test metadata completely absent (null)
        $businessNull = Business::create([
            'name' => 'Null Config Biz',
            'slug' => 'null-biz-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Business',
            'phone' => '+923001112288',
            'currency' => 'PKR',
            'is_active' => true,
            'metadata' => null,
        ]);

        $targetNull = $this->languageResolver->resolve($sindhiMsg->content, null);
        $this->assertEquals('sindhi', $targetNull);

        $promptNull = $composer->compose(
            $businessNull,
            $conversation,
            $sindhiMsg,
            $profile,
            [],
            ['target_language' => $targetNull]
        );

        $this->assertStringContainsString('Sindhi (Sindhi Script)', $promptNull);
        $this->assertStringContainsString('STRICT TARGET RESPONSE LANGUAGE FOR THIS TURN: SINDHI', $promptNull);
    }

    /** BLOCKER 2: Prove ProcessConversationMessage persists quality_degraded = true in outbound Message metadata */
    public function test_process_conversation_message_persists_quality_degraded_true_in_metadata(): void
    {
        $business = Business::create([
            'name' => 'Degraded Biz',
            'slug' => 'deg-biz-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Business',
            'phone' => '+923001112277',
            'currency' => 'PKR',
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Customer',
            'phone' => '+923001112277',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Do you deliver to Qasimabad?',
        ]);

        // Mock ChatbotEngine to return quality_degraded = true
        $mockEngine = $this->createMock(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $mockEngine->method('respond')->willReturn([
            'success' => true,
            'status_code' => 200,
            'request_id' => 'req_degraded_1',
            'reply' => 'Thank you for your message. A staff member can assist with this request.',
            'handoff_required' => false,
            'intent' => 'general_inquiry',
            'confidence' => 0.5,
            'used_tools' => [],
            'provider' => 'bedrock',
            'model' => 'apac.amazon.nova-lite-v1:0',
            'target_language' => 'english',
            'question_echo_removed' => false,
            'quality_repair_attempted' => true,
            'quality_repair_succeeded' => false,
            'quality_failure_reason' => 'Language quality check failed',
            'quality_degraded' => true,
        ]);

        $job = new ProcessConversationMessage($conversation->id, $message->id);
        $job->handle($mockEngine);

        $outbound = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->latest('id')
            ->firstOrFail();

        $this->assertTrue($outbound->metadata['quality_degraded'], "Outbound Message metadata must persist quality_degraded = true when runtime degrades quality.");
    }

    /** BLOCKER 3: Expanded pure English sentences fail Roman Urdu target validation */
    public function test_expanded_pure_english_sentences_fail_roman_urdu_validation(): void
    {
        $this->assertFalse($this->qualityGuard->validateLanguage("Our business hours are 9 AM to 5 PM daily.", 'roman_urdu'));
        $this->assertFalse($this->qualityGuard->validateLanguage("We are open from 9 AM to 5 PM every day.", 'roman_urdu'));
        $this->assertFalse($this->qualityGuard->validateLanguage("Our team can help you with this request.", 'roman_urdu'));
        $this->assertFalse($this->qualityGuard->validateLanguage("Your booking is confirmed for tomorrow.", 'roman_urdu'));

        $this->assertTrue($this->qualityGuard->validateLanguage("Hamari timings subah 9 baje se shaam 5 baje tak hain.", 'roman_urdu'));
        $this->assertTrue($this->qualityGuard->validateLanguage("Ji, aapki booking kal ke liye confirm hai.", 'roman_urdu'));
        $this->assertTrue($this->qualityGuard->validateLanguage("Hum aapki is request mein madad kar sakte hain.", 'roman_urdu'));
    }

    /** BLOCKER 4: WorkspaceController canonicalizes roman_urdu alias and rejects conflicting values */
    public function test_workspace_controller_canonicalizes_roman_urdu_alias_and_rejects_conflicts(): void
    {
        $business = Business::create([
            'name' => 'Alias Biz',
            'slug' => 'alias-biz-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Business',
            'phone' => '+923001112266',
            'currency' => 'PKR',
            'is_active' => true,
        ]);

        $user = \App\Models\User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($user);
        \App\Domain\MultiTenancy\CurrentBusinessResolver::set($business);

        $headers = ['X-Business-Id' => (string) $business->id];

        // 1. Send legacy alias roman_urdu -> canonicalized to romanUrdu
        $resAlias = $this->patchJson('/api/v1/workspace', [
            'ai_languages' => [
                'english' => true,
                'roman_urdu' => true,
            ],
        ], $headers);

        $resAlias->assertStatus(200);
        $updatedBusiness = $business->fresh();
        $this->assertEquals(['english' => true, 'romanUrdu' => true], $updatedBusiness->metadata['ai_languages']);
        $this->assertArrayNotHasKey('roman_urdu', $updatedBusiness->metadata['ai_languages']);

        // 2. Send both aliases with matching values -> canonicalized safely
        $resMatching = $this->patchJson('/api/v1/workspace', [
            'ai_languages' => [
                'english' => true,
                'romanUrdu' => true,
                'roman_urdu' => true,
            ],
        ], $headers);

        $resMatching->assertStatus(200);
        $this->assertEquals(['english' => true, 'romanUrdu' => true], $business->fresh()->metadata['ai_languages']);

        // 3. Send conflicting values -> HTTP 422
        $resConflict = $this->patchJson('/api/v1/workspace', [
            'ai_languages' => [
                'english' => true,
                'romanUrdu' => true,
                'roman_urdu' => false,
            ],
        ], $headers);

        $resConflict->assertStatus(422);
        $resConflict->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $resConflict->assertJsonPath('error.message', 'Conflicting values for romanUrdu and roman_urdu.');
    }

    /** BLOCKER 1: Null metadata canonical policy alignment (Resolver + SystemPromptComposer) */
    public function test_null_config_resolver_and_prompt_alignment(): void
    {
        $businessNull = Business::create([
            'name' => 'Null Config Biz Alignment',
            'slug' => 'null-align-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Business',
            'phone' => '+923001113300',
            'currency' => 'PKR',
            'is_active' => true,
            'metadata' => null,
        ]);

        $customer = Customer::create([
            'business_id' => $businessNull->id,
            'name' => 'Test Customer',
            'phone' => '+923001113300',
        ]);

        $conversation = Conversation::create([
            'business_id' => $businessNull->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        $composer = app(\App\Domain\AI\Services\SystemPromptComposer::class);
        $profile = app(\App\Domain\AI\Profiles\RestaurantAiProfile::class);

        $inputs = [
            'english' => 'Do you deliver to Latifabad?',
            'roman_urdu' => 'Aap ki timing kya hai?',
            'sindhi' => 'ڇا توهان وٽ هي سروسز موجود آهن؟',
            'urdu' => 'کیا آپ کی سروس دستیاب ہے؟',
        ];

        // 1. English input -> resolves to english
        $targetEng = $this->languageResolver->resolve($inputs['english'], null);
        $this->assertEquals('english', $targetEng);

        // 2. Roman Urdu input -> resolves to roman_urdu
        $targetRU = $this->languageResolver->resolve($inputs['roman_urdu'], null);
        $this->assertEquals('roman_urdu', $targetRU);

        // 3. Sindhi input -> resolves to sindhi
        $targetSindhi = $this->languageResolver->resolve($inputs['sindhi'], null);
        $this->assertEquals('sindhi', $targetSindhi);

        // 4. Urdu input -> MUST NOT resolve to urdu when default urdu=false. Resolves to english fallback.
        $targetUrdu = $this->languageResolver->resolve($inputs['urdu'], null);
        $this->assertNotEquals('urdu', $targetUrdu, "Urdu input with null metadata MUST NOT resolve to Urdu when canonical default says urdu=false.");
        $this->assertEquals('english', $targetUrdu);

        // Prove for all 4 cases that TARGET language is present in prompt ALLOWED languages list
        foreach ($inputs as $langKey => $text) {
            $msg = Message::create([
                'business_id' => $businessNull->id,
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => $text,
            ]);

            $target = $this->languageResolver->resolve($text, null);
            $prompt = $composer->compose($businessNull, $conversation, $msg, $profile, [], ['target_language' => $target]);

            $this->assertStringContainsString('ALLOWED COMMUNICATION LANGUAGES:', $prompt);
            $targetDisplay = match ($target) {
                'roman_urdu' => 'ROMAN URDU',
                'english' => 'ENGLISH',
                'sindhi' => 'SINDHI',
                'urdu' => 'URDU',
                default => strtoupper($target),
            };
            $allowedName = match ($target) {
                'roman_urdu' => 'Roman Urdu',
                'english' => 'English',
                'sindhi' => 'Sindhi',
                'urdu' => 'Urdu',
                default => $target,
            };
            $this->assertStringContainsString($allowedName, $prompt, "Target language {$target} MUST be present in prompt ALLOWED communication languages list.");
            $this->assertStringContainsString("TARGET RESPONSE LANGUAGE FOR THIS TURN: {$targetDisplay}", $prompt);
        }
    }

    /** BLOCKER 2: Urdu / Sindhi script discrimination (shared letters چ, گ, ھ do not falsely trigger Sindhi) */
    public function test_urdu_and_sindhi_script_discrimination(): void
    {
        // Realistic Urdu sentences containing shared letters چ, گ, ھ MUST resolve to Urdu (when Urdu is enabled)
        $urduConfig = ['english' => true, 'urdu' => true, 'romanUrdu' => true, 'sindhi' => true];

        $urduSentences = [
            "کیا آپ ہمارے گھر ڈیلیوری کر سکتے ہیں؟", // contains گھر (گ, ھ)
            "کچھ دیر میں آپ سے رابطہ کرتے ہیں۔",    // contains کچھ (چ, ھ)
            "کیا اس جگہ پر ہسپتال ہے؟",            // contains جگہ (گ)
            "آپ سے گفتگو کر کے خوشی ہوئی۔",           // contains گفتگو (گ)
            "یہ ایک بہت اچھا مشورہ ہے۔",            // contains اچھا (چ, ھ)
        ];

        foreach ($urduSentences as $sentence) {
            $resolved = $this->languageResolver->resolve($sentence, $urduConfig);
            $this->assertEquals('urdu', $resolved, "Urdu sentence '{$sentence}' containing shared letters must resolve to Urdu.");
        }

        // Genuine Sindhi sentences MUST resolve to Sindhi
        $sindhiSentences = [
            "ڇا توهان وٽ هي سروسز موجود آهن؟",
            "توهانجي ڪمپني ڪهڙيون سروسز ڏئي ٿي؟",
            "اسان کي نئين آرڊر جي معلومات گھرجي.",
        ];

        foreach ($sindhiSentences as $sSentence) {
            $resolvedS = $this->languageResolver->resolve($sSentence, $urduConfig);
            $this->assertEquals('sindhi', $resolvedS, "Sindhi sentence '{$sSentence}' must resolve to Sindhi.");
        }
    }

    /** BLOCKER 3: Defensive recovery for persisted all-disabled language configuration */
    public function test_defensive_all_disabled_persisted_config_recovery(): void
    {
        $allDisabled = [
            'english' => false,
            'urdu' => false,
            'romanUrdu' => false,
            'sindhi' => false,
        ];

        // 1. normalizeConfig recovers to canonical platform default
        $recovered = CustomerLanguageResolver::normalizeConfig($allDisabled);
        $this->assertTrue($recovered['english']);
        $this->assertFalse($recovered['urdu']);
        $this->assertTrue($recovered['roman_urdu']);
        $this->assertTrue($recovered['sindhi']);

        // 2. CustomerLanguageResolver uses recovered config without crashing
        $resolvedEng = $this->languageResolver->resolve("Do you deliver?", $allDisabled);
        $this->assertEquals('english', $resolvedEng);

        $resolvedRU = $this->languageResolver->resolve("Aap ki timing kya hai?", $allDisabled);
        $this->assertEquals('roman_urdu', $resolvedRU);

        $resolvedSindhi = $this->languageResolver->resolve("ڇا توهان وٽ هي سروسز موجود آهن؟", $allDisabled);
        $this->assertEquals('sindhi', $resolvedSindhi);

        // 3. SystemPromptComposer composes valid prompt with recovered config
        $businessBad = Business::create([
            'name' => 'Bad Config Biz',
            'slug' => 'bad-cfg-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Business',
            'phone' => '+923001113311',
            'currency' => 'PKR',
            'is_active' => true,
            'metadata' => ['ai_languages' => $allDisabled],
        ]);

        $customer = Customer::create([
            'business_id' => $businessBad->id,
            'name' => 'Test Customer',
            'phone' => '+923001113311',
        ]);

        $conversation = Conversation::create([
            'business_id' => $businessBad->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        $msg = Message::create([
            'business_id' => $businessBad->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Do you deliver to Qasimabad?',
        ]);

        $composer = app(\App\Domain\AI\Services\SystemPromptComposer::class);
        $profile = app(\App\Domain\AI\Profiles\RestaurantAiProfile::class);

        $prompt = $composer->compose($businessBad, $conversation, $msg, $profile, [], ['target_language' => 'english']);

        $this->assertStringContainsString('ALLOWED COMMUNICATION LANGUAGES:', $prompt);
        $this->assertStringContainsString('English', $prompt);
        $this->assertStringContainsString('STRICT TARGET RESPONSE LANGUAGE FOR THIS TURN: ENGLISH', $prompt);
    }
    /** Real WhatsApp chat regressions observed in staging. */
    public function test_informal_whatsapp_language_detection_and_explicit_requests(): void
    {
        $all = ['english' => true, 'urdu' => true, 'romanUrdu' => true, 'sindhi' => true];

        $this->assertSame('english', $this->languageResolver->resolve('Hello', $all));
        $this->assertSame('roman_urdu', $this->languageResolver->resolve('Bhai kia hwa', $all));
        $this->assertSame('roman_urdu', $this->languageResolver->resolve('Menu dedo', $all));
        $this->assertSame('roman_urdu', $this->languageResolver->resolve('menu de do', $all));
        $this->assertSame('roman_urdu', $this->languageResolver->resolve('Bhai kya hua?', $all));
        $this->assertSame('urdu', $this->languageResolver->resolve('Reply me in Urdu', $all));
        $this->assertSame('roman_urdu', $this->languageResolver->resolve('Reply in Roman Urdu', $all));
        $this->assertSame('sindhi', $this->languageResolver->resolve('Respond in Sindhi', $all));
        $this->assertSame('english', $this->languageResolver->resolve('Reply in English', $all));
        $this->assertSame('english', $this->languageResolver->resolve('What is on the menu?', $all));
        $this->assertSame('english', $this->languageResolver->resolve('Do you deliver?', $all));

        $this->assertSame('roman_urdu', $this->languageResolver->resolve('Menu da', $all));
        $this->assertSame('roman_urdu', $this->languageResolver->resolve('Apna menu dedou', $all));
        $this->assertSame('roman_urdu', $this->languageResolver->resolve('Menu bhejo', $all));
        $this->assertSame('english', $this->languageResolver->resolve('Where is the menu?', $all));
        $this->assertSame('english', $this->languageResolver->resolve('Show me your menu', $all));

        // Disabled explicit language requests must not bypass business configuration.
        $onlyEnglish = ['english' => true, 'urdu' => false, 'romanUrdu' => false, 'sindhi' => false];
        $this->assertSame('english', $this->languageResolver->resolve('Reply me in Urdu', $onlyEnglish));
    }

    /** Phase 8: High-confidence menu request triggers Browse_Catalog and delivers menu without false handoff */
    public function test_high_confidence_menu_request_delivers_menu_without_false_handoff(): void
    {
        $business = Business::create(['name' => 'Gate Biz', 'slug' => 'gate-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'Burgers']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Zinger Burger', 'price' => 650, 'is_available' => true]);

        $input = "Apna menu dedou";
        $resolvedLang = $this->languageResolver->resolve($input);
        $this->assertEquals('roman_urdu', $resolvedLang);

        $catalogTool = $this->createMock(AiToolInterface::class);
        $catalogTool->method('getName')->willReturn('Browse_Catalog');
        $catalogTool->method('execute')->willReturn([
            'catalog_status' => 'available',
            'has_flyer_images' => false,
            'flyer_count' => 0,
            'flyer_images' => [],
            'text_menu' => "📜 *Menu Catalog*\n• Zinger Burger - PKR 650",
            'total_items' => 1,
            'total_deals' => 0,
        ]);

        $toolRegistry = new AiToolRegistry();
        $toolRegistry->register($catalogTool);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        // Model emits tool call Browse_Catalog in turn 1, then synthesizes menu response in turn 2
        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse(null, [new AiToolCallDTO('Browse_Catalog', [], 'c1')], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse("📜 *Menu Catalog*\n• Zinger Burger - PKR 650", [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard, $this->languageResolver);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang, 'business_id' => (string) $business->id],
            ['Browse_Catalog'],
            null
        );

        $this->assertStringContainsString('Zinger Burger', $result['reply']);
        $this->assertFalse($result['handoff_required']);
        $this->assertContains('Browse_Catalog', $result['used_tools']);
    }

    /** Phase 8: Language repair failure on catalog query preserves catalog reply without false handoff */
    public function test_catalog_browse_preserves_menu_when_language_repair_fails(): void
    {
        $business = Business::create(['name' => 'Gate Biz 2', 'slug' => 'gate-biz-2', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'General']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Chicken Roll', 'price' => 250, 'is_available' => true]);

        $input = "Where is the menu?";

        $catalogTool = $this->createMock(AiToolInterface::class);
        $catalogTool->method('getName')->willReturn('Browse_Catalog');
        $catalogTool->method('execute')->willReturn([
            'catalog_status' => 'available',
            'has_flyer_images' => false,
            'flyer_count' => 0,
            'text_menu' => "Here is our complete menu list of items available today for order",
            'total_items' => 1,
            'total_deals' => 0,
        ]);

        $toolRegistry = new AiToolRegistry();
        $toolRegistry->register($catalogTool);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->exactly(3))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse(null, [new AiToolCallDTO('Browse_Catalog', [], 'c1')], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Here is our complete menu list of items available today for order', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Here is our complete menu list of items available today for order', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard, $this->languageResolver);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'roman_urdu', 'business_id' => (string) $business->id],
            ['Browse_Catalog'],
            null
        );

        $this->assertStringContainsString('Here is our complete menu list', $result['reply']);
        $this->assertFalse($result['handoff_required']);
        $this->assertContains('Browse_Catalog', $result['used_tools']);
        $this->assertEquals('authoritative_catalog_reply_preserved', $result['quality_failure_reason']);
    }
}

