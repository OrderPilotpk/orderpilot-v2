<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppGatewayEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessageStatusHandlingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private WhatsAppConnection $connection;
    private Conversation $conversation;
    private Message $outboundMessage;
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        $this->secret = (string) (config('services.whatsapp_gateway.secret') ?: 'testing_gateway_secret_key_12345');

        $this->business = Business::create([
            'name' => 'The Karachi Spice Grill',
            'slug' => 'the-karachi-spice-grill',
            'type' => 'restaurant',
            'ai_enabled' => true,
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => $this->business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Test Customer',
            'phone' => '+923001234567',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        $this->outboundMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'whatsapp_message_id' => 'wamid_outbound_test_123',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Hello from OrderPilot',
            'status' => 'sent',
        ]);
    }

    public function test_unknown_whatsapp_message_id_is_ignored_without_writes(): void
    {
        $eventsBefore = WhatsAppGatewayEvent::count();

        $response = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', [
                'event_id' => 'evt_unknown_msg_1',
                'event_type' => 'message.status',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => 'non_existent_message_id_9999',
                    'status' => 'delivered',
                ],
            ]);

        $response->assertStatus(200);
        $this->assertEquals('ignored', $response->json('status'));
        $this->assertEquals('unknown_message', $response->json('reason'));

        // Assert NO audit rows were created
        $this->assertEquals($eventsBefore, WhatsAppGatewayEvent::count());
    }

    public function test_sent_to_delivered_to_read_progression_works(): void
    {
        // 1. sent -> delivered
        $responseDelivered = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', [
                'event_id' => 'evt_deliv_1',
                'event_type' => 'message.status',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => $this->outboundMessage->whatsapp_message_id,
                    'status' => 'delivered',
                ],
            ]);

        $responseDelivered->assertStatus(200);
        $this->assertEquals('processed', $responseDelivered->json('status'));

        $this->outboundMessage->refresh();
        $this->assertEquals('delivered', $this->outboundMessage->status);

        // 2. delivered -> read
        $responseRead = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', [
                'event_id' => 'evt_read_1',
                'event_type' => 'message.status',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => $this->outboundMessage->whatsapp_message_id,
                    'status' => 'read',
                ],
            ]);

        $responseRead->assertStatus(200);
        $this->assertEquals('processed', $responseRead->json('status'));

        $this->outboundMessage->refresh();
        $this->assertEquals('read', $this->outboundMessage->status);
    }

    public function test_duplicate_status_is_noop_and_ignored_without_writes(): void
    {
        // Current status is 'sent'
        $eventsBefore = WhatsAppGatewayEvent::count();

        // Send duplicate 'sent'
        $response = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', [
                'event_id' => 'evt_dup_sent',
                'event_type' => 'message.status',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => $this->outboundMessage->whatsapp_message_id,
                    'status' => 'sent',
                ],
            ]);

        $response->assertStatus(200);
        $this->assertEquals('ignored', $response->json('status'));
        $this->assertEquals('backward_or_identical_status', $response->json('reason'));

        $this->assertEquals($eventsBefore, WhatsAppGatewayEvent::count());
    }

    public function test_backward_status_transition_read_to_delivered_is_ignored(): void
    {
        // Set message status to read
        $this->outboundMessage->update(['status' => 'read']);
        $eventsBefore = WhatsAppGatewayEvent::count();

        // Try to downgrade to delivered
        $response = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', [
                'event_id' => 'evt_downgrade_1',
                'event_type' => 'message.status',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => $this->outboundMessage->whatsapp_message_id,
                    'status' => 'delivered',
                ],
            ]);

        $response->assertStatus(200);
        $this->assertEquals('ignored', $response->json('status'));
        $this->assertEquals('backward_or_identical_status', $response->json('reason'));

        $this->outboundMessage->refresh();
        $this->assertEquals('read', $this->outboundMessage->status);
        $this->assertEquals($eventsBefore, WhatsAppGatewayEvent::count());
    }

    public function test_backward_status_transition_delivered_to_sent_is_ignored(): void
    {
        // Set message status to delivered
        $this->outboundMessage->update(['status' => 'delivered']);
        $eventsBefore = WhatsAppGatewayEvent::count();

        // Try to downgrade to sent
        $response = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', [
                'event_id' => 'evt_downgrade_2',
                'event_type' => 'message.status',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => $this->outboundMessage->whatsapp_message_id,
                    'status' => 'sent',
                ],
            ]);

        $response->assertStatus(200);
        $this->assertEquals('ignored', $response->json('status'));
        $this->assertEquals('backward_or_identical_status', $response->json('reason'));

        $this->outboundMessage->refresh();
        $this->assertEquals('delivered', $this->outboundMessage->status);
        $this->assertEquals($eventsBefore, WhatsAppGatewayEvent::count());
    }
}
