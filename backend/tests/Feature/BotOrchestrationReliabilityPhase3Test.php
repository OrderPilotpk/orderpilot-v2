<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BotOrchestrationReliabilityPhase3Test extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private WhatsAppConnection $connection;
    private MenuItem $biryani;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Phase 3 Orchestration Fixture',
            'slug' => 'phase-3-fixture',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'metadata' => [
                'ai_enabled' => true,
                'allow_human_takeover' => true,
                'features' => [
                    'order_placement' => true,
                    'catalog_sync' => true,
                    'ai_bot' => true,
                    'baileys_gateway' => true,
                ],
                'delivery_fee' => 150,
                'payment_settings' => [
                    'cod_enabled' => true,
                ],
            ],
        ]);

        BusinessAiBillingSetting::create([
            'business_id' => $this->business->id,
            'billing_type' => BusinessAiBillingSetting::BILLING_TYPE_POSTPAID,
            'currency' => 'PKR',
            'managed_fee_mode' => BusinessAiBillingSetting::FEE_MODE_GLOBAL,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Ali Khan',
            'phone' => '+923009988776',
            'whatsapp_jid' => '923009988776@s.whatsapp.net',
            'delivery_address' => 'Clifton Block 2, Karachi',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
            'metadata' => [],
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => (string) $this->business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $cat = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Main Courses']);
        $this->biryani = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $cat->id,
            'name' => 'Chicken Biryani',
            'price' => 380,
            'is_available' => true,
            'aliases' => ['biryani'],
        ]);
    }

    /**
     * Scenario 1: Rapid incoming messages (hello, ??, bol) -> latest eligible message answered.
     */
    public function test_scenario_1_rapid_inbound_messages_latest_answered_without_silent_drop(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'hello',
            'status' => 'received',
            'message_type' => 'text',
            'created_at' => now()->subSeconds(2),
        ]);

        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '??',
            'status' => 'received',
            'message_type' => 'text',
            'created_at' => now()->subSecond(),
        ]);

        $msg3 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'bol',
            'status' => 'received',
            'message_type' => 'text',
            'created_at' => now(),
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('gemini-2.5-flash');
        $mockClient->method('generateContent')->willReturn(
            new AiLlmResponse('Ji Janab! BarBQ Tonight mein khushamdeed. Main aap ki kya madad kar sakta hoon?', [], null, 200, 'gemini')
        );
        $this->app->instance(AiLlmClient::class, $mockClient);

        // Process the latest message
        $job = new ProcessConversationMessage($this->conversation->id, $msg3->id);
        $job->handle($this->app->make(NativeChatbotEngine::class));

        $outboundMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->first();

        $this->assertNotNull($outboundMsg, 'Latest eligible message must receive an outbound AI reply.');
        $this->assertEquals('queued', $outboundMsg->status);
        $this->assertEquals((string) $msg3->id, $outboundMsg->metadata['source_message_id'] ?? null);
        $this->assertStringContainsString('khushamdeed', $outboundMsg->content);

        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    /**
     * Scenario 2: Older stale reply suppressed; newest reply remains intact.
     */
    public function test_scenario_2_older_stale_turn_suppression_keeps_newest_reply(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $olderMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'menu dikhao',
            'status' => 'received',
            'message_type' => 'text',
            'created_at' => now()->subSeconds(5),
        ]);

        // Newer message arrives immediately after
        $newerMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '1 biryani krdo',
            'status' => 'received',
            'message_type' => 'text',
            'created_at' => now(),
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('gemini-2.5-flash');
        $mockClient->method('generateContent')->willReturn(
            new AiLlmResponse('1 Chicken Biryani add ho gayi hai.', [], null, 200, 'gemini')
        );
        $this->app->instance(AiLlmClient::class, $mockClient);

        // Process older turn - should be suppressed because a newer inbound message exists
        $olderJob = new ProcessConversationMessage($this->conversation->id, $olderMsg->id);
        $olderJob->handle($this->app->make(NativeChatbotEngine::class));

        // Verify zero replies for older message
        $olderReply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $olderMsg->id)
            ->first();
        $this->assertNull($olderReply, 'Stale older turn must not dispatch a reply.');

        // Now process newer turn
        $newerJob = new ProcessConversationMessage($this->conversation->id, $newerMsg->id);
        $newerJob->handle($this->app->make(NativeChatbotEngine::class));

        $newerReply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $newerMsg->id)
            ->first();
        $this->assertNotNull($newerReply, 'Newest turn must receive a valid reply.');
    }

    /**
     * Scenario 3: Provider timeout/error -> proper safe fallback or explicit staff attention state.
     */
    public function test_scenario_3_provider_error_dispatches_safe_fallback_without_silent_hang(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'kya haal hai',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('gemini-2.5-flash');
        $mockClient->method('generateContent')->willThrowException(new \RuntimeException('Provider timeout 504 Gateway Timeout'));
        $this->app->instance(AiLlmClient::class, $mockClient);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $job->handle($this->app->make(NativeChatbotEngine::class));

        $fallbackMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->first();

        $this->assertNotNull($fallbackMsg, 'A safe deterministic fallback message must be created on provider failure.');
        $this->assertStringContainsString('Maazrat', $fallbackMsg->content);
        $this->assertEquals((string) $msg->id, $fallbackMsg->metadata['source_message_id'] ?? null);
        $this->assertEquals('ai_failure', $fallbackMsg->metadata['error_type'] ?? null);

        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    /**
     * Scenario 4: Missing AI configuration / runtime halt -> staff alert and safe customer notification.
     */
    public function test_scenario_4_missing_ai_configuration_sets_needs_attention_and_alerts(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        // Disable AI on business to simulate configuration halt
        $this->business->update(['ai_enabled' => false]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'hello',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $job->handle($this->app->make(NativeChatbotEngine::class));

        // Conversation state updated
        $freshConv = $this->conversation->fresh();
        $this->assertEquals('needs_attention', $freshConv->ai_status);

        // System alert created for staff
        $systemAlert = Message::where('conversation_id', $this->conversation->id)
            ->where('sender_type', 'system')
            ->where('metadata->is_system_alert', true)
            ->first();
        $this->assertNotNull($systemAlert, 'Staff system alert must be created.');

        // Customer receives polite fallback
        $customerFallback = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->first();
        $this->assertNotNull($customerFallback, 'Customer must receive fallback message.');
    }

    /**
     * Scenario 5: Human takeover activated -> no subsequent autonomous AI reply.
     */
    public function test_scenario_5_human_takeover_activated_blocks_autonomous_ai(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        // Conversation is in human handling mode
        $this->conversation->update([
            'handling_mode' => 'human',
            'ai_status' => 'needs_attention',
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'mujhe staff se baat karni hai',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $job->handle($this->app->make(NativeChatbotEngine::class));

        // Verify zero AI outbound messages generated
        $aiMessages = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->count();

        $this->assertEquals(0, $aiMessages, 'Zero AI messages must be generated when in human handling mode.');
        Queue::assertNothingPushed();
    }

    /**
     * Scenario 6: Queued AI reply still pending when staff takes over -> unsafe send suppressed.
     */
    public function test_scenario_6_queued_ai_reply_suppressed_when_staff_takes_over(): void
    {
        $queuedAiMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client-msg-123',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Aap ka order process ho raha hai.',
            'status' => 'queued',
            'metadata' => [],
        ]);

        // Staff switches conversation to human takeover before queue job executes
        $this->conversation->update([
            'handling_mode' => 'human',
            'ai_status' => 'needs_attention',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $sendJob = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $queuedAiMessage->content,
            ['client_message_id' => 'client-msg-123']
        );

        $sendJob->handle($mockGateway);

        $freshMsg = $queuedAiMessage->fresh();
        $this->assertEquals('failed', $freshMsg->status);
        $this->assertEquals('suppressed_human_takeover', $freshMsg->metadata['failure_reason'] ?? null);
    }

    /**
     * Scenario 7: Staff resumes AI -> next eligible customer turn processes normally.
     */
    public function test_scenario_7_staff_resumes_ai_processes_next_customer_turn(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        // Staff was previously in human mode and now resumes AI
        $this->conversation->update([
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '1 biryani pack kr dein',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('gemini-2.5-flash');
        $mockClient->method('generateContent')->willReturn(
            new AiLlmResponse('1 Chicken Biryani add ho gayi hai.', [], null, 200, 'gemini')
        );
        $this->app->instance(AiLlmClient::class, $mockClient);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $job->handle($this->app->make(NativeChatbotEngine::class));

        $outboundMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->first();

        $this->assertNotNull($outboundMsg, 'Outbound AI message must be dispatched when AI is resumed.');
        $this->assertEquals('queued', $outboundMsg->status);
        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    /**
     * Scenario 8: Retry same inbound message -> no duplicate outbound response or cart mutation.
     */
    public function test_scenario_8_retry_same_inbound_message_is_strictly_idempotent(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 biryani add krdo',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('gemini-2.5-flash');
        $mockClient->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(
                null,
                [new AiToolCallDTO('Add_To_Cart', ['item_id' => 'Chicken Biryani', 'quantity' => 2], 'call_add_1')],
                null,
                200,
                'gemini'
            ),
            new AiLlmResponse(
                '2 Chicken Biryani aap ke cart mein add kar diye gaye hain. Total bill: PKR 760.',
                [],
                null,
                200,
                'gemini'
            )
        );
        $this->app->instance(AiLlmClient::class, $mockClient);

        // First execution
        $job1 = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $job1->handle($this->app->make(NativeChatbotEngine::class));

        $firstOutboundCount = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->count();
        $this->assertEquals(1, $firstOutboundCount);

        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($cart);
        $this->assertEquals(2, $cart->items->sum('quantity'));

        // Retry same execution with same inbound message ID
        $job2 = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $job2->handle($this->app->make(NativeChatbotEngine::class));

        // Verify zero duplicate messages and zero duplicate cart items
        $secondOutboundCount = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->count();
        $this->assertEquals(1, $secondOutboundCount, 'Retry must not produce duplicate outbound messages.');

        $cart->refresh();
        $this->assertEquals(2, $cart->items->sum('quantity'), 'Retry must not double add cart items.');
    }

    /**
     * Scenario 9: Disconnected WhatsApp / missing recipient -> outbound marked failed with traceable reason.
     */
    public function test_scenario_9_disconnected_whatsapp_marks_outbound_failed_traceably(): void
    {
        // Mark connection disconnected
        $this->connection->update(['status' => 'disconnected']);

        $outboundMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client-msg-disc-1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Hello there',
            'status' => 'queued',
            'metadata' => [],
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $sendJob = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $outboundMsg->content,
            ['client_message_id' => 'client-msg-disc-1']
        );

        $sendJob->handle($mockGateway);

        $freshMsg = $outboundMsg->fresh();
        $this->assertEquals('failed', $freshMsg->status);
        $this->assertEquals('whatsapp_disconnected', $freshMsg->metadata['failure_reason'] ?? null);
    }

    public function test_retryable_gateway_failure_preserves_the_original_outbound_message(): void
    {
        $outbound = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client-msg-retryable-1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Retry me',
            'status' => 'queued',
            'metadata' => [],
        ]);

        $gateway = $this->createMock(WhatsAppGateway::class);
        $gateway->expects($this->once())->method('sendMessage')->willReturn([
            'success' => false,
            'retryable' => true,
            'definitive_pre_send' => true,
            'error' => 'temporary upstream outage',
        ]);

        $job = new SendWhatsAppMessage($this->business->id, $this->customer->whatsapp_jid, $outbound->content, [
            'client_message_id' => $outbound->client_message_id,
        ]);

        try {
            $job->handle($gateway);
            $this->fail('A retryable gateway result must release the existing queued job for retry.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Retryable WhatsApp gateway failure', $exception->getMessage());
        }

        $outbound->refresh();
        $this->assertSame('queued', $outbound->status);
        $this->assertSame('gateway_send_retryable_failure', $outbound->metadata['failure_reason']);
        $this->assertSame(1, Message::where('client_message_id', 'client-msg-retryable-1')->count());
    }

    /**
     * Scenario 10: Complete Handoff Lifecycle:
     * - Switches handling_mode to human.
     * - Exactly one staff system alert created (deduplicated).
     * - Exactly one customer handoff acknowledgement queued.
     * - SendWhatsAppMessage permits transport for specifically identified handoff acknowledgement.
     * - Other non-handoff queued AI replies remain strictly suppressed.
     * - Retry generates no duplicate customer acknowledgement.
     * - Staff resume restores normal AI processing.
     */
    public function test_scenario_10_handoff_lifecycle_acknowledgement_and_suppression(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'I want to speak with a human manager',
            'status' => 'received',
            'message_type' => 'text',
            'created_at' => now()->subMinutes(5),
        ]);

        $mockEngine = $this->createMock(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $mockEngine->method('respond')->willReturn([
            'success' => true,
            'reply' => 'Aap ki request staff ko forward kar di hai. Hamari team jald aap se rabta karegi.',
            'handoff_required' => true,
            'used_tools' => [],
            'intent' => 'handoff',
            'confidence' => 1.0,
        ]);

        // 1. Process inbound message triggering handoff
        $job1 = new ProcessConversationMessage($this->conversation->id, $msg1->id);
        $job1->handle($mockEngine);

        $freshConv = $this->conversation->fresh();
        $this->assertEquals('human', $freshConv->handling_mode, 'Handling mode must switch to human on authorized handoff.');
        $this->assertEquals('needs_attention', $freshConv->ai_status);

        // Exactly one staff system alert created
        $alertCount = Message::where('conversation_id', $this->conversation->id)
            ->where('sender_type', 'system')
            ->where('metadata->is_system_alert', true)
            ->count();
        $this->assertEquals(1, $alertCount, 'Exactly one staff system alert must be created.');

        // Exactly one customer handoff acknowledgement created
        $customerAck = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'ai')
            ->where('metadata->is_handoff_acknowledgement', true)
            ->first();

        $this->assertNotNull($customerAck, 'Customer handoff acknowledgement must be created.');
        $this->assertEquals('queued', $customerAck->status);
        $this->assertEquals((string) $msg1->id, $customerAck->metadata['source_message_id'] ?? null);

        // 2. Verify SendWhatsAppMessage permits transport for this handoff acknowledgement
        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'message_id' => 'wa-ack-sent-1']);

        $sendAckJob = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $customerAck->content,
            ['client_message_id' => $customerAck->client_message_id]
        );
        $sendAckJob->handle($mockGateway);

        $this->assertEquals('sent', $customerAck->fresh()->status, 'Handoff acknowledgement must be permitted to send.');

        // 3. Verify other regular queued AI replies are strictly suppressed while in human mode
        $regularQueuedAi = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'reg-queued-ai-1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Biryani is PKR 380',
            'status' => 'queued',
            'metadata' => ['is_handoff_acknowledgement' => false],
        ]);

        $mockGatewaySuppressed = $this->createMock(WhatsAppGateway::class);
        $mockGatewaySuppressed->expects($this->never())->method('sendMessage');

        $sendSuppressedJob = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $regularQueuedAi->content,
            ['client_message_id' => 'reg-queued-ai-1']
        );
        $sendSuppressedJob->handle($mockGatewaySuppressed);

        $this->assertEquals('failed', $regularQueuedAi->fresh()->status);
        $this->assertEquals('suppressed_human_takeover', $regularQueuedAi->fresh()->metadata['failure_reason'] ?? null);

        // 4. Retry same inbound message: zero duplicate acknowledgement and zero duplicate alert
        $jobRetry = new ProcessConversationMessage($this->conversation->id, $msg1->id);
        $jobRetry->handle($mockEngine);

        $ackCountAfterRetry = Message::where('conversation_id', $this->conversation->id)
            ->where('metadata->is_handoff_acknowledgement', true)
            ->count();
        $this->assertEquals(1, $ackCountAfterRetry, 'Retry must not produce duplicate handoff acknowledgement.');

        $alertCountAfterRetry = Message::where('conversation_id', $this->conversation->id)
            ->where('sender_type', 'system')
            ->where('metadata->is_system_alert', true)
            ->count();
        $this->assertEquals(1, $alertCountAfterRetry, 'Retry must not duplicate staff alert.');

        // 5. Staff resumes AI -> next customer turn processes normally
        Conversation::where('id', $this->conversation->id)->update([
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $msgResume = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'order status kya hai',
            'status' => 'received',
            'message_type' => 'text',
            'created_at' => now(),
        ]);

        $mockResumeEngine = $this->createMock(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $mockResumeEngine->method('respond')->willReturn([
            'success' => true,
            'reply' => 'Aap ka koi active order nahi mila.',
            'handoff_required' => false,
            'used_tools' => [],
            'intent' => 'order_status',
            'confidence' => 1.0,
        ]);

        $jobResume = new ProcessConversationMessage($this->conversation->id, $msgResume->id);
        $jobResume->handle($mockResumeEngine);

        $resumedReply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $msgResume->id)
            ->first();

        $this->assertNotNull($resumedReply, 'Resumed AI turn must dispatch normal reply.');
        $this->assertEquals('queued', $resumedReply->status);
    }

    /**
     * Regression: Unsafe/hallucinated LLM handoff reply must never reach the customer.
     * Fixed safe deterministic acknowledgement must be used instead.
     */
    public function test_unsafe_llm_handoff_reply_cannot_reach_customer(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'I need manager right now',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $unsafeLlmReply = 'Sorry I am an AI, your free discount is 100% and manager phone is 03999999999.';
        $mockEngine = $this->createMock(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $mockEngine->method('respond')->willReturn([
            'success' => true,
            'reply' => $unsafeLlmReply,
            'handoff_required' => true,
            'used_tools' => [],
            'intent' => 'handoff',
            'confidence' => 1.0,
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $job->handle($mockEngine);

        // Verify no outbound message to customer contains the unsafe LLM text
        $outboundMessages = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->get();

        foreach ($outboundMessages as $outbound) {
            $this->assertStringNotContainsString($unsafeLlmReply, $outbound->content);
        }

        $customerAck = $outboundMessages->firstWhere(fn ($m) => ! empty($m->metadata['is_handoff_acknowledgement']));
        $this->assertNotNull($customerAck, 'Fixed customer handoff acknowledgement must exist.');
        $this->assertEquals('Aap ki request staff ko forward kar di hai. Hamari team jald aap se rabta karegi. 🙏', $customerAck->content);
    }
}
