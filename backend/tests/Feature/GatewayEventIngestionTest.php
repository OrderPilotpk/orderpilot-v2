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

    public function test_a_connection_that_keeps_restarting_shows_the_code_whatsapp_gave(): void
    {
        $response = $this->withHeader('X-Gateway-Secret', $this->secret)->postJson('/api/internal/v1/whatsapp/events', [
            'event_id' => 'evt_reconnecting_1',
            'event_type' => 'connection.reconnecting',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => ['statusCode' => 405],
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('whatsapp_connections', [
            'business_id' => $this->business->id,
            'status' => 'reconnecting',
            'last_error' => 'WhatsApp closed the connection (code 405).',
        ]);
    }

    public function test_the_restart_right_after_a_qr_scan_and_a_qr_timeout_are_not_shown_as_errors(): void
    {
        foreach ([515, 408] as $i => $code) {
            WhatsAppConnection::where('business_id', $this->business->id)->update(['last_error' => null]);
            $this->withHeader('X-Gateway-Secret', $this->secret)->postJson('/api/internal/v1/whatsapp/events', [
                'event_id' => 'evt_reconnecting_normal_'.$i,
                'event_type' => 'connection.reconnecting',
                'session_id' => $this->business->id,
                'occurred_at' => now()->toISOString(),
                'payload' => ['statusCode' => $code],
            ])->assertStatus(200);

            $this->assertDatabaseHas('whatsapp_connections', ['business_id' => $this->business->id, 'status' => 'reconnecting', 'last_error' => null]);
        }
    }

    public function test_typing_and_a_read_receipt_are_requested_from_the_gateway_for_a_qr_linked_chat(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*/internal/sessions/*/typing' => \Illuminate\Support\Facades\Http::response(['data' => ['shown' => true]], 200)]);
        $connection = WhatsAppConnection::where('business_id', $this->business->id)->firstOrFail();

        $shown = app(\App\Domain\WhatsApp\Services\BaileysWhatsAppGateway::class)->showTyping($connection, 'wamid_abc');

        $this->assertTrue($shown);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => str_ends_with($request->url(), '/typing')
            && $request['messageId'] === 'wamid_abc' && $request->hasHeader('X-Gateway-Secret'));
    }

    public function test_a_gateway_that_cannot_show_typing_never_breaks_the_reply(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*/typing' => \Illuminate\Support\Facades\Http::response(['error' => 'down'], 500)]);
        $connection = WhatsAppConnection::where('business_id', $this->business->id)->firstOrFail();

        $this->assertFalse(app(\App\Domain\WhatsApp\Services\BaileysWhatsAppGateway::class)->showTyping($connection, 'wamid_abc'));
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
}
