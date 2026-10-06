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
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\AiToolInterface;
use App\Jobs\ProcessConversationMessage;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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

        // Turn 1 returns tool call to Create_Order.
        // Turn 2 returns candidate text (in wrong language / fails validation).
        // Turn 3 (repair) returns candidate text that STILL fails language validation.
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
                new AiLlmResponse('Ji bilkul, hum order receive kar chukay hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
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

        // Authoritative mutation order number and total MUST be retained!
        $this->assertStringContainsString('Order #1001', $result['reply']);
        $this->assertStringContainsString('1350 PKR', $result['reply']);
        // Must NOT be overwritten by generic fallback message
        $this->assertStringNotContainsString('Thank you for your message', $result['reply']);
        $this->assertEquals('authoritative_mutation_reply_preserved', $result['quality_failure_reason']);
        $this->assertTrue($result['handoff_required']);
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
                new AiLlmResponse('Item cart mein add ho gaya hai.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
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
        $this->assertTrue($result['handoff_required']);
    }

    /** BLOCKER 2: ProcessConversationMessage persists quality metadata in outbound Message metadata */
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
                'ai_languages' => ['english' => true, 'romanUrdu' => true],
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
        $this->assertEquals('english', $meta['target_language']);
        $this->assertFalse($meta['question_echo_removed']);
        $this->assertFalse($meta['quality_repair_attempted']);
    }

    /** BLOCKER 3: CustomerLanguageResolver respects allowedLanguages and falls back deterministically */
    public function test_customer_language_resolver_respects_allowed_languages_and_falls_back(): void
    {
        $input = "Kya aap Qasimabad mein delivery karte hain?"; // Roman Urdu detected

        // Case A: Business permits Roman Urdu
        $resolvedA = $this->languageResolver->resolve($input, ['english' => true, 'romanUrdu' => true]);
        $this->assertEquals(CustomerLanguageResolver::LANG_ROMAN_URDU, $resolvedA);

        // Case B: Business permits ONLY English
        $resolvedB = $this->languageResolver->resolve($input, ['english' => true, 'romanUrdu' => false]);
        $this->assertEquals(CustomerLanguageResolver::LANG_ENGLISH, $resolvedB);

        // Case C: Business permits Urdu and English (Roman Urdu is disabled) -> falls back to English
        $resolvedC = $this->languageResolver->resolve($input, ['english' => true, 'urdu' => true, 'romanUrdu' => false]);
        $this->assertEquals(CustomerLanguageResolver::LANG_ENGLISH, $resolvedC);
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
        $pureEnglishText = "Our business hours are 9 AM to 5 PM daily. We look forward to your visit.";
        $isValid = $this->qualityGuard->validateLanguage($pureEnglishText, CustomerLanguageResolver::LANG_ROMAN_URDU);
        $this->assertFalse($isValid, "Roman Urdu target must reject pure English sentences.");

        $validRomanUrduText = "Humari timings subah 9 baje se shaam 5 baje tak hain.";
        $isValidRU = $this->qualityGuard->validateLanguage($validRomanUrduText, CustomerLanguageResolver::LANG_ROMAN_URDU);
        $this->assertTrue($isValidRU, "Valid Roman Urdu text must pass Roman Urdu validation.");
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
        $this->assertEquals('urdu', $this->languageResolver->resolve($ecomUrdu));

        // Ecommerce (Sindhi)
        $ecomSindhi = "ڇا توهان وٽ هي سروسز ۽ معلومات موجود آهن؟";
        $this->assertEquals('sindhi', $this->languageResolver->resolve($ecomSindhi));
    }

    /** BLOCKER 7: Real provider metering persisted in database for both normal turn 1 and repair turn 2 */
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

        // Assert AiProviderCall database records persisted for BOTH turn 1 and turn 2!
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

    /** BLOCKER 8: Fail-safe fallback message wording is neutral and does not promise response times */
    public function test_fail_safe_message_wording_is_neutral(): void
    {
        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        // Calls return empty after echo removal or invalid language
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
}
