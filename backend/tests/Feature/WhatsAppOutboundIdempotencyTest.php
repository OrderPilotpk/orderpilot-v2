<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppOutboundClaim;
use App\Jobs\SendWhatsAppMessage;
use App\Services\GatewayEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WhatsAppOutboundIdempotencyTest extends TestCase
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
            'name' => 'Pizza Palace Hyd',
            'slug' => 'pizza-palace-hyd',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'is_active' => true,
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => "business_{$this->business->id}",
            'status' => 'connected',
            'phone_number' => '+923001234567',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Tariq Customer',
            'phone' => '+923009998877',
            'whatsapp_jid' => '923009998877@s.whatsapp.net',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'status' => 'active',
            'handling_mode' => 'ai',
            'channel' => 'whatsapp',
            'remote_jid' => '923009998877@s.whatsapp.net',
        ]);
    }

    /** 1. Pre-send check: Already reconciled message skips gateway dispatch */
    public function test_already_reconciled_message_skips_gateway_dispatch(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_already_sent_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Your order is confirmed!',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_EXISTING_123',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $job->handle($mockGateway);

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame('WAMID_EXISTING_123', $message->whatsapp_message_id);
    }

    /** 2. Database-backed claim is created in 'sending' state before gateway dispatch */
    public function test_database_claim_is_created_and_transitions_to_sent_on_success(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_success_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Hello there!',
            'status' => 'queued',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => true,
                'message_id' => 'WAMID_SUCCESS_456',
            ]);

        $job = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $job->handle($mockGateway);

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame('WAMID_SUCCESS_456', $message->whatsapp_message_id);

        $claim = WhatsAppOutboundClaim::where('business_id', $this->business->id)
            ->where('client_message_id', 'client_uuid_success_1')
            ->first();

        $this->assertNotNull($claim);
        $this->assertSame('sent', $claim->status);
        $this->assertSame('WAMID_SUCCESS_456', $claim->provider_message_id);
        $this->assertSame(1, $claim->attempts);
    }

    /** 3. Concurrent worker serialization: competing worker cannot double-send while claim is sending */
    public function test_concurrent_worker_is_blocked_when_claim_is_actively_sending(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_concurrent_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Concurrent check',
            'status' => 'queued',
        ]);

        // Pre-create claim actively in 'sending' state with a valid lease
        WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => $this->connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'status' => 'sending',
            'lease_until' => now()->addSeconds(30),
            'claim_token' => 'active-token-123',
            'attempts' => 1,
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $job->handle($mockGateway);

        // Gateway was not called; claim remains in sending
        $claim = WhatsAppOutboundClaim::where('client_message_id', 'client_uuid_concurrent_1')->first();
        $this->assertSame('sending', $claim->status);
    }

    /** 4. Ambiguous outcome: Timeout transitions claim to 'uncertain' and prohibits automatic resend */
    public function test_ambiguous_timeout_marks_claim_uncertain_and_blocks_blind_retry(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_timeout_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Order update',
            'status' => 'queued',
        ]);

        // Attempt 1: Gateway returns ambiguous timeout / 504
        $mockGateway1 = $this->createMock(WhatsAppGateway::class);
        $mockGateway1->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => false,
                'status_code' => 504,
                'error' => 'Gateway timeout waiting for WhatsApp socket ACK',
                'uncertain' => true,
            ]);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $job1->handle($mockGateway1);

        $message->refresh();
        $this->assertSame('uncertain', $message->status);

        $claim = WhatsAppOutboundClaim::where('client_message_id', 'client_uuid_timeout_1')->first();
        $this->assertNotNull($claim);
        $this->assertSame('uncertain', $claim->status);
        $this->assertStringContainsString('timeout', $claim->last_error);

        // Attempt 2: Queue retry must PROHIBIT automatic resend
        $mockGateway2 = $this->createMock(WhatsAppGateway::class);
        $mockGateway2->expects($this->never())->method('sendMessage');

        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $job2->handle($mockGateway2);

        // Claim and message stay uncertain, 0 duplicate sends
        $this->assertSame('uncertain', $message->fresh()->status);
        $this->assertSame('uncertain', $claim->fresh()->status);
    }

    /** 5. Interleaved webhook reconciles 'uncertain' claim and message to 'sent' */
    public function test_webhook_reconciles_uncertain_claim_to_sent(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_reconcile_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Reconciliation test',
            'status' => 'uncertain',
        ]);

        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => $this->connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'status' => 'uncertain',
            'attempts' => 1,
            'last_error' => 'Gateway timeout',
        ]);

        $processor = app(GatewayEventProcessor::class);
        $processor->process([
            'event_id' => 'evt_reconcile_001',
            'event_type' => 'message.sent',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'client_message_id' => 'client_uuid_reconcile_1',
                'whatsapp_message_id' => 'WAMID_RECONCILED_789',
            ],
        ]);

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame('WAMID_RECONCILED_789', $message->whatsapp_message_id);

        $claim->refresh();
        $this->assertSame('sent', $claim->status);
        $this->assertSame('WAMID_RECONCILED_789', $claim->provider_message_id);
    }

    /** 6. Human takeover during retry suppresses send and marks failed */
    public function test_human_takeover_during_retry_suppresses_send(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_takeover_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'AI suggestion',
            'status' => 'queued',
        ]);

        // Human operator takes over conversation
        $this->conversation->update(['handling_mode' => 'human']);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $job->handle($mockGateway);

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('suppressed_human_takeover', $message->metadata['failure_reason'] ?? null);
    }

    /** 7. Cross-business isolation: Identical client_message_id for different business creates distinct claims */
    public function test_cross_business_isolation_for_claims(): void
    {
        $business2 = Business::create([
            'name' => 'Burger Queen Hyd',
            'slug' => 'burger-queen-hyd',
            'type' => 'restaurant',
            'phone' => '+923007776655',
            'is_active' => true,
        ]);

        $connection2 = WhatsAppConnection::create([
            'business_id' => $business2->id,
            'session_id' => "business_{$business2->id}",
            'status' => 'connected',
            'phone_number' => '+923007776655',
        ]);

        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'shared_uuid_100',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Hello Biz 1',
            'status' => 'queued',
        ]);

        $customer2 = Customer::create([
            'business_id' => $business2->id,
            'name' => 'Fatima Customer',
            'phone' => '+923007776655',
            'whatsapp_jid' => '923007776655@s.whatsapp.net',
        ]);

        $conv2 = Conversation::create([
            'business_id' => $business2->id,
            'customer_id' => $customer2->id,
            'status' => 'active',
            'handling_mode' => 'ai',
            'channel' => 'whatsapp',
        ]);

        $msg2 = Message::create([
            'business_id' => $business2->id,
            'conversation_id' => $conv2->id,
            'client_message_id' => 'shared_uuid_100',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Hello Biz 2',
            'status' => 'queued',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->exactly(2))
            ->method('sendMessage')
            ->willReturn(['success' => true, 'message_id' => 'WAMID_OK']);

        (new SendWhatsAppMessage($this->business->id, $this->customer->whatsapp_jid, $msg1->content, ['client_message_id' => 'shared_uuid_100']))->handle($mockGateway);
        (new SendWhatsAppMessage($business2->id, '+923007776655@s.whatsapp.net', $msg2->content, ['client_message_id' => 'shared_uuid_100']))->handle($mockGateway);

        $claims = WhatsAppOutboundClaim::where('client_message_id', 'shared_uuid_100')->get();
        $this->assertCount(2, $claims);
        $this->assertEqualsCanonicalizing([$this->business->id, $business2->id], $claims->pluck('business_id')->toArray());
    }

    /** 8. Expired lease without acknowledgment transitions claim to 'uncertain' and prohibits automatic resend */
    public function test_expired_lease_without_acknowledgment_transitions_to_uncertain_and_blocks_resend(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_expired_lease_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Lease check',
            'status' => 'queued',
        ]);

        // Pre-create claim in 'sending' state whose lease expired 5 minutes ago without provider ACK
        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => $this->connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'status' => 'sending',
            'lease_until' => now()->subMinutes(5),
            'claim_token' => 'expired-token-123',
            'attempts' => 1,
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $job->handle($mockGateway);

        // Claim must transition to uncertain; automatic resend must be prohibited
        $claim->refresh();
        $this->assertSame('uncertain', $claim->status);
        $this->assertSame('lease_expired_without_acknowledgment', $claim->last_error);

        $message->refresh();
        $this->assertSame('uncertain', $message->status);
    }

    /** 9. Meta Cloud Gateway timeout and 5xx outcomes are classified as uncertain */
    public function test_meta_cloud_gateway_timeout_and_5xx_classified_as_uncertain(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response([
                'error' => ['message' => 'Internal server error from Meta upstream'],
            ], 504),
        ]);

        $metaConn = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => 'meta_sess_1',
            'status' => 'connected',
            'meta_phone_number_id' => '123456789',
            'meta_access_token' => 'EAAB_test_token',
        ]);

        $metaGateway = app(\App\Domain\WhatsApp\Services\MetaCloudGateway::class);
        $result = $metaGateway->sendMessage($metaConn, '923009998877', 'Hello from Meta');

        $this->assertFalse($result['success']);
        $this->assertTrue($result['uncertain']);
        $this->assertSame(504, $result['status_code']);
    }

    /** 10. Superseded menu flyer is suppressed when a newer customer turn and active cart exist */
    public function test_superseded_menu_flyer_is_suppressed_when_newer_turn_and_active_cart_exist(): void
    {
        $sourceMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Show me the menu',
            'turn_sequence' => 1,
            'status' => 'received',
        ]);

        $flyerMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_flyer_uuid_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Here is our menu flyer',
            'status' => 'queued',
            'metadata' => [
                'flyer_id' => 'flyer_hyd_001',
                'source_message_id' => $sourceMsg->id,
            ],
        ]);

        // Customer already progressed to turn 2
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'I want 2 Zinger Burgers',
            'turn_sequence' => 2,
            'status' => 'received',
        ]);

        // Conversation has active cart with items
        $cart = \App\Models\Cart::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'status' => 'active',
        ]);
        $category = \App\Models\MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
        ]);
        $item = \App\Models\MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);
        \App\Models\CartItem::create([
            'cart_id' => $cart->id,
            'menu_item_id' => $item->id,
            'item_name_snapshot' => 'Zinger Burger',
            'quantity' => 2,
            'unit_price' => 550,
            'line_total' => 1100,
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $flyerMsg->content,
            ['client_message_id' => $flyerMsg->client_message_id]
        );

        $job->handle($mockGateway);

        $flyerMsg->refresh();
        $this->assertSame('failed', $flyerMsg->status);
        $this->assertSame('superseded_menu_flyer', $flyerMsg->metadata['failure_reason'] ?? null);
    }

    /** 11. GatewayEventProcessor message.uncertain handling and monotonic protection against failed downgrades */
    public function test_gateway_event_processor_message_uncertain_and_monotonic_protection(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_monotonic_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Monotonic test',
            'status' => 'queued',
        ]);

        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => $this->connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'status' => 'sending',
            'attempts' => 1,
            'lease_until' => now()->addSeconds(30),
        ]);

        $processor = app(GatewayEventProcessor::class);

        // 1. Dispatch message.uncertain event
        $processor->process([
            'event_id' => 'evt_uncertain_001',
            'event_type' => 'message.uncertain',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'client_message_id' => 'client_uuid_monotonic_1',
                'error' => 'Ambiguous socket error',
            ],
        ]);

        $this->assertSame('uncertain', $message->fresh()->status);
        $this->assertSame('uncertain', $claim->fresh()->status);

        // 2. Dispatch message.failed: must NEVER downgrade 'uncertain' to 'failed'
        $processor->process([
            'event_id' => 'evt_failed_blocked_001',
            'event_type' => 'message.failed',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'client_message_id' => 'client_uuid_monotonic_1',
                'error' => 'Late socket disconnect',
            ],
        ]);

        $this->assertSame('uncertain', $message->fresh()->status, 'Status must remain uncertain; cannot downgrade to failed');
        $this->assertSame('uncertain', $claim->fresh()->status, 'Claim must remain uncertain; cannot downgrade to failed');

        // 3. Dispatch message.sent: advances 'uncertain' to 'sent'
        $processor->process([
            'event_id' => 'evt_sent_001',
            'event_type' => 'message.sent',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'client_message_id' => 'client_uuid_monotonic_1',
                'whatsapp_message_id' => 'WAMID_MONOTONIC_999',
            ],
        ]);

        $this->assertSame('sent', $message->fresh()->status);
        $this->assertSame('sent', $claim->fresh()->status);
        $this->assertSame('WAMID_MONOTONIC_999', $claim->fresh()->provider_message_id);

        // 4. Dispatch message.failed again: must NEVER downgrade 'sent' to 'failed'
        $processor->process([
            'event_id' => 'evt_failed_blocked_002',
            'event_type' => 'message.failed',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'client_message_id' => 'client_uuid_monotonic_1',
                'error' => 'Unrelated gateway error',
            ],
        ]);

        $this->assertSame('sent', $message->fresh()->status, 'Status must remain sent; cannot downgrade to failed');
        $this->assertSame('sent', $claim->fresh()->status, 'Claim must remain sent; cannot downgrade to failed');
    }

    /** 12. Supplementary Cache::lock serializes concurrent worker execution */
    public function test_supplementary_cache_lock_skips_when_lock_is_held_by_another_worker(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_cache_lock_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Cache lock test',
            'status' => 'queued',
        ]);

        // Simulate another worker already holding the cache lock
        $lockKey = "whatsapp:send_worker:{$this->business->id}:client_uuid_cache_lock_1";
        $heldLock = \Illuminate\Support\Facades\Cache::lock($lockKey, 30);
        $this->assertTrue($heldLock->get(), 'Failed to acquire test cache lock');

        try {
            $mockGateway = $this->createMock(WhatsAppGateway::class);
            $mockGateway->expects($this->never())->method('sendMessage');

            $job = new SendWhatsAppMessage(
                $this->business->id,
                $this->customer->whatsapp_jid,
                $message->content,
                ['client_message_id' => 'client_uuid_cache_lock_1']
            );

            $job->handle($mockGateway);

            // Message remains queued, claim was not created
            $this->assertSame('queued', $message->fresh()->status);
            $this->assertNull(WhatsAppOutboundClaim::where('client_message_id', 'client_uuid_cache_lock_1')->first());
        } finally {
            $heldLock->release();
        }
    }

    /** 13. Concurrent webhook reconciliation prevents late gateway timeout from downgrading status */
    public function test_concurrent_webhook_reconciliation_prevents_late_timeout_from_downgrading_status(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_concurrent_webhook_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Concurrent race test',
            'status' => 'queued',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->method('sendMessage')->willReturnCallback(function () use ($message) {
            // Simulate a webhook arriving concurrently during gateway HTTP dispatch
            $claim = WhatsAppOutboundClaim::where('client_message_id', $message->client_message_id)->first();
            $claim?->update([
                'status' => 'sent',
                'provider_message_id' => 'WAMID_CONCURRENT_WEBHOOK_999',
                'lease_until' => null,
            ]);

            $message->update([
                'status' => 'sent',
                'whatsapp_message_id' => 'WAMID_CONCURRENT_WEBHOOK_999',
            ]);

            // Gateway HTTP call subsequently times out
            return [
                'success' => false,
                'uncertain' => true,
                'status_code' => 504,
                'error' => 'Gateway timeout after provider socket dispatch',
            ];
        });

        $job = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $job->handle($mockGateway);

        // Assert neither claim nor message was downgraded to 'uncertain'
        $claim = WhatsAppOutboundClaim::where('client_message_id', $message->client_message_id)->first();
        $this->assertNotNull($claim);
        $this->assertSame('sent', $claim->status, 'Claim must not be downgraded from sent to uncertain by late timeout');
        $this->assertSame('WAMID_CONCURRENT_WEBHOOK_999', $claim->provider_message_id);

        $message->refresh();
        $this->assertSame('sent', $message->status, 'Message must not be downgraded from sent to uncertain by late timeout');
        $this->assertSame('WAMID_CONCURRENT_WEBHOOK_999', $message->whatsapp_message_id);
    }

    /** 14. UniqueConstraintViolationException without matching claim is rethrown */
    public function test_unique_constraint_violation_without_matching_claim_rethrows(): void
    {
        $mockGateway = $this->createMock(WhatsAppGateway::class);

        // Listen on WhatsAppOutboundClaim creation to throw an artificial UniqueConstraintViolationException
        WhatsAppOutboundClaim::creating(function () {
            throw new \Illuminate\Database\UniqueConstraintViolationException(
                'pgsql',
                'INSERT INTO unrelated_table ...',
                [],
                new \Exception('Unrelated unique constraint violation')
            );
        });

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

        try {
            $job = new SendWhatsAppMessage(
                $this->business->id,
                $this->customer->whatsapp_jid,
                'Testing rethrow',
                ['client_message_id' => 'client_uuid_unmatched_unique_1']
            );

            $job->handle($mockGateway);
        } finally {
            // Clear the model listener so other tests aren't affected
            WhatsAppOutboundClaim::flushEventListeners();
        }
    }

    /** 15. Compound identity (business_id, connection_id, client_message_id) isolates different connections */
    public function test_compound_identity_permits_independent_claims_across_different_connections(): void
    {
        $conn2 = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => 'business_conn_2',
            'status' => 'connected',
            'phone_number' => '923001112233',
        ]);

        $claimConn1 = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $this->connection->id,
            'client_message_id' => 'shared_client_id_001',
            'status' => 'sent',
            'provider_message_id' => 'PROV_CONN_1',
            'attempts' => 1,
        ]);

        // Same business_id and same client_message_id, but different connection_id
        $claimConn2 = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $conn2->id,
            'client_message_id' => 'shared_client_id_001',
            'status' => 'sending',
            'attempts' => 1,
        ]);

        $this->assertNotEquals($claimConn1->id, $claimConn2->id);
        $this->assertSame((string) $this->connection->id, $claimConn1->connection_id);
        $this->assertSame((string) $conn2->id, $claimConn2->connection_id);
        $this->assertSame('sent', $claimConn1->status);
        $this->assertSame('sending', $claimConn2->status);
    }
}
