<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\N8nChatbotEngine;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiOrchestrationTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private WhatsAppConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Burger Bar',
            'slug' => 'burger-bar',
            'type' => 'restaurant',
            'ai_enabled' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Hamza Tariq',
            'phone' => '+923001239988',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => $this->business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);
    }

    public function test_ai_job_is_dispatched_in_ai_mode_when_business_ai_enabled(): void
    {
        Queue::fake();

        $secret = 'orderpilot_gateway_secret_key_12345';
        $payload = [
            'event_id' => 'evt_ai_dispatch_1',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_ai_100',
                'from_phone' => '+923001239988',
                'push_name' => 'Hamza Tariq',
                'message_type' => 'text',
                'content' => 'zinger burger kitne ka hai?',
            ],
        ];

        $response = $this->withHeader('X-Gateway-Secret', $secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $response->assertStatus(200);

        Queue::assertPushed(ProcessConversationMessage::class);
    }

    public function test_ai_job_not_dispatched_if_conversation_in_human_mode(): void
    {
        Queue::fake();

        $this->conversation->update(['handling_mode' => 'human']);

        $secret = 'orderpilot_gateway_secret_key_12345';
        $payload = [
            'event_id' => 'evt_ai_human_mode',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_human_1',
                'from_phone' => '+923001239988',
                'push_name' => 'Hamza Tariq',
                'message_type' => 'text',
                'content' => 'hello staff',
            ],
        ];

        $response = $this->withHeader('X-Gateway-Secret', $secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $response->assertStatus(200);

        Queue::assertNotPushed(ProcessConversationMessage::class);
    }

    public function test_ai_job_not_dispatched_if_business_ai_disabled(): void
    {
        Queue::fake();

        $this->business->update(['ai_enabled' => false]);

        $secret = 'orderpilot_gateway_secret_key_12345';
        $payload = [
            'event_id' => 'evt_ai_disabled',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_disabled_1',
                'from_phone' => '+923001239988',
                'push_name' => 'Hamza Tariq',
                'message_type' => 'text',
                'content' => 'hello bot',
            ],
        ];

        $response = $this->withHeader('X-Gateway-Secret', $secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $response->assertStatus(200);

        Queue::assertNotPushed(ProcessConversationMessage::class);
    }

    public function test_n8n_chatbot_engine_sends_full_dialogue_context_and_tool_token(): void
    {
        Http::fake([
            'https://ebadkhan.app.n8n.cloud/*' => Http::response([
                'request_id' => 'req_test_123',
                'reply' => 'Zinger Burger 550 PKR ka hai.',
                'handoff_required' => false,
                'intent' => 'catalog_query',
                'confidence' => 0.98,
                'used_tools' => ['search_catalog'],
            ], 200),
        ]);

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'zinger kitne ka hai?',
            'status' => 'received',
        ]);

        /** @var N8nChatbotEngine $engine */
        $engine = app(N8nChatbotEngine::class);
        $result = $engine->respond($this->conversation, $incomingMsg);

        $this->assertTrue($result['success']);
        $this->assertEquals('Zinger Burger 550 PKR ka hai.', $result['reply']);
        $this->assertFalse($result['handoff_required']);
        $this->assertEquals('catalog_query', $result['intent']);

        Http::assertSent(function ($request) use ($incomingMsg) {
            $data = $request->data();
            return $data['business']['id'] === $this->business->id
                && $data['conversation']['id'] === $this->conversation->id
                && $data['message']['text'] === 'zinger kitne ka hai?'
                && !empty($data['tool_token'])
                && str_contains($data['tool_base_url'], '/api/internal/v1/ai/tools');
        });

        // Verify AiRun record
        $this->assertDatabaseHas('ai_runs', [
            'conversation_id' => $this->conversation->id,
            'message_id' => $incomingMsg->id,
            'status' => 'completed',
            'intent' => 'catalog_query',
        ]);
    }

    public function test_malformed_n8n_response_is_rejected_without_sending_whatsapp_message(): void
    {
        Http::fake([
            'https://ebadkhan.app.n8n.cloud/*' => Http::response([
                'invalid_key' => 'missing required fields',
            ], 200),
        ]);

        Queue::fake([SendWhatsAppMessage::class]);

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'hello',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle(app(ChatbotEngine::class));

        // Must NOT create outbound AI message
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'ai',
        ]);

        // Must NOT send to WhatsApp
        Queue::assertNotPushed(SendWhatsAppMessage::class);

        // AiRun logged as failed
        $this->assertDatabaseHas('ai_runs', [
            'conversation_id' => $this->conversation->id,
            'status' => 'failed',
        ]);

        $this->assertEquals('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_valid_n8n_response_creates_outbound_ai_message_and_queues_whatsapp_send(): void
    {
        Http::fake([
            'https://ebadkhan.app.n8n.cloud/*' => Http::response([
                'request_id' => 'req_success_456',
                'reply' => 'Hamari delivery Qasimabad mein 150 PKR fee ke sath hoti hai.',
                'handoff_required' => false,
                'intent' => 'faq_delivery',
                'confidence' => 0.95,
                'used_tools' => ['search_knowledge'],
            ], 200),
        ]);

        Queue::fake([SendWhatsAppMessage::class]);

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Qasimabad delivery hoti hai?',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle(app(ChatbotEngine::class));

        // Outbound AI message persisted
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Hamari delivery Qasimabad mein 150 PKR fee ke sath hoti hai.',
            'status' => 'queued',
        ]);

        // Queued SendWhatsAppMessage to recipient phone
        Queue::assertPushed(SendWhatsAppMessage::class, function ($job) {
            return $job->toPhone === $this->customer->phone
                && str_contains($job->content, 'Qasimabad');
        });
    }

    public function test_handoff_required_marks_conversation_needs_attention(): void
    {
        Http::fake([
            'https://ebadkhan.app.n8n.cloud/*' => Http::response([
                'request_id' => 'req_handoff_789',
                'reply' => 'Staff member ko notify kar diya gaya hai. Wo aapse rabta karenge.',
                'handoff_required' => true,
                'intent' => 'human_handoff',
                'confidence' => 0.99,
                'used_tools' => [],
            ], 200),
        ]);

        Queue::fake([SendWhatsAppMessage::class]);

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Mujhe manager se baat karni hai, order kharab tha!',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle(app(ChatbotEngine::class));

        $this->conversation->refresh();
        $this->assertEquals('needs_attention', $this->conversation->ai_status);
    }

    public function test_duplicate_inbound_message_skips_ai_run(): void
    {
        Http::fake();

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'hello once',
            'status' => 'received',
        ]);

        // Already has completed AiRun for this message
        AiRun::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'message_id' => $incomingMsg->id,
            'status' => 'completed',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle(app(ChatbotEngine::class));

        // Should NOT contact n8n again
        Http::assertNothingSent();
    }

    public function test_same_conversation_messages_serialized_under_lock(): void
    {
        $lockKey = "lock:conversation:{$this->conversation->id}";

        // Simulate lock held by first message
        $lock = \Illuminate\Support\Facades\Cache::lock($lockKey, 5);
        $acquired = $lock->get();
        $this->assertTrue($acquired);

        // Attempting to acquire lock again immediately should fail
        $secondLock = \Illuminate\Support\Facades\Cache::lock($lockKey, 5);
        $this->assertFalse($secondLock->get());

        // Releasing lock allows second attempt to acquire
        $lock->release();
        $this->assertTrue($secondLock->get());
        $secondLock->release();
    }

    public function test_different_conversations_can_run_independently(): void
    {
        $otherCustomer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Sara Khan',
            'phone' => '+923007778899',
        ]);

        $otherConv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $otherCustomer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        $lock1 = \Illuminate\Support\Facades\Cache::lock("lock:conversation:{$this->conversation->id}", 5);
        $lock2 = \Illuminate\Support\Facades\Cache::lock("lock:conversation:{$otherConv->id}", 5);

        // Both locks can be acquired simultaneously since conversation IDs differ
        $this->assertTrue($lock1->get());
        $this->assertTrue($lock2->get());

        $lock1->release();
        $lock2->release();
    }

    public function test_n8n_unavailable_error_scenario_preserves_inbound_message_and_flags_needs_attention(): void
    {
        // 1. Simulate n8n server being down / 503 Service Unavailable
        Http::fake([
            'https://ebadkhan.app.n8n.cloud/*' => Http::response(['error' => 'Workflow inactive or server unavailable'], 503),
        ]);

        Queue::fake([SendWhatsAppMessage::class]);

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Kisi se baat karwa dain',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle(app(ChatbotEngine::class));

        // 1. Incoming message remains saved
        $this->assertDatabaseHas('messages', [
            'id' => $incomingMsg->id,
            'content' => 'Kisi se baat karwa dain',
            'status' => 'received',
        ]);

        // 2. No fabricated AI response was created or sent
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'ai',
        ]);
        Queue::assertNotPushed(SendWhatsAppMessage::class);

        // 3. ai_run = failed recorded
        $this->assertDatabaseHas('ai_runs', [
            'conversation_id' => $this->conversation->id,
            'message_id' => $incomingMsg->id,
            'status' => 'failed',
        ]);

        // 4. Conversation marked as needs_attention
        $this->assertEquals('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_concurrent_customers_dialogue_context_isolation(): void
    {
        // Customer A in Conversation A
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Customer A: mujhe zinger chahiye',
            'status' => 'delivered',
            'created_at' => now()->subMinutes(2),
        ]);

        $incomingA = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Customer A: kitna time lagay ga?',
            'status' => 'received',
        ]);

        // Customer B in Conversation B
        $customerB = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Usman Ali',
            'phone' => '+923331112233',
        ]);
        $convB = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customerB->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $convB->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Customer B: delivery Qasimabad hoti hai?',
            'status' => 'delivered',
            'created_at' => now()->subMinutes(3),
        ]);

        $incomingB = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $convB->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Customer B: address kya hai?',
            'status' => 'received',
        ]);

        $capturedPayloads = [];

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$capturedPayloads) {
            $capturedPayloads[] = $request->data();
            return Http::response([
                'request_id' => $request['request_id'],
                'reply' => 'OK',
                'handoff_required' => false,
                'intent' => 'info',
                'confidence' => 0.9,
                'used_tools' => [],
            ], 200);
        });

        Queue::fake([SendWhatsAppMessage::class]);

        // Process Conversation A
        $jobA = new ProcessConversationMessage($this->conversation->id, $incomingA->id);
        $jobA->handle(app(ChatbotEngine::class));

        // Process Conversation B
        $jobB = new ProcessConversationMessage($convB->id, $incomingB->id);
        $jobB->handle(app(ChatbotEngine::class));

        $this->assertCount(2, $capturedPayloads);

        // Verify Payload A
        $payloadA = $capturedPayloads[0];
        $this->assertEquals($this->conversation->id, $payloadA['conversation']['id']);
        $this->assertEquals($this->customer->id, $payloadA['conversation']['customer_id']);
        $this->assertEquals('Customer A: kitna time lagay ga?', $payloadA['message']['text']);
        $this->assertCount(1, $payloadA['conversation']['recent_messages']);
        $this->assertEquals('Customer A: mujhe zinger chahiye', $payloadA['conversation']['recent_messages'][0]['text']);

        // Verify Payload B has zero context from Conversation A
        $payloadB = $capturedPayloads[1];
        $this->assertEquals($convB->id, $payloadB['conversation']['id']);
        $this->assertEquals($customerB->id, $payloadB['conversation']['customer_id']);
        $this->assertEquals('Customer B: address kya hai?', $payloadB['message']['text']);
        $this->assertCount(1, $payloadB['conversation']['recent_messages']);
        $this->assertEquals('Customer B: delivery Qasimabad hoti hai?', $payloadB['conversation']['recent_messages'][0]['text']);
        $this->assertStringNotContainsString('zinger', json_encode($payloadB));
    }
}

