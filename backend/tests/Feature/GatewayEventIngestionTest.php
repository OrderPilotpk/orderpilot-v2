<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GatewayEventIngestionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private WhatsAppConnection $connection;
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        $this->secret = (string) (config('services.whatsapp_gateway.secret') ?: 'testing_gateway_secret_key_12345');

        $this->business = Business::create([
            'name' => 'Testing Restaurant',
            'slug' => 'testing-restaurant',
            'type' => 'restaurant',
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => $this->business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\ProcessConversationMessage::class]);
    }

    public function test_gateway_rejects_unauthorized_webhook_call(): void
    {
        $response = $this->postJson('/api/internal/v1/whatsapp/events', [
            'event_id' => 'evt_1',
            'event_type' => 'connection.connected',
            'session_id' => $this->business->id,
            'payload' => [],
        ]);

        $response->assertStatus(401);
    }

    public function test_inbound_message_creates_customer_conversation_and_message(): void
    {
        $payload = [
            'event_id' => 'evt_msg_100',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_123456789',
                'from_phone' => '+923009988771',
                'push_name' => 'Usman Test',
                'message_type' => 'text',
                'content' => 'Hello, I want to see the menu.',
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $response = $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $response->assertStatus(200);

        // Verify Customer
        $this->assertDatabaseHas('customers', [
            'business_id' => $this->business->id,
            'phone' => '+923009988771',
            'name' => 'Usman Test',
        ]);

        // Verify Conversation
        $this->assertDatabaseHas('conversations', [
            'business_id' => $this->business->id,
            'unread_count' => 1,
            'last_message_preview' => 'Hello, I want to see the menu.',
        ]);

        // Verify Message
        $this->assertDatabaseHas('messages', [
            'business_id' => $this->business->id,
            'whatsapp_message_id' => 'wamid_123456789',
            'content' => 'Hello, I want to see the menu.',
            'direction' => 'inbound',
            'status' => 'received',
        ]);
    }

    public function test_duplicate_inbound_event_is_ignored_idempotently(): void
    {
        $payload = [
            'event_id' => 'evt_dup_200',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_dup_999',
                'from_phone' => '+923001122334',
                'push_name' => 'Same Sender',
                'message_type' => 'text',
                'content' => 'First message',
            ],
        ];

        // First attempt
        $res1 = $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);
        $res1->assertStatus(200);

        // Second attempt with exact same event_id
        $res2 = $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);
        $res2->assertStatus(200)
            ->assertJsonPath('status', 'duplicate_ignored');

        // Verify message was only inserted once
        $this->assertEquals(1, Message::where('whatsapp_message_id', 'wamid_dup_999')->count());
    }

    public function test_duplicate_whatsapp_message_id_is_ignored_even_with_different_event_id(): void
    {
        $payload1 = [
            'event_id' => 'evt_different_1',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_same_unique_id',
                'from_phone' => '+923001122334',
                'push_name' => 'Duplicate Msg Sender',
                'message_type' => 'text',
                'content' => 'First message instance',
            ],
        ];

        $res1 = $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload1);
        $res1->assertStatus(200);

        // Second attempt has different event_id, but the same whatsapp_message_id
        $payload2 = [
            'event_id' => 'evt_different_2',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_same_unique_id',
                'from_phone' => '+923001122334',
                'push_name' => 'Duplicate Msg Sender',
                'message_type' => 'text',
                'content' => 'First message instance repeated',
            ],
        ];

        $res2 = $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload2);
        $res2->assertStatus(200);

        // Should still only have 1 message in database
        $this->assertEquals(1, Message::where('whatsapp_message_id', 'wamid_same_unique_id')->count());
    }

    public function test_existing_customer_and_conversation_reused(): void
    {
        // Existing customer
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Already Existing Customer',
            'phone' => '+923112233445',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        $payload = [
            'event_id' => 'evt_msg_reuse_test',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'whatsapp_message_id' => 'wamid_reuse_msg_1',
                'from_phone' => '+923112233445',
                'push_name' => 'Already Existing Customer',
                'message_type' => 'text',
                'content' => 'Second message from known customer',
            ],
        ];

        $res = $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);
        $res->assertStatus(200);

        // Verify no duplicate customer created
        $this->assertEquals(1, Customer::where('business_id', $this->business->id)->where('phone', '+923112233445')->count());

        // Verify no duplicate conversation created
        $this->assertEquals(1, Conversation::where('business_id', $this->business->id)->where('customer_id', $customer->id)->count());

        // Verify conversation updated
        $conversation->refresh();
        $this->assertEquals('Second message from known customer', $conversation->last_message_preview);
    }
    public function test_legacy_unsequenced_messages_remain_intact_when_new_turns_are_sequenced(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Legacy Customer',
            'phone' => '+923009876543',
        ]);
        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);
        $legacy = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid_legacy_unsequenced_1',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'legacy content',
            'status' => 'received',
        ]);

        $result = app(GatewayEventProcessor::class)->process([
            'event_id' => 'evt_legacy_sequence_1',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_legacy_sequence_1',
                'from_phone' => '+923009876543',
                'content' => 'new content',
            ],
        ]);

        $this->assertSame('processed', $result['status']);
        $this->assertNull($legacy->fresh()->turn_sequence);
        $this->assertSame('legacy content', $legacy->fresh()->content);
        $this->assertSame(1, (int) Message::where('whatsapp_message_id', 'wamid_legacy_sequence_1')->value('turn_sequence'));
        $this->assertSame(2, (int) $conversation->fresh()->next_inbound_sequence);
    }
}
