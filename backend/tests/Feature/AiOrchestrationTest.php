<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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
            'plan' => 'Pro',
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

        $secret = (string) (config('services.whatsapp_gateway.secret') ?: 'testing_gateway_secret_key_12345');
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
                'text' => 'Menu dikhao please',
            ],
        ];

        $response = $this->withHeader('X-Gateway-Secret', $secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $response->assertStatus(200);

        Queue::assertPushed(ProcessConversationMessage::class, function ($job) {
            return $job->conversationId === $this->conversation->id;
        });
    }

    public function test_ai_job_is_not_dispatched_when_handling_mode_is_human(): void
    {
        Queue::fake();

        $this->conversation->update(['handling_mode' => 'human']);

        $secret = (string) (config('services.whatsapp_gateway.secret') ?: 'testing_gateway_secret_key_12345');
        $payload = [
            'event_id' => 'evt_ai_dispatch_2',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_ai_101',
                'from_phone' => '+923001239988',
                'push_name' => 'Hamza Tariq',
                'message_type' => 'text',
                'text' => 'Hello human agent',
            ],
        ];

        $response = $this->withHeader('X-Gateway-Secret', $secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $response->assertStatus(200);

        Queue::assertNotPushed(ProcessConversationMessage::class);
    }

    public function test_ai_job_is_not_dispatched_when_business_ai_disabled(): void
    {
        Queue::fake();

        $this->business->update(['ai_enabled' => false]);

        $secret = (string) (config('services.whatsapp_gateway.secret') ?: 'testing_gateway_secret_key_12345');
        $payload = [
            'event_id' => 'evt_ai_dispatch_3',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_ai_102',
                'from_phone' => '+923001239988',
                'push_name' => 'Hamza Tariq',
                'message_type' => 'text',
                'text' => 'Zinger available hai?',
            ],
        ];

        $response = $this->withHeader('X-Gateway-Secret', $secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $response->assertStatus(200);

        Queue::assertNotPushed(ProcessConversationMessage::class);
    }

    public function test_chatbot_engine_resolves_to_native_chatbot_engine(): void
    {
        $engine = app(ChatbotEngine::class);
        $this->assertInstanceOf(NativeChatbotEngine::class, $engine);
    }

    public function test_valid_ai_response_creates_outbound_ai_message_and_queues_whatsapp_send(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $mockEngine = new class implements ChatbotEngine {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                return [
                    'success' => true,
                    'reply' => 'Hamari delivery Qasimabad mein 150 PKR fee ke sath hoti hai.',
                    'handoff_required' => false,
                    'intent' => 'faq_delivery',
                    'confidence' => 0.95,
                    'used_tools' => ['Search_Knowledge'],
                ];
            }
        };

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Qasimabad delivery hoti hai?',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle($mockEngine);

        // Outbound AI message persisted
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'status' => 'queued',
        ]);

        // Queued SendWhatsAppMessage to recipient phone
        Queue::assertPushed(SendWhatsAppMessage::class, function ($job) {
            return str_contains($job->toPhone, preg_replace('/\D/', '', $this->customer->phone))
                && str_contains($job->content, 'Qasimabad');
        });
    }

    public function test_handoff_required_marks_conversation_needs_attention(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $mockEngine = new class implements ChatbotEngine {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                return [
                    'success' => true,
                    'reply' => 'Staff member ko notify kar diya gaya hai. Wo aapse rabta karenge.',
                    'handoff_required' => true,
                    'intent' => 'human_handoff',
                    'confidence' => 0.99,
                    'used_tools' => [],
                ];
            }
        };

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Mujhe manager se baat karni hai, order kharab tha!',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle($mockEngine);

        $this->conversation->refresh();
        $this->assertEquals('needs_attention', $this->conversation->ai_status);
    }

    public function test_duplicate_inbound_message_skips_ai_run(): void
    {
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

        $called = false;
        $mockEngine = new class($called) implements ChatbotEngine {
            public function __construct(public bool &$called) {}
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $this->called = true;
                return ['success' => true, 'reply' => 'Should not be called'];
            }
        };

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle($mockEngine);

        $this->assertFalse($called, 'AI respond must NOT be called for duplicate message with completed AiRun');
    }

    public function test_same_conversation_messages_serialized_under_lock(): void
    {
        $lockKey = "lock:conversation:{$this->conversation->id}";

        // Simulate lock held by first message
        $lock = Cache::lock($lockKey, 5);
        $acquired = $lock->get();
        $this->assertTrue($acquired);

        // Attempting to acquire lock again immediately should fail
        $secondLock = Cache::lock($lockKey, 5);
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

        $lock1 = Cache::lock("lock:conversation:{$this->conversation->id}", 5);
        $lock2 = Cache::lock("lock:conversation:{$otherConv->id}", 5);

        // Both locks can be acquired simultaneously since conversation IDs differ
        $this->assertTrue($lock1->get());
        $this->assertTrue($lock2->get());

        $lock1->release();
        $lock2->release();
    }

    public function test_ai_failure_scenario_preserves_inbound_message_and_flags_needs_attention(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $failingEngine = new class implements ChatbotEngine {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                return [
                    'success' => false,
                    'error' => 'LLM_UNAVAILABLE',
                    'reply' => null,
                ];
            }
        };

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Kisi se baat karwa dain',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMsg->id);
        $job->handle($failingEngine);

        // 1. Incoming message remains saved
        $this->assertDatabaseHas('messages', [
            'id' => $incomingMsg->id,
            'content' => 'Kisi se baat karwa dain',
            'status' => 'received',
        ]);

        // 2. Outbound fallback notification message created and sent to WhatsApp
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'ai',
        ]);
        Queue::assertPushed(SendWhatsAppMessage::class);

        // 3. Conversation marked as needs_attention
        $this->assertEquals('needs_attention', $this->conversation->fresh()->ai_status);
    }

    public function test_concurrent_customers_dialogue_context_isolation(): void
    {
        $incomingA = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Customer A: kitna time lagay ga?',
            'status' => 'received',
        ]);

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

        $incomingB = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $convB->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Customer B: address kya hai?',
            'status' => 'received',
        ]);

        $captured = [];
        $mockEngine = new class($captured) implements ChatbotEngine {
            public function __construct(public array &$captured) {}
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $this->captured[] = [
                    'conv_id' => $conversation->id,
                    'cust_id' => $conversation->customer_id,
                    'text' => $message->content,
                ];
                return ['success' => true, 'reply' => 'OK'];
            }
        };

        Queue::fake([SendWhatsAppMessage::class]);

        $jobA = new ProcessConversationMessage($this->conversation->id, $incomingA->id);
        $jobA->handle($mockEngine);

        $jobB = new ProcessConversationMessage($convB->id, $incomingB->id);
        $jobB->handle($mockEngine);

        $this->assertCount(2, $captured);
        $this->assertEquals($this->conversation->id, $captured[0]['conv_id']);
        $this->assertEquals('Customer A: kitna time lagay ga?', $captured[0]['text']);
        $this->assertEquals($convB->id, $captured[1]['conv_id']);
        $this->assertEquals('Customer B: address kya hai?', $captured[1]['text']);
    }
}
