<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppLidAndJidRoutingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private WhatsAppConnection $connection;
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.whatsapp_gateway.url' => 'http://localhost:3001']);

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
    }

    public function test_standard_phone_jid_inbound_and_outbound(): void
    {
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);

        $payload = [
            'event_id' => 'evt_phone_01',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_standard_1',
                'from_phone' => '+923001234567',
                'phone' => '+923001234567',
                'remote_jid' => '923001234567@s.whatsapp.net',
                'canonical_reply_jid' => '923001234567@s.whatsapp.net',
                'push_name' => 'Ahmed Khan',
                'message_type' => 'text',
                'content' => 'Hello there',
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $res = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $res->assertStatus(200);

        $customer = Customer::where('business_id', $this->business->id)->first();
        $this->assertNotNull($customer);
        $this->assertEquals('+923001234567', $customer->phone);

        $conv = Conversation::where('business_id', $this->business->id)->first();
        $this->assertNotNull($conv);
        $this->assertEquals('923001234567@s.whatsapp.net', $conv->remote_jid);
        $this->assertEquals('923001234567@s.whatsapp.net', $conv->canonical_reply_jid);

        // Test operator outbound reply routes to standard JID
        $convService = app(ConversationService::class);
        $convService->sendMessage($conv, 'Reply to standard JID');

        Queue::assertPushed(SendWhatsAppMessage::class, function (SendWhatsAppMessage $job) {
            return $job->toPhone === '923001234567@s.whatsapp.net'
                && ($job->options['to_jid'] ?? null) === '923001234567@s.whatsapp.net';
        });
    }

    public function test_pure_lid_inbound_and_outbound_without_alternate_pn(): void
    {
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);

        $payload = [
            'event_id' => 'evt_lid_01',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_lid_1',
                'from_phone' => null,
                'phone' => null,
                'remote_jid' => '109070744862758@lid',
                'canonical_reply_jid' => '109070744862758@lid',
                'server_type' => '@lid',
                'push_name' => 'LID Customer',
                'message_type' => 'text',
                'content' => 'Hello from LID privacy mode',
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $res = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $res->assertStatus(200);

        $customer = Customer::where('business_id', $this->business->id)->first();
        $this->assertNotNull($customer);
        // Requirement 2: Do NOT convert LID into fake E.164 phone
        $this->assertNotEquals('+109070744862758', $customer->phone);
        $this->assertEquals('109070744862758@lid', $customer->whatsapp_jid);

        $conv = Conversation::where('business_id', $this->business->id)->first();
        $this->assertNotNull($conv);
        // Requirement 4: preserve and reply using the original valid LID JID, do not append @s.whatsapp.net to numeric LID
        $this->assertEquals('109070744862758@lid', $conv->remote_jid);
        $this->assertEquals('109070744862758@lid', $conv->canonical_reply_jid);

        // Operator outbound reply
        $convService = app(ConversationService::class);
        $convService->sendMessage($conv, 'Reply to pure LID');

        Queue::assertPushed(SendWhatsAppMessage::class, function (SendWhatsAppMessage $job) {
            return $job->toPhone === '109070744862758@lid'
                && ($job->options['to_jid'] ?? null) === '109070744862758@lid';
        });
    }

    public function test_lid_inbound_with_alternate_pn_jid_resolution(): void
    {
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);

        $payload = [
            'event_id' => 'evt_lid_alt_01',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_lid_alt_1',
                'from_phone' => '+923111960100',
                'phone' => '+923111960100',
                'remote_jid' => '109070744862758@lid',
                'alternate_pn_jid' => '923111960100@s.whatsapp.net',
                'canonical_reply_jid' => '109070744862758@lid',
                'server_type' => '@lid',
                'push_name' => 'Abdul Wajid Khan',
                'message_type' => 'text',
                'content' => 'Hi, what is your opening time?',
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $res = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/internal/v1/whatsapp/events', $payload);

        $res->assertStatus(200);

        $customer = Customer::where('business_id', $this->business->id)->first();
        $this->assertNotNull($customer);
        // Requirement 2: senderPn resolves customer phone but does NOT replace @lid
        $this->assertEquals('+923111960100', $customer->phone);
        $this->assertEquals('109070744862758@lid', $customer->whatsapp_jid);

        $conv = Conversation::where('business_id', $this->business->id)->first();
        $this->assertNotNull($conv);
        // Requirement 1 & 2: inbound @lid remains the conversation reply transport JID
        $this->assertEquals('109070744862758@lid', $conv->remote_jid);
        $this->assertEquals('109070744862758@lid', $conv->canonical_reply_jid);

        // Operator reply routes to conversation transport JID (@lid), not phone JID
        $convService = app(ConversationService::class);
        $convService->sendMessage($conv, 'We are open from 12pm to 12am.');

        Queue::assertPushed(SendWhatsAppMessage::class, function (SendWhatsAppMessage $job) {
            return $job->toPhone === '109070744862758@lid'
                && ($job->options['to_jid'] ?? null) === '109070744862758@lid';
        });
    }

    public function test_fallback_to_phone_derived_pn_jid_occurs_only_when_no_valid_transport_jid_exists(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Direct Phone Customer',
            'phone' => '+923009998877',
            'whatsapp_jid' => null,
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'remote_jid' => null,
            'canonical_reply_jid' => null,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'human',
        ]);

        $convService = app(ConversationService::class);
        $convService->sendMessage($conv, 'Initial outreach message');

        Queue::assertPushed(SendWhatsAppMessage::class, function (SendWhatsAppMessage $job) {
            return $job->toPhone === '923009998877@s.whatsapp.net'
                && ($job->options['to_jid'] ?? null) === '923009998877@s.whatsapp.net';
        });
    }

    public function test_gateway_service_sends_target_jid_to_gateway_http_endpoint(): void
    {
        Http::fake([
            'http://localhost:3001/internal/sessions/*/messages' => Http::response([
                'data' => [
                    'success' => true,
                    'messageId' => 'sent_msg_999',
                    'targetJid' => '109070744862758@lid',
                ],
            ], 200),
        ]);

        $gateway = app(WhatsAppGateway::class);
        $result = $gateway->sendMessage($this->connection, '109070744862758@lid', 'Hello customer', [
            'to_jid' => '109070744862758@lid',
            'client_message_id' => 'client_123',
        ]);

        $this->assertTrue($result['success']);

        Http::assertSent(function ($request) {
            return $request->url() === "http://localhost:3001/internal/sessions/{$this->business->id}/messages"
                && $request['targetJid'] === '109070744862758@lid'
                && $request['content'] === 'Hello customer';
        });
    }

    public function test_real_e164_phone_sending_still_works(): void
    {
        Http::fake([
            'http://localhost:3001/internal/sessions/*/messages' => Http::response([
                'data' => [
                    'success' => true,
                    'messageId' => 'sent_msg_888',
                    'targetJid' => '923001234567@s.whatsapp.net',
                ],
            ], 200),
        ]);

        $gateway = app(WhatsAppGateway::class);
        $result = $gateway->sendMessage($this->connection, '+923001234567', 'Testing phone sending');

        $this->assertTrue($result['success']);

        Http::assertSent(function ($request) {
            return $request['targetJid'] === '+923001234567'
                && $request['content'] === 'Testing phone sending';
        });
    }
}
