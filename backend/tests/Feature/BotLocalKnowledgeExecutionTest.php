<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessHour;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeFaq;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BotLocalKnowledgeExecutionTest extends TestCase
{
    use RefreshDatabase;

    private function createValidBillingSetting(string $businessId): BusinessAiBillingSetting
    {
        return BusinessAiBillingSetting::create([
            'business_id' => $businessId,
            'billing_type' => BusinessAiBillingSetting::BILLING_TYPE_POSTPAID,
            'currency' => 'PKR',
            'managed_fee_mode' => BusinessAiBillingSetting::FEE_MODE_GLOBAL,
        ]);
    }

    public function test_simulated_e2e_customer_message_triggers_full_pipeline_with_real_tools_and_outbound_transport(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $business = Business::create([
            'name' => 'BarBQ Tonight Fixture',
            'slug' => 'barbq-tonight-fixture',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
        ]);
        $this->createValidBillingSetting($business->id);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Fahad Ahmed',
            'phone' => '+923001112233',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => (string) $business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice & Biryani']);
        MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Biryani',
            'price' => 380,
            'is_available' => true,
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('fake-managed-model');
        $mockClient->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(
                null,
                [new AiToolCallDTO('Search_Catalog', ['query' => 'biryani'], 'call_search_1')],
                null,
                'fake_provider',
                'fake-managed-model'
            ),
            new AiLlmResponse(
                'Ji bilkul, Chicken Biryani available hai aur iski price PKR 380 hai.',
                [],
                null,
                'fake_provider',
                'fake-managed-model'
            ),
        );

        $this->app->instance(AiLlmClient::class, $mockClient);

        $incomingMsg = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Chicken Biryani available hai aur price kya hai?',
            'status' => 'received',
        ]);

        // Execute full queued pipeline
        $engine = app(ChatbotEngine::class);
        $this->assertInstanceOf(NativeChatbotEngine::class, $engine);

        $job = new ProcessConversationMessage((string) $conversation->id, (string) $incomingMsg->id);
        $job->handle($engine);

        // 1. Verify AiRun recorded and completed
        $aiRun = AiRun::where('conversation_id', $conversation->id)->where('message_id', $incomingMsg->id)->first();
        $this->assertNotNull($aiRun);
        $this->assertSame('completed', $aiRun->status);
        $this->assertContains('Search_Catalog', $aiRun->used_tools);

        // 2. Verify AiToolCall recorded real backend catalog tool execution
        $toolCall = AiToolCall::where('ai_run_id', $aiRun->id)->where('tool_name', 'Search_Catalog')->first();
        $this->assertNotNull($toolCall);
        $this->assertSame('success', $toolCall->status);
        $this->assertSame('Chicken Biryani', $toolCall->output['items'][0]['name']);
        $this->assertSame(380, $toolCall->output['items'][0]['price']);
        $this->assertTrue($toolCall->output['items'][0]['is_available']);

        // 3. Verify outbound message persisted in database with AI metadata
        $outboundMsg = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->first();
        $this->assertNotNull($outboundMsg);
        $this->assertSame('queued', $outboundMsg->status);
        $this->assertStringContainsString('Chicken Biryani', $outboundMsg->content);
        $this->assertStringContainsString('380', $outboundMsg->content);
        $this->assertSame('verified', $outboundMsg->metadata['factual_validation_status'] ?? null);

        // 4. Verify SendWhatsAppMessage queued to fake transport with customer JID
        Queue::assertPushed(SendWhatsAppMessage::class, function ($pushedJob) use ($business, $outboundMsg) {
            return $pushedJob->businessId === (string) $business->id
                && str_contains($pushedJob->toPhone, '923001112233')
                && str_contains($pushedJob->content, 'Chicken Biryani')
                && ($pushedJob->options['client_message_id'] ?? null) === $outboundMsg->client_message_id;
        });

        // 5. Verify fake transport execution updates message status
        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'message_id' => 'fake_wam_123', 'status' => 'sent']);

        $sendJob = new SendWhatsAppMessage(
            (string) $business->id,
            '+923001112233@s.whatsapp.net',
            $outboundMsg->content,
            ['client_message_id' => $outboundMsg->client_message_id]
        );
        $sendJob->handle($mockGateway);

        $outboundMsg->refresh();
        $this->assertSame('sent', $outboundMsg->status);
    }

    public function test_simulated_e2e_fictional_dish_and_unsupported_popularity_are_prevented_by_validator(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $business = Business::create([
            'name' => 'BarBQ Tonight Fixture',
            'slug' => 'barbq-tonight-fixture',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
        ]);
        $this->createValidBillingSetting($business->id);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Fahad Ahmed',
            'phone' => '+923001112233',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => (string) $business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice & Biryani']);
        MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Biryani',
            'price' => 380,
            'is_available' => true,
        ]);

        // Model hallucinates F-01: fictional Mutton BBQ Plate for PKR 1,200 and ungrounded popularity
        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('fake-managed-model');
        $mockClient->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(
                null,
                [new AiToolCallDTO('Search_Catalog', ['query' => 'mutton bbq'], 'call_search_1')],
                null,
                'fake_provider',
                'fake-managed-model'
            ),
            new AiLlmResponse(
                'Our most popular dish is Mutton BBQ Plate for PKR 1,200.',
                [],
                null,
                'fake_provider',
                'fake-managed-model'
            ),
        );

        $this->app->instance(AiLlmClient::class, $mockClient);

        $incomingMsg = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'What is popular?',
            'status' => 'received',
        ]);

        $engine = app(ChatbotEngine::class);
        $job = new ProcessConversationMessage((string) $conversation->id, (string) $incomingMsg->id);
        $job->handle($engine);

        // Verify outbound message was intercepted and repaired by CatalogFactualValidator
        $outboundMsg = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->first();

        $this->assertNotNull($outboundMsg);
        // Fictional dish and invented price are strictly PREVENTED
        $this->assertStringNotContainsString('Mutton BBQ Plate', $outboundMsg->content);
        $this->assertStringNotContainsString('1,200', $outboundMsg->content);
        // Canonical item from catalog is safely recommended instead
        $this->assertStringContainsString('Chicken Biryani', $outboundMsg->content);
        $this->assertStringContainsString('380', $outboundMsg->content);
        $this->assertSame('repaired', $outboundMsg->metadata['factual_validation_status'] ?? null);
        $this->assertNotEmpty($outboundMsg->metadata['factual_violations'] ?? []);

        // WhatsApp dispatch contains repaired text
        Queue::assertPushed(SendWhatsAppMessage::class, function ($pushedJob) {
            return ! str_contains($pushedJob->content, 'Mutton BBQ Plate')
                && str_contains($pushedJob->content, 'Chicken Biryani');
        });
    }

    public function test_fake_model_cannot_claim_fictional_item_price_when_item_absent(): void
    {
        $business = Business::create([
            'name' => 'Fictional Kitchen',
            'slug' => 'fictional-kitchen',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice']);
        MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Biryani',
            'price' => 420,
            'is_available' => true,
        ]);

        $registry = new AiToolRegistry;
        $registry->register(new SearchCatalogTool(app(CatalogSearchService::class)));

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('fake-local-model');
        $client->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(null, [new AiToolCallDTO('Search_Catalog', ['query' => 'mutton bbq'], 'search-1')], null, 'fake', 'fake-local-model'),
            new AiLlmResponse('Our most popular dish is Mutton BBQ Plate for PKR 1,200.', [], null, 'fake', 'fake-local-model'),
        );

        $result = (new AgentRuntime($client, $registry))->run(
            'Use only returned catalog facts.',
            [],
            'What is popular?',
            ['business_id' => (string) $business->id, 'target_language' => 'english'],
            ['Search_Catalog'],
        );

        $this->assertSame([], $result['tool_traces'][0]['result']['items']);
        $this->assertStringNotContainsString('Mutton BBQ Plate', $result['reply']);
        $this->assertStringNotContainsString('PKR 1,200', $result['reply']);
        $this->assertStringContainsString('Chicken Biryani', $result['reply']);
        $this->assertStringContainsString('420', $result['reply']);
        $this->assertSame('repaired', $result['factual_validation_status']);
    }

    public function test_fake_model_cannot_describe_unavailable_product_as_available(): void
    {
        $business = Business::create([
            'name' => 'Test Kitchen',
            'slug' => 'test-kitchen',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'BBQ']);
        MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Unavailable Kebab',
            'price' => 300,
            'is_available' => false,
        ]);

        $registry = new AiToolRegistry;
        $registry->register(new SearchCatalogTool(app(CatalogSearchService::class)));

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('fake-local-model');
        $client->method('generateContent')->willReturn(
            new AiLlmResponse('Unavailable Kebab is available for order today.', [], null, 'fake', 'fake-local-model')
        );

        $result = (new AgentRuntime($client, $registry))->run(
            'Use only returned catalog facts.',
            [],
            'Unavailable Kebab hai?',
            ['business_id' => (string) $business->id, 'target_language' => 'english'],
            ['Search_Catalog'],
        );

        $this->assertStringContainsString('currently unavailable', $result['reply']);
        $this->assertSame('repaired', $result['factual_validation_status']);
    }

    public function test_model_cannot_falsely_claim_available_product_is_sold_out_after_narrow_search(): void
    {
        $business = Business::create([
            'name' => 'Test Kitchen',
            'slug' => 'test-kitchen',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice']);
        MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Biryani',
            'price' => 380,
            'is_available' => true,
        ]);

        $registry = new AiToolRegistry;
        $registry->register(new SearchCatalogTool(app(CatalogSearchService::class)));

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('fake-local-model');
        // Model falsely claims Chicken Biryani is sold out
        $client->method('generateContent')->willReturn(
            new AiLlmResponse('Chicken Biryani is sold out and unavailable today.', [], null, 'fake', 'fake-local-model')
        );

        $result = (new AgentRuntime($client, $registry))->run(
            'Use only returned catalog facts.',
            [],
            'Biryani milegi?',
            ['business_id' => (string) $business->id, 'target_language' => 'english'],
            ['Search_Catalog'],
        );

        $this->assertStringContainsString('Chicken Biryani is available for PKR 380', $result['reply']);
        $this->assertSame('repaired', $result['factual_validation_status']);
    }

    public function test_unsupported_popularity_claim_is_safely_rephrased_to_genuine_available_catalog_items(): void
    {
        $business = Business::create([
            'name' => 'Test Kitchen',
            'slug' => 'test-kitchen',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Burgers']);
        MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Crispy Zinger Fillet',
            'price' => 690,
            'is_available' => true,
        ]);

        $validator = new CatalogFactualValidator;
        $res = $validator->validate(
            'Our most popular bestseller dish is Crispy Zinger Fillet.',
            'tm btao koi acha?',
            ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']
        );

        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        $this->assertContains('unsupported_popularity', $res['violations']);
        $this->assertStringContainsString('Crispy Zinger Fillet (PKR 690)', $res['reply']);
        $this->assertStringNotContainsString('most popular', $res['reply']);
    }

    public function test_valid_menu_recommendations_and_canonical_prices_are_preserved_without_alteration(): void
    {
        $business = Business::create([
            'name' => 'Test Kitchen',
            'slug' => 'test-kitchen',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice']);
        MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Biryani',
            'price' => 380,
            'is_available' => true,
        ]);

        $validator = new CatalogFactualValidator;
        $originalReply = 'Ji bilkul, Chicken Biryani available hai aur iski price PKR 380 hai.';
        $res = $validator->validate(
            $originalReply,
            'Chicken Biryani price?',
            ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']
        );

        $this->assertTrue($res['is_valid']);
        $this->assertSame('verified', $res['status']);
        $this->assertSame($originalReply, $res['reply']);
        $this->assertEmpty($res['violations']);
    }

    public function test_no_menu_and_failed_tool_scenarios_produce_safe_grounded_response(): void
    {
        $business = Business::create([
            'name' => 'Empty Menu Kitchen',
            'slug' => 'empty-menu-kitchen',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);

        $validator = new CatalogFactualValidator;

        // 1. Empty catalog scenario
        $emptyRes = $validator->validate(
            'We have Burgers and Pizzas for order.',
            'Menu dikhao',
            ['business_id' => (string) $business->id, 'target_language' => 'english']
        );
        $this->assertFalse($emptyRes['is_valid']);
        $this->assertSame('Our menu is currently unavailable.', $emptyRes['reply']);

        // 2. Tool failure scenario
        $failedTrace = [
            ['tool' => 'Search_Catalog', 'result' => ['error' => 'Connection timed out to catalog service']],
        ];
        $failRes = $validator->validate(
            'Chicken Biryani available hai.',
            'Biryani hai?',
            ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'],
            $failedTrace
        );
        $this->assertFalse($failRes['is_valid']);
        $this->assertStringContainsString('Is waqt menu verify nahi ho saka', $failRes['reply']);
    }

    public function test_tool_results_from_another_tenant_cannot_authorize_factual_claims(): void
    {
        $tenantA = Business::create(['name' => 'Tenant A', 'slug' => 'tenant-a', 'type' => 'restaurant', 'plan' => 'Pro']);
        $tenantB = Business::create(['name' => 'Tenant B', 'slug' => 'tenant-b', 'type' => 'restaurant', 'plan' => 'Pro']);

        $catA = MenuCategory::create(['business_id' => $tenantA->id, 'name' => 'A Items']);
        MenuItem::create(['business_id' => $tenantA->id, 'category_id' => $catA->id, 'name' => 'Simple Daal', 'price' => 200, 'is_available' => true]);

        $catB = MenuCategory::create(['business_id' => $tenantB->id, 'name' => 'B Items']);
        MenuItem::create(['business_id' => $tenantB->id, 'category_id' => $catB->id, 'name' => 'Royal Mutton Karahi', 'price' => 2500, 'is_available' => true]);

        $validator = new CatalogFactualValidator;
        // Tenant A user conversation attempts to claim Tenant B item
        $res = $validator->validate(
            'Our dish is Royal Mutton Karahi for PKR 2,500.',
            'Mutton Karahi hai?',
            ['business_id' => (string) $tenantA->id, 'target_language' => 'english']
        );

        $this->assertFalse($res['is_valid']);
        $this->assertStringNotContainsString('Royal Mutton Karahi', $res['reply']);
        $this->assertStringContainsString('Simple Daal (PKR 200)', $res['reply']);
    }

    public function test_non_menu_casual_and_operational_conversation_is_not_blocked(): void
    {
        $business = Business::create([
            'name' => 'Burger Bar',
            'slug' => 'burger-bar',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);

        $validator = new CatalogFactualValidator;

        // Greeting
        $greetingReply = 'Hello! Welcome to Burger Bar. How can I help you today?';
        $res1 = $validator->validate($greetingReply, 'Hello', ['business_id' => (string) $business->id, 'target_language' => 'english']);
        $this->assertTrue($res1['is_valid']);
        $this->assertSame($greetingReply, $res1['reply']);
        $this->assertSame('bypassed_non_menu', $res1['status']);

        // Operating hours inquiry
        $hoursReply = 'Hamari opening timing 12:00 PM se 11:00 PM tak hai.';
        $res2 = $validator->validate($hoursReply, 'Timing kya hai?', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']);
        $this->assertTrue($res2['is_valid']);
        $this->assertSame($hoursReply, $res2['reply']);
        $this->assertSame('bypassed_non_menu', $res2['status']);

        // Delivery fee inquiry
        $deliveryReply = 'Latifabad mein delivery fee PKR 150 hai.';
        $res3 = $validator->validate($deliveryReply, 'Latifabad delivery fee?', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']);
        $this->assertTrue($res3['is_valid']);
        $this->assertSame($deliveryReply, $res3['reply']);
        $this->assertSame('bypassed_non_menu', $res3['status']);
    }

    public function test_simulated_e2e_knowledge_retrieval_for_business_info_and_faqs(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $business = Business::create([
            'name' => 'Food Corner Fixture',
            'slug' => 'food-corner-fixture',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'metadata' => [
                'delivery_areas' => [
                    ['name' => 'Latifabad', 'delivery_fee' => 150, 'min_order' => 500],
                ],
                'delivery_fee' => 150,
            ],
        ]);
        $this->createValidBillingSetting($business->id);

        BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => 1,
            'open_time' => '12:00:00',
            'close_time' => '23:00:00',
            'is_closed' => false,
        ]);

        KnowledgeFaq::create([
            'business_id' => $business->id,
            'question' => 'Delivery kahan kahan hoti hai?',
            'answer' => 'Hum Latifabad aur Qasimabad mein delivery karte hain.',
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ali Khan',
            'phone' => '+923004445566',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => (string) $business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('fake-managed-model');
        $mockClient->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(
                null,
                [
                    new AiToolCallDTO('Business_Info', [], 'call_biz_info_1'),
                    new AiToolCallDTO('Search_Knowledge', ['query' => 'delivery'], 'call_search_know_1'),
                ],
                null,
                'fake_provider',
                'fake-managed-model'
            ),
            new AiLlmResponse(
                'Hum Latifabad mein delivery karte hain, fee PKR 150 hai.',
                [],
                null,
                'fake_provider',
                'fake-managed-model'
            ),
        );

        $this->app->instance(AiLlmClient::class, $mockClient);

        $incomingMsg = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Delivery charges aur timing kya hai?',
            'status' => 'received',
        ]);

        $engine = app(ChatbotEngine::class);
        $job = new ProcessConversationMessage((string) $conversation->id, (string) $incomingMsg->id);
        $job->handle($engine);

        // Verify tool traces for Business_Info and Search_Knowledge
        $aiRun = AiRun::where('conversation_id', $conversation->id)->where('message_id', $incomingMsg->id)->first();
        $this->assertNotNull($aiRun);

        $bizInfoTrace = AiToolCall::where('ai_run_id', $aiRun->id)->where('tool_name', 'Business_Info')->first();
        $this->assertNotNull($bizInfoTrace);
        $this->assertSame('success', $bizInfoTrace->status);
        $this->assertSame('Food Corner Fixture', $bizInfoTrace->output['name']);

        $knowTrace = AiToolCall::where('ai_run_id', $aiRun->id)->where('tool_name', 'Search_Knowledge')->first();
        $this->assertNotNull($knowTrace);
        $this->assertSame('success', $knowTrace->status);

        // Verify outbound message
        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('Latifabad', $outbound->content);
        $this->assertStringContainsString('150', $outbound->content);
    }

    public function test_simulated_e2e_strict_tenant_isolation_in_tools_and_outbound(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $tenantA = Business::create([
            'name' => 'Tenant Alpha',
            'slug' => 'tenant-alpha',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
        ]);
        $this->createValidBillingSetting($tenantA->id);

        $tenantB = Business::create([
            'name' => 'Tenant Beta',
            'slug' => 'tenant-beta',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
        ]);
        $this->createValidBillingSetting($tenantB->id);

        WhatsAppConnection::create(['business_id' => $tenantA->id, 'session_id' => (string) $tenantA->id, 'status' => 'connected', 'transport' => 'baileys']);
        WhatsAppConnection::create(['business_id' => $tenantB->id, 'session_id' => (string) $tenantB->id, 'status' => 'connected', 'transport' => 'baileys']);

        $catA = MenuCategory::create(['business_id' => $tenantA->id, 'name' => 'Alpha Specials']);
        $itemA = MenuItem::create(['business_id' => $tenantA->id, 'category_id' => $catA->id, 'name' => 'Special Karahi', 'price' => 1200, 'is_available' => true]);

        $catB = MenuCategory::create(['business_id' => $tenantB->id, 'name' => 'Beta Specials']);
        $itemB = MenuItem::create(['business_id' => $tenantB->id, 'category_id' => $catB->id, 'name' => 'Special Karahi', 'price' => 2500, 'is_available' => true]);

        $custA = Customer::create(['business_id' => $tenantA->id, 'name' => 'Customer Alpha', 'phone' => '+923007778899']);
        $custB = Customer::create(['business_id' => $tenantB->id, 'name' => 'Customer Beta', 'phone' => '+923008889900']);

        $convA = Conversation::create(['business_id' => $tenantA->id, 'customer_id' => $custA->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai']);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('fake-managed-model');
        $mockClient->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(
                null,
                [new AiToolCallDTO('Search_Catalog', ['query' => 'Special Karahi'], 'call_search_iso_1')],
                null,
                'fake_provider',
                'fake-managed-model'
            ),
            new AiLlmResponse(
                'Special Karahi price is PKR 1,200.',
                [],
                null,
                'fake_provider',
                'fake-managed-model'
            ),
        );

        $this->app->instance(AiLlmClient::class, $mockClient);

        $msgA = Message::create([
            'business_id' => $tenantA->id,
            'conversation_id' => $convA->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Special Karahi kitne ki hai?',
            'status' => 'received',
        ]);

        $engine = app(ChatbotEngine::class);
        $job = new ProcessConversationMessage((string) $convA->id, (string) $msgA->id);
        $job->handle($engine);

        // Verify tool trace only retrieved Tenant A price (1200), not Tenant B (2500)
        $aiRun = AiRun::where('conversation_id', $convA->id)->first();
        $this->assertNotNull($aiRun);
        $this->assertSame((string) $tenantA->id, (string) $aiRun->business_id);

        $toolCall = AiToolCall::where('ai_run_id', $aiRun->id)->where('tool_name', 'Search_Catalog')->first();
        $this->assertNotNull($toolCall);
        $this->assertSame(1200, $toolCall->output['items'][0]['price']);
        $this->assertNotSame(2500, $toolCall->output['items'][0]['price']);

        // Outbound message belongs to Tenant A only
        $outbound = Message::where('conversation_id', $convA->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertSame((string) $tenantA->id, (string) $outbound->business_id);

        // Queue dispatch only for Customer Alpha phone
        Queue::assertPushed(SendWhatsAppMessage::class, function ($job) use ($tenantA) {
            return $job->businessId === (string) $tenantA->id
                && str_contains($job->toPhone, '923007778899')
                && ! str_contains($job->toPhone, '923008889900');
        });
    }

    public function test_simulated_e2e_fallback_behavior_and_system_alert_on_ai_failure(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $business = Business::create([
            'name' => 'Error Test Kitchen',
            'slug' => 'error-test-kitchen',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
        ]);
        $this->createValidBillingSetting($business->id);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test User',
            'phone' => '+923001234567',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => (string) $business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('fake-managed-model');
        $mockClient->method('generateContent')->willThrowException(new \RuntimeException('Downstream model connection timed out'));

        $this->app->instance(AiLlmClient::class, $mockClient);

        $incomingMsg = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello, can you take my order?',
            'status' => 'received',
        ]);

        $engine = app(ChatbotEngine::class);
        $job = new ProcessConversationMessage((string) $conversation->id, (string) $incomingMsg->id);
        $job->handle($engine);

        // 1. Conversation marked as needs_attention
        $conversation->refresh();
        $this->assertSame('needs_attention', $conversation->ai_status);

        // 2. System Alert message created
        $systemAlert = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', 'system')
            ->first();
        $this->assertNotNull($systemAlert);
        $this->assertStringContainsString('SYSTEM ALERT', $systemAlert->content);

        // 3. Customer fallback message created and dispatched
        $fallbackMsg = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->first();
        $this->assertNotNull($fallbackMsg);
        $this->assertStringContainsString('Maazrat, thora technical issue aaya hai', $fallbackMsg->content);

        Queue::assertPushed(SendWhatsAppMessage::class, function ($job) use ($business) {
            return $job->businessId === (string) $business->id
                && str_contains($job->content, 'technical issue');
        });
    }

    public function test_catalog_search_measures_alias_typo_availability_and_tenant_boundaries(): void
    {
        $business = Business::create(['name' => 'Catalog Fixture', 'slug' => 'catalog-fixture', 'type' => 'restaurant', 'plan' => 'Pro']);
        $otherBusiness = Business::create(['name' => 'Other Fixture', 'slug' => 'other-fixture', 'type' => 'restaurant', 'plan' => 'Pro']);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Main']);
        $otherCategory = MenuCategory::create(['business_id' => $otherBusiness->id, 'name' => 'Other']);
        $biryani = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Chicken Biryani', 'price' => 420, 'is_available' => true, 'aliases' => ['biryani rice']]);
        $zinger = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Crispy Zinger Fillet', 'price' => 550, 'is_available' => true]);
        $unavailable = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Unavailable Kebab', 'price' => 300, 'is_available' => false]);
        MenuItem::create(['business_id' => $otherBusiness->id, 'category_id' => $otherCategory->id, 'name' => 'Other Tenant Biryani', 'price' => 999, 'is_available' => true]);
        MenuItemVariant::create(['business_id' => $business->id, 'item_id' => $biryani->id, 'menu_item_id' => $biryani->id, 'name' => 'Regular', 'price_override' => 420, 'is_available' => true]);
        MenuItemAddOn::create(['business_id' => $business->id, 'item_id' => $biryani->id, 'menu_item_id' => $biryani->id, 'name' => 'Raita', 'price' => 50, 'is_available' => true]);

        $catalog = app(CatalogSearchService::class);
        $this->assertSame('Chicken Biryani', $catalog->search((string) $business->id, 'biryni')[0]['name']);
        $this->assertSame('Crispy Zinger Fillet', $catalog->search((string) $business->id, 'zinger filet')[0]['name']);
        $this->assertFalse($catalog->search((string) $business->id, 'Unavailable Kebab')[0]['is_available']);
        $this->assertSame('Chicken Biryani', $catalog->search((string) $business->id, 'biryani rice')[0]['name']);
        $tenantScopedNames = array_column($catalog->search((string) $business->id, 'Other Tenant Biryani'), 'name');
        $this->assertNotContains('Other Tenant Biryani', $tenantScopedNames);
        $this->assertSame('Chicken Biryani', $catalog->browse((string) $business->id)['categories'][0]['items'][0]['name']);
    }

    public function test_deal_price_and_availability_verification(): void
    {
        $business = Business::create(['name' => 'Deals Test', 'slug' => 'deals-test', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        MenuDeal::create(['business_id' => $business->id, 'name' => 'Family Feast Deal', 'price' => 1999, 'is_available' => true]);
        MenuDeal::create(['business_id' => $business->id, 'name' => 'Unavailable Midnight Deal', 'price' => 1499, 'is_available' => false]);

        $validator = new CatalogFactualValidator;

        // 1. Valid deal and canonical price passes
        $validRes = $validator->validate('Aap Family Feast Deal PKR 1,999 mein order kar sakte hain.', 'Deals kya hain?', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']);
        $this->assertSame([], $validRes['violations']);
        $this->assertTrue($validRes['is_valid']);
        $this->assertSame('verified', $validRes['status']);

        // 2. Unavailable deal claimed as available is repaired
        $unavailRes = $validator->validate('Unavailable Midnight Deal is available today.', 'Midnight deal hai?', ['business_id' => (string) $business->id, 'target_language' => 'english']);
        $this->assertFalse($unavailRes['is_valid']);
        $this->assertSame('repaired', $unavailRes['status']);
        $this->assertStringContainsString('currently unavailable', $unavailRes['reply']);
    }

    public function test_valid_negative_refusal_is_not_replaced(): void
    {
        $business = Business::create(['name' => 'Refusal Test', 'slug' => 'refusal-test', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'Main']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Chicken Biryani', 'price' => 400, 'is_available' => true]);

        $validator = new CatalogFactualValidator;

        // Model correctly tells customer that absent item is not available - should not be marked unsupported_item
        $refusalReply = 'Maazrat, Mutton BBQ Plate hamare menu par shamil nahi hai.';
        $res = $validator->validate($refusalReply, 'Mutton BBQ Plate hai?', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']);
        $this->assertTrue($res['is_valid']);
        $this->assertSame('verified', $res['status']);
        $this->assertSame($refusalReply, $res['reply']);
    }

    public function test_committed_order_transactional_response_is_preserved(): void
    {
        $business = Business::create(['name' => 'Tx Test', 'slug' => 'tx-test', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        $txReply = 'Aap ka order #1088 confirm ho gaya hai. Total bill PKR 1,450 hai.';
        $toolTraces = [
            ['tool' => 'Create_Order', 'result' => ['success' => true, 'order_id' => '1088', 'status' => 'confirmed', 'total' => 1450]],
        ];

        $res = $validator->validate($txReply, 'Order confirm karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);
        $this->assertTrue($res['is_valid']);
        $this->assertSame('verified_transactional', $res['status']);
        $this->assertSame($txReply, $res['reply']);
    }

    public function test_recommendation_intent_tm_btao_koi_acha_catches_invented_item(): void
    {
        $business = Business::create(['name' => 'Rec Test', 'slug' => 'rec-test', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'Main']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Chicken Biryani', 'price' => 420, 'is_available' => true]);

        $validator = new CatalogFactualValidator;
        // Customer uses informal Roman Urdu: "tm btao koi acha?"
        // Reply invents "Special Malai Boti" which does NOT exist in catalog
        $hallucinatedReply = 'Aap Special Malai Boti try kar sakte hain PKR 850 mein.';
        $res = $validator->validate($hallucinatedReply, 'tm btao koi acha?', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        $this->assertStringNotContainsString('Special Malai Boti', $res['reply']);
        $this->assertStringContainsString('Chicken Biryani', $res['reply']);
    }

    public function test_affirmative_fictional_item_inquiry_is_detected_and_repaired(): void
    {
        $business = Business::create(['name' => 'Affirm Test', 'slug' => 'affirm-test', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'Main']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Chicken Biryani', 'price' => 420, 'is_available' => true]);

        $validator = new CatalogFactualValidator;
        // Customer asks about fictional item, and model affirms it is available
        $hallucinatedReply = 'Haan, Mutton BBQ Plate PKR 1,200 mein available hai.';
        $res = $validator->validate($hallucinatedReply, 'Mutton BBQ Plate hai?', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        $this->assertStringNotContainsString('Mutton BBQ Plate PKR 1,200', $res['reply']);
        $this->assertStringContainsString('hamare menu par shamil nahi hai', $res['reply']);
    }

    public function test_multi_item_local_claim_span_does_not_cross_contaminate_availability(): void
    {
        $business = Business::create(['name' => 'Span Test', 'slug' => 'span-test', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'Main']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Chicken Biryani', 'price' => 400, 'is_available' => true]);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Unavailable Kebab', 'price' => 300, 'is_available' => false]);

        $validator = new CatalogFactualValidator;
        // Accurate multi-item statement: Biryani is available, Kebab is sold out
        $multiItemReply = 'Chicken Biryani is available for PKR 400. However, Unavailable Kebab is currently sold out and unavailable.';
        $res = $validator->validate($multiItemReply, 'Biryani and Kebab status?', ['business_id' => (string) $business->id, 'target_language' => 'english']);

        $this->assertTrue($res['is_valid'], 'Multi-item reply should be valid when each item claim matches its own availability');
        $this->assertSame('verified', $res['status']);
        $this->assertSame($multiItemReply, $res['reply']);
    }

    public function test_price_correction_does_not_corrupt_unrelated_delivery_fee_or_other_numbers(): void
    {
        $business = Business::create(['name' => 'Fee Test', 'slug' => 'fee-test', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'Main']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Chicken Biryani', 'price' => 400, 'is_available' => true]);

        $validator = new CatalogFactualValidator;
        // Model stated wrong Biryani price 250 (actual is 400), but delivery fee is also 250
        $reply = 'Chicken Biryani price is PKR 250. Delivery fee to your area is PKR 250.';
        $res = $validator->validate($reply, 'Biryani price and delivery?', ['business_id' => (string) $business->id, 'target_language' => 'english']);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        // Biryani price should be corrected to 400, BUT delivery fee should STAY 250!
        $this->assertStringContainsString('Chicken Biryani', $res['reply']);
        $this->assertStringContainsString('400', $res['reply']);
        $this->assertStringContainsString('Delivery fee to your area is PKR 250', $res['reply']);
    }

    public function test_create_order_authoritative_transactional_contract_enforcement(): void
    {
        $business = Business::create(['name' => 'Tx Contract', 'slug' => 'tx-contract', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        // Model hallucinates wrong total and order number despite tool output
        $hallucinatedTxReply = 'Order #9999 place ho gaya hai! Total PKR 5,000 ban gaya hai.';
        $toolTraces = [
            ['tool' => 'Create_Order', 'result' => ['success' => true, 'order_id' => '1042', 'total' => 850, 'status' => 'confirmed']],
        ];

        $res = $validator->validate($hallucinatedTxReply, 'Order confirm karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);

        // Validator must enforce authoritative tool contract values
        $this->assertStringNotContainsString('9999', $res['reply']);
        $this->assertStringNotContainsString('5,000', $res['reply']);
        $this->assertStringContainsString('1042', $res['reply']);
        $this->assertStringContainsString('850', $res['reply']);
    }

    public function test_missing_tenant_context_fails_closed_never_verified_synthetic(): void
    {
        $validator = new CatalogFactualValidator;

        // Missing business_id on factual menu claim must fail closed, NOT pass as verified
        $res = $validator->validate('Aap Special Burger PKR 500 mein le sakte hain.', 'Special Burger?', ['target_language' => 'romanUrdu']);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('rejected_missing_tenant', $res['status']);
    }

    public function test_final_confirmation_required_state_lifecycle_prevents_premature_confirmation(): void
    {
        $business = Business::create(['name' => 'Checkout Biz', 'slug' => 'checkout-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        $confirmationRequiredResult = [
            'success' => false,
            'error' => 'FINAL_CONFIRMATION_REQUIRED',
            'confirmation_required' => true,
            'snapshot_id' => 'snap-987',
            'subtotal' => 1000,
            'delivery_fee' => 150,
            'discount' => 0,
            'total' => 1150,
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'message' => 'Please confirm order summary with customer before calling Create_Order.',
        ];

        $toolTraces = [
            ['tool' => 'Create_Order', 'result' => $confirmationRequiredResult],
        ];

        // 1. Premature confirmation: Model falsely claims order was placed
        $prematureReply = 'Order place ho gaya hai! Order #1234 receive ho gaya.';
        $prematureRes = $validator->validate($prematureReply, 'Mera order kar dein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);

        $this->assertFalse($prematureRes['is_valid']);
        $this->assertSame('premature_confirmation_rejected', $prematureRes['status']);
        $this->assertContains('premature_order_confirmation_before_explicit_consent', $prematureRes['violations']);
        $this->assertSame('', $prematureRes['reply']);

        // 2. Legitimate prompt: Model properly asks for explicit customer confirmation
        $validPrompt = 'Aap ka order summary: Subtotal PKR 1,000 aur Delivery PKR 150 mila kar Total PKR 1,150 hai. Kya main aap ka order confirm kar doon?';
        $validRes = $validator->validate($validPrompt, 'Mera order kar dein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);

        $this->assertTrue($validRes['is_valid']);
        $this->assertSame('verified_awaiting_confirmation', $validRes['status']);
        $this->assertSame([], $validRes['violations']);
    }

    public function test_uncommitted_cart_mutation_cannot_be_claimed_as_success(): void
    {
        $business = Business::create(['name' => 'Cart Biz', 'slug' => 'cart-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        // Add_To_Cart returned failure/clarification required
        $failedCartResult = [
            'success' => false,
            'clarification_required' => true,
            'error' => 'VARIANT_SELECTION_REQUIRED',
            'message' => 'Chicken Biryani has multiple sizes (Regular, Large). Please ask customer which variant they prefer.',
        ];

        $toolTraces = [
            ['tool' => 'Add_To_Cart', 'result' => $failedCartResult],
        ];

        // Model hallucinates that the item was successfully added to cart
        $fictionalSuccessReply = 'Chicken Biryani cart mein add kar di hai! Abhi tak ka total PKR 400.';
        $res = $validator->validate($fictionalSuccessReply, 'Biryani add karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        $this->assertContains('uncommitted_cart_mutation_claimed_as_success', $res['violations']);
        $this->assertStringContainsString('Chicken Biryani has multiple sizes', $res['reply']);
    }

    public function test_create_order_prefers_customer_facing_order_number_over_internal_uuid(): void
    {
        $business = Business::create(['name' => 'Number Biz', 'slug' => 'number-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        $toolTraces = [
            [
                'tool' => 'Create_Order',
                'result' => [
                    'success' => true,
                    'order_id' => 'c8a24567-e89b-12d3-a456-426614174000', // Internal DB UUID
                    'order_number' => 'OP-0042', // Customer-facing atomic order number
                    'status' => 'new',
                    'total' => 1250,
                ],
            ],
        ];

        // Candidate mentions wrong order number or uuid
        $reply = 'Aap ka order #c8a24567-e89b-12d3-a456-426614174000 confirm ho gaya hai. Total bill PKR 1,250 hai.';
        $res = $validator->validate($reply, 'Order confirm karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);

        $this->assertTrue($res['is_valid']);
        $this->assertSame('verified_transactional', $res['status']);
        $this->assertStringContainsString('OP-0042', $res['reply']);
        $this->assertStringNotContainsString('c8a24567-e89b-12d3-a456-426614174000', $res['reply']);
    }

    public function test_model_and_tool_args_cannot_override_canonical_database_truth(): void
    {
        $business = Business::create(['name' => 'Canonical Biz', 'slug' => 'canonical-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'Main']);
        MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $cat->id,
            'name' => 'Chicken Biryani',
            'price' => 450, // Canonical database price
            'is_available' => true,
        ]);

        $validator = new CatalogFactualValidator;

        // Model hallucinates price 200, which does not match DB price 450
        $hallucinatedReply = 'Chicken Biryani available hai aur price PKR 200 hai.';
        $res = $validator->validate($hallucinatedReply, 'Biryani price?', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu']);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        $this->assertContains('incorrect_price:Chicken Biryani (claimed: 200, actual: 450)', $res['violations']);
        $this->assertStringContainsString('450', $res['reply']);
        $this->assertStringNotContainsString('200', $res['reply']);
    }

    public function test_create_order_with_missing_or_false_success_cannot_claim_order_was_placed(): void
    {
        $business = Business::create(['name' => 'Failed Order Biz', 'slug' => 'failed-order-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        // Tool trace with success: false (e.g. general failure or uncommitted state)
        $failedToolTraces = [
            [
                'tool' => 'Create_Order',
                'result' => [
                    'success' => false,
                    'error' => 'DATABASE_LOCK_TIMEOUT',
                    'message' => 'Internal deadlock detected in orders table',
                ],
            ],
        ];

        // Model hallucinates order success
        $hallucinatedReply = 'Aap ka order confirm ho gaya hai! Order #9999 receive ho gaya.';
        $res = $validator->validate($hallucinatedReply, 'Mera order kar dein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $failedToolTraces);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        $this->assertStringNotContainsString('Internal deadlock', $res['reply']); // Never leak raw internal exception
        $this->assertStringNotContainsString('9999', $res['reply']);
        $this->assertStringContainsString('order process nahi ho saka', $res['reply']);
    }

    public function test_successful_order_preserves_order_number_and_independent_financial_fields(): void
    {
        $business = Business::create(['name' => 'Order Num Biz', 'slug' => 'order-num-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        $committedResult = [
            'success' => true,
            'order_id' => '0192e2b3-7649-7230-9b43-ef8912345678',
            'order_number' => 'OP-1088',
            'subtotal' => 800,
            'delivery_fee' => 150,
            'total' => 950,
            'payment_method' => 'cod',
            'status' => 'confirmed',
        ];

        $toolTraces = [
            ['tool' => 'Create_Order', 'result' => $committedResult],
        ];

        // Model hallucinates wrong total 1500 and wrong order number 5555, while delivery fee is 150
        $hallucinatedReply = 'Aap ka order #5555 confirm ho gaya hai. Subtotal PKR 800 aur Delivery PKR 150 mila kar total PKR 1,500 hai.';
        $res = $validator->validate($hallucinatedReply, 'Order confirm karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);

        $this->assertTrue($res['is_valid']);
        $this->assertSame('verified_transactional', $res['status']);
        $this->assertStringContainsString('OP-1088', $res['reply']);
        $this->assertStringNotContainsString('0192e2b3-7649-7230-9b43-ef8912345678', $res['reply']);
        $this->assertStringNotContainsString('#5555', $res['reply']);
        // Delivery fee 150 must NOT be corrupted when total is repaired to 950
        $this->assertStringContainsString('150', $res['reply']);
        $this->assertStringContainsString('950', $res['reply']);
    }

    public function test_empty_db_catalog_cannot_be_populated_using_tool_responses_or_model_arguments(): void
    {
        $business = Business::create(['name' => 'Empty Biz', 'slug' => 'empty-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        // Tool trace returned synthetic items or text menu, but DB has 0 items
        $syntheticToolTraces = [
            [
                'tool' => 'Search_Catalog',
                'args' => ['query' => 'biryani'],
                'result' => [
                    'items' => [
                        ['id' => 'fake-1', 'name' => 'Fictional Biryani', 'price' => 500, 'is_available' => true],
                    ],
                    'text_menu' => '• Fictional Biryani - PKR 500',
                ],
            ],
        ];

        $reply = 'Ji bilkul, Fictional Biryani PKR 500 mein available hai.';
        $res = $validator->validate($reply, 'Biryani hai?', ['business_id' => (string) $business->id, 'target_language' => 'english'], $syntheticToolTraces);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('Our menu is currently unavailable.', $res['reply']);
    }

    public function test_status_new_with_missing_or_false_success_cannot_authorize_order_confirmation(): void
    {
        $business = Business::create(['name' => 'Status Only Biz', 'slug' => 'status-only-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        // Tool trace contains status: 'new' and order_number, but missing success or success: false
        $unauthorizedToolTraces = [
            [
                'tool' => 'Create_Order',
                'result' => [
                    'status' => 'new',
                    'order_id' => '0192e2b3-7649-7230-9b43-ef8912345678',
                    'order_number' => 'OP-9999',
                    'total' => 1200,
                    // Note: 'success' is explicitly omitted / missing
                ],
            ],
        ];

        $hallucinatedReply = 'Aap ka order #OP-9999 confirm ho gaya hai. Total bill PKR 1,200 hai.';
        $res = $validator->validate($hallucinatedReply, 'Order confirm karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $unauthorizedToolTraces);

        $this->assertFalse($res['is_valid']);
        $this->assertSame('repaired', $res['status']);
        $this->assertContains('uncommitted_order_claimed_as_placed', $res['violations']);
        $this->assertStringContainsString('Is waqt order confirm nahi ho saka', $res['reply']);
    }

    public function test_add_to_cart_mutation_enforces_canonical_items_prices_and_totals(): void
    {
        $business = Business::create(['name' => 'Cart Fact Biz', 'slug' => 'cart-fact-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $cat = MenuCategory::create(['business_id' => $business->id, 'name' => 'Main']);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $cat->id, 'name' => 'Chicken Biryani', 'price' => 380, 'is_available' => true]);
        MenuItemVariant::create(['business_id' => $business->id, 'item_id' => $item->id, 'menu_item_id' => $item->id, 'name' => 'Regular', 'price_override' => 380, 'is_available' => true]);
        MenuItemAddOn::create(['business_id' => $business->id, 'item_id' => $item->id, 'menu_item_id' => $item->id, 'name' => 'Extra Raita', 'price' => 50, 'is_available' => true]);

        $validator = new CatalogFactualValidator;

        // 1. Tool added Chicken Biryani, but model reply hallucinates unsupported Mutton BBQ Plate
        $toolTraces1 = [
            [
                'tool' => 'Add_To_Cart',
                'result' => [
                    'success' => true,
                    'added_item' => [
                        'name' => 'Chicken Biryani',
                        'variant' => 'Regular',
                        'add_ons' => ['Extra Raita'],
                        'unit_price' => 380,
                    ],
                    'total' => 430,
                ],
            ],
        ];

        $hallucinatedReply = 'Mutton BBQ Plate PKR 1,200 cart mein add kar diya gaya hai.';
        $res1 = $validator->validate($hallucinatedReply, 'Biryani add karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces1);

        $this->assertFalse($res1['is_valid']);
        $this->assertSame('repaired', $res1['status']);
        $this->assertStringNotContainsString('Mutton BBQ Plate', $res1['reply']);
        $this->assertStringContainsString('Chicken Biryani', $res1['reply']);
        $this->assertStringContainsString('430', $res1['reply']);

        // 2. Legitimate variant and add-on confirmation is preserved, while wrong total is corrected
        $replyWithWrongTotal = 'Chicken Biryani (Regular) with Extra Raita add kar diya hai. Total bill PKR 1,500 hai.';
        $res2 = $validator->validate($replyWithWrongTotal, 'Biryani regular raita ke sath add karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces1);

        $this->assertFalse($res2['is_valid']);
        $this->assertSame('repaired', $res2['status']);
        $this->assertContains('incorrect_cart_total (claimed: 1500, actual: 430)', $res2['violations']);
        $this->assertStringContainsString('Chicken Biryani (Regular)', $res2['reply']);
        $this->assertStringContainsString('Extra Raita', $res2['reply']);
        $this->assertStringContainsString('430', $res2['reply']);
        $this->assertStringNotContainsString('1,500', $res2['reply']);
    }

    public function test_create_order_awaiting_receipt_enforces_pending_payment_verification_semantics(): void
    {
        $business = Business::create(['name' => 'Online Pay Biz', 'slug' => 'online-pay-biz', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $validator = new CatalogFactualValidator;

        $onlinePendingResult = [
            'success' => true,
            'order_id' => '0192e2b3-7649-7230-9b43-ef8912345678',
            'order_number' => 'OP-2048',
            'subtotal' => 1000,
            'delivery_fee' => 150,
            'total' => 1150,
            'payment_method' => 'easypaisa',
            'payment_status' => 'awaiting_receipt',
            'requires_receipt' => true,
        ];

        $toolTraces = [
            ['tool' => 'Create_Order', 'result' => $onlinePendingResult],
        ];

        // 1. Model falsely claims payment is already verified / settled
        $fictionalPaidReply = 'Aap ki payment verify ho gayi hai! Order #OP-2048 confirm ho gaya.';
        $res1 = $validator->validate($fictionalPaidReply, 'Order confirm karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);

        $this->assertFalse($res1['is_valid']);
        $this->assertSame('repaired', $res1['status']);
        $this->assertContains('payment_receipt_verification_required', $res1['violations']);
        $this->assertStringContainsString('OP-2048', $res1['reply']);
        $this->assertStringContainsString('1,150', $res1['reply']);
        $this->assertStringContainsString('Payment verification pending hai', $res1['reply']);
        $this->assertStringContainsString('receipt/screenshot share karein', $res1['reply']);

        // 2. Model properly asks customer for receipt verification
        $validReceiptPrompt = 'Aap ka order #OP-2048 receive ho gaya hai (Total: PKR 1,150 via EASYPAISA). Barah-e-karam payment receipt share karein.';
        $res2 = $validator->validate($validReceiptPrompt, 'Order confirm karein', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $toolTraces);

        $this->assertTrue($res2['is_valid']);
        $this->assertSame('verified_transactional', $res2['status']);
        $this->assertSame([], $res2['violations']);

        // 3. Valid server-generated JazzCash confirmation with slash wording and authoritative account details
        $business->update([
            'metadata' => [
                'payment_settings' => [
                    'jazzcash' => [
                        'enabled' => true,
                        'account_title' => 'Crispy Crust',
                        'account_number' => '03001234567',
                    ],
                ],
            ],
        ]);
        $jazzResult = [
            'success' => true,
            'order_id' => '0192e2b3-7649-7230-9b43-ef8912345679',
            'order_number' => 'OP-2049',
            'subtotal' => 600,
            'delivery_fee' => 120,
            'total' => 720,
            'payment_method' => 'jazzcash',
            'payment_status' => 'awaiting_receipt',
            'requires_receipt' => true,
        ];
        $jazzTraces = [['tool' => 'Create_Order', 'result' => $jazzResult]];

        $validJazzReply = "Order OP-2049 note ho gaya hai! Total: 720 PKR.\n\n"
            ."JazzCash Account Details:\nAccount Title: Crispy Crust\nAccount Number: 03001234567\n\n"
            ."Payment ke baad receipt/screenshot bhej dein.\n"
            .'Payment verify hone ke baad order confirm hoga.';
        $res3 = $validator->validate($validJazzReply, 'Krdo', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $jazzTraces);

        $this->assertTrue($res3['is_valid']);
        $this->assertSame('verified_transactional', $res3['status']);
        $this->assertSame([], $res3['violations']);
        $this->assertStringContainsString('Crispy Crust', $res3['reply']);
        $this->assertStringContainsString('03001234567', $res3['reply']);

        // 4. Fabricated account number rejected / repaired to authoritative
        $fakeAccReply = "Order OP-2049 note ho gaya hai! Total: 720 PKR.\n\n"
            ."JazzCash Account Details:\nAccount Title: Crispy Crust\nAccount Number: 03999999999\n\n"
            ."Payment ke baad receipt/screenshot bhej dein.\n"
            .'Payment verify hone ke baad order confirm hoga.';
        $res4 = $validator->validate($fakeAccReply, 'Krdo', ['business_id' => (string) $business->id, 'target_language' => 'romanUrdu'], $jazzTraces);

        $this->assertFalse($res4['is_valid']);
        $this->assertSame('repaired', $res4['status']);
        $this->assertContains('fabricated_payment_account_number', $res4['violations']);
        $this->assertStringContainsString('03001234567', $res4['reply']);
        $this->assertStringNotContainsString('03999999999', $res4['reply']);
    }
}



