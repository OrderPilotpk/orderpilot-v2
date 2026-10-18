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

    /** 16. Authoritative delivered/read callbacks recover failed/uncertain message and preserve audit error */
    public function test_local_failed_message_recovers_to_delivered_and_read_preserving_audit(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_failed_recover_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Delivery status recovery test',
            'status' => 'failed',
            'whatsapp_message_id' => 'WAMID_RECOVER_001',
            'metadata' => [
                'last_gateway_error' => 'Connection timed out after 30000ms',
            ],
        ]);

        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $this->connection->id,
            'client_message_id' => $message->client_message_id,
            'provider_message_id' => 'WAMID_RECOVER_001',
            'status' => 'failed',
            'last_error' => 'Connection timed out after 30000ms',
            'attempts' => 1,
        ]);

        $processor = app(GatewayEventProcessor::class);

        // Ingest 'delivered' callback with timestamp
        $processor->process([
            'event_id' => 'evt_status_delivered_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_RECOVER_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'delivered',
                'timestamp' => 1729190400,
            ],
        ]);

        $message->refresh();
        $this->assertSame('delivered', $message->status, 'Authoritative delivered status must recover failed message');
        $this->assertNotNull($message->delivered_at);
        $this->assertSame(1729190400, $message->delivered_at->timestamp);
        $this->assertSame('Connection timed out after 30000ms', $message->metadata['recovered_from_failure'] ?? null);

        $claim->refresh();
        $this->assertSame('delivered', $claim->status, 'Outbound claim must recover to delivered');
        $this->assertNull($claim->lease_until);

        // Next, ingest 'read' callback
        $processor->process([
            'event_id' => 'evt_status_read_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_RECOVER_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'read',
                'timestamp' => 1729190500,
            ],
        ]);

        $message->refresh();
        $this->assertSame('read', $message->status);
        $this->assertNotNull($message->read_at);
        $this->assertSame(1729190500, $message->read_at->timestamp);

        // Late out-of-order 'delivered' callback must NOT downgrade 'read'
        $processor->process([
            'event_id' => 'evt_status_delivered_late_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_RECOVER_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'delivered',
                'timestamp' => 1729190400,
            ],
        ]);

        $message->refresh();
        $this->assertSame('read', $message->status, 'Delayed delivered callback must not downgrade read status');
    }

    /** 17. Outbound claim is reconciled and lease cleared on status update */
    public function test_outbound_claim_reconciled_and_lease_cleared_on_status_update(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_claim_sync_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Testing claim reconciliation',
            'status' => 'sending',
        ]);

        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $this->connection->id,
            'client_message_id' => $message->client_message_id,
            'status' => 'sending',
            'lease_until' => now()->addSeconds(30),
            'attempts' => 1,
        ]);

        $processor = app(GatewayEventProcessor::class);

        $processor->process([
            'event_id' => 'evt_claim_sync_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_CLAIM_SYNC_123',
                'client_message_id' => $message->client_message_id,
                'status' => 'delivered',
                'timestamp' => 1729190600,
            ],
        ]);

        $message->refresh();
        $this->assertSame('delivered', $message->status);
        $this->assertSame('WAMID_CLAIM_SYNC_123', $message->whatsapp_message_id);

        $claim->refresh();
        $this->assertSame('delivered', $claim->status);
        $this->assertSame('WAMID_CLAIM_SYNC_123', $claim->provider_message_id);
        $this->assertNull($claim->lease_until);
    }

    /** 18. Meta failed status captures provider errors payload in metadata */
    public function test_meta_failed_status_captures_errors_payload_in_metadata(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_meta_fail_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Testing meta failure payload capture',
            'status' => 'sent',
            'whatsapp_message_id' => 'wamid.HBgMOTIzMDAxMjM0NTY3FQIAERgSRjQ2NUU1QzND...',
        ]);

        $processor = app(GatewayEventProcessor::class);

        $processor->process([
            'event_id' => 'evt_meta_fail_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => $message->whatsapp_message_id,
                'status' => 'failed',
                'errors' => [
                    [
                        'code' => 131026,
                        'title' => 'Message Undeliverable',
                        'message' => 'The recipient phone number is not valid',
                    ],
                ],
                'error_code' => 131026,
                'error' => 'The recipient phone number is not valid',
            ],
        ]);

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertNotNull($message->metadata);
        $this->assertSame(131026, $message->metadata['provider_error_code'] ?? null);
        $this->assertSame('The recipient phone number is not valid', $message->metadata['last_gateway_error'] ?? null);
        $this->assertIsArray($message->metadata['provider_errors'] ?? null);
    }

    /** 19. Uncorrelated Meta wamid remains safely unresolved without heuristic guessing */
    public function test_uncorrelated_meta_wamid_remains_safely_unresolved_without_heuristic_guessing(): void
    {
        // An uncertain message exists for the customer, without a known wamid
        $uncertainMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_uncertain_meta_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Unacknowledged send awaiting provider receipt',
            'status' => 'uncertain',
            'whatsapp_message_id' => null,
        ]);

        $processor = app(GatewayEventProcessor::class);

        // Meta delivers a status update for an unknown wamid with the same recipient phone
        $result = $processor->process([
            'event_id' => 'evt_unknown_wamid_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'wamid.HBgMOTIzMDAxMjM0NTY3FQIAERgSRjQ2NUU1QzND_UNKNOWN',
                'recipient_id' => '923009998877',
                'status' => 'delivered',
                'timestamp' => 1729190700,
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'unknown_message'], $result);

        // The uncertain message MUST NOT be heuristically updated
        $uncertainMessage->refresh();
        $this->assertSame('uncertain', $uncertainMessage->status);
        $this->assertNull($uncertainMessage->whatsapp_message_id);
    }

    /** 20. Read before delivered retains read and records both timestamps without fabrication */
    public function test_read_before_delivered_retains_read_and_records_both_timestamps(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_read_first_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Testing out of order read before delivered',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_READ_FIRST_1',
        ]);

        $processor = app(GatewayEventProcessor::class);

        // 1. Ingest 'read' first with timestamp 1729190800
        $processor->process([
            'event_id' => 'evt_read_first_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_READ_FIRST_1',
                'status' => 'read',
                'timestamp' => 1729190800,
            ],
        ]);

        $message->refresh();
        $this->assertSame('read', $message->status);
        $this->assertNotNull($message->read_at);
        $this->assertSame(1729190800, $message->read_at->timestamp);
        $this->assertNull($message->delivered_at, 'Read callback must not fabricate delivered_at timestamp');

        // 2. Delayed 'delivered' callback arrives with timestamp 1729190750
        $processor->process([
            'event_id' => 'evt_delivered_second_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_READ_FIRST_1',
                'status' => 'delivered',
                'timestamp' => 1729190750,
            ],
        ]);

        $message->refresh();
        // Status MUST stay 'read'
        $this->assertSame('read', $message->status, 'Status must not regress to delivered');
        $this->assertNotNull($message->delivered_at, 'Late delivered callback must record delivered_at');
        $this->assertSame(1729190750, $message->delivered_at->timestamp);
    }

    /** 21. Cross-connection isolation rejects status updates from a different connection */
    public function test_cross_connection_isolation_rejects_status_update_from_different_connection(): void
    {
        $connectionB = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => "business_{$this->business->id}_conn_b",
            'status' => 'connected',
            'phone_number' => '+923007654321',
        ]);

        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_conn_iso_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Message owned by connection A',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_CONN_A_001',
        ]);

        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $this->connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'provider_message_id' => $message->whatsapp_message_id,
            'status' => 'sent',
            'attempts' => 1,
        ]);

        $processor = app(GatewayEventProcessor::class);

        // Status update arrives on connection B for the message owned by connection A
        $result = $processor->process([
            'event_id' => 'evt_conn_b_tamper_1',
            'event_type' => 'message.status',
            'session_id' => $connectionB->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_CONN_A_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'delivered',
                'timestamp' => 1729190900,
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'connection_mismatch'], $result);

        $message->refresh();
        $this->assertSame('sent', $message->status, 'Message owned by connection A must remain unchanged');
        $this->assertNull($message->delivered_at);

        $claim->refresh();
        $this->assertSame('sent', $claim->status, 'Claim under connection A must remain unchanged');
    }

    /** 22. Conflicting client_message_id and provider_message_id are rejected */
    public function test_conflicting_client_and_provider_message_ids_rejected(): void
    {
        $messageA = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_id_conflict_a',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Message A',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_CONFL_A',
        ]);

        $messageB = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_id_conflict_b',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Message B',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_CONFL_B',
        ]);

        $processor = app(GatewayEventProcessor::class);

        // Send status event where wamid points to Message A, but client_message_id points to Message B
        $result = $processor->process([
            'event_id' => 'evt_conflict_id_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_CONFL_A',
                'client_message_id' => 'client_id_conflict_b',
                'status' => 'delivered',
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'conflicting_identifiers'], $result);

        $this->assertSame('sent', $messageA->fresh()->status);
        $this->assertSame('sent', $messageB->fresh()->status);

        // Send status event where wamid is known for Message A, but client_message_id is an unknown mismatched ID
        $result2 = $processor->process([
            'event_id' => 'evt_conflict_id_2',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_CONFL_A',
                'client_message_id' => 'client_unknown_mismatch',
                'status' => 'delivered',
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'conflicting_identifiers'], $result2);
        $this->assertSame('sent', $messageA->fresh()->status);
    }

    /** 23. Sent message only transitions to failed with authoritative provider evidence */
    public function test_sent_message_only_transitions_to_failed_with_authoritative_provider_evidence(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_auth_fail_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Authoritative failure test',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_AUTH_FAIL_001',
        ]);

        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $this->connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'provider_message_id' => $message->whatsapp_message_id,
            'status' => 'sent',
            'attempts' => 1,
        ]);

        $processor = app(GatewayEventProcessor::class);

        // Authoritative provider rejection payload
        $processor->process([
            'event_id' => 'evt_auth_failed_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_AUTH_FAIL_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'failed',
                'errors' => [
                    [
                        'code' => 131047,
                        'title' => 'Re-engagement message',
                        'message' => 'More than 24 hours have passed since the customer last replied',
                    ],
                ],
                'error_code' => 131047,
                'error' => 'More than 24 hours have passed since the customer last replied',
            ],
        ]);

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame(131047, $message->metadata['provider_error_code'] ?? null);
        $this->assertSame('More than 24 hours have passed since the customer last replied', $message->metadata['last_gateway_error'] ?? null);

        $claim->refresh();
        $this->assertSame('failed', $claim->status);
        $this->assertNull($claim->lease_until);
        $this->assertSame('More than 24 hours have passed since the customer last replied', $claim->last_error);
    }

    /** 24. Unverified or timeout payload cannot downgrade sent message to failed */
    public function test_unverified_or_timeout_payload_cannot_downgrade_sent_message_to_failed(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_timeout_fail_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Message protected from timeout downgrade',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_TIMEOUT_PROTECT_001',
        ]);

        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $this->connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'provider_message_id' => $message->whatsapp_message_id,
            'status' => 'sent',
            'attempts' => 1,
        ]);

        $processor = app(GatewayEventProcessor::class);

        // 1. Attempt downgrade using transport timeout error
        $result = $processor->process([
            'event_id' => 'evt_timeout_attempt_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_TIMEOUT_PROTECT_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'failed',
                'error' => 'Connection timed out after 30000ms',
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'backward_or_identical_status'], $result);
        $this->assertSame('sent', $message->fresh()->status, 'Sent message must not downgrade on timeout');
        $this->assertSame('sent', $claim->fresh()->status, 'Claim must not downgrade on timeout');

        // 2. Attempt downgrade with empty/unverified error payload
        $result2 = $processor->process([
            'event_id' => 'evt_unverified_attempt_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_TIMEOUT_PROTECT_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'failed',
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'backward_or_identical_status'], $result2);
        $this->assertSame('sent', $message->fresh()->status, 'Sent message must not downgrade without provider evidence');
        $this->assertSame('sent', $claim->fresh()->status);

        // 3. Attempt downgrade with generic free-form errors ("Gateway unavailable", "Connection refused")
        $result3 = $processor->process([
            'event_id' => 'evt_generic_err_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_TIMEOUT_PROTECT_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'failed',
                'error' => 'Gateway unavailable',
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'backward_or_identical_status'], $result3);
        $this->assertSame('sent', $message->fresh()->status, 'Sent message must not downgrade on generic gateway unavailable text');
        $this->assertSame('sent', $claim->fresh()->status);

        $result4 = $processor->process([
            'event_id' => 'evt_generic_err_2',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_TIMEOUT_PROTECT_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'failed',
                'error' => 'Connection refused',
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'backward_or_identical_status'], $result4);
        $this->assertSame('sent', $message->fresh()->status, 'Sent message must not downgrade on generic connection refused text');
        $this->assertSame('sent', $claim->fresh()->status);
    }

    /** 25. Baileys raw status 0 and numeric provider error codes are accepted as authoritative rejection */
    public function test_baileys_raw_error_status_and_provider_error_code_accepted_as_authoritative(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_raw_status_fail_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Baileys raw status failure test',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_BAILEYS_RAW_FAIL_001',
        ]);

        $claim = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $this->connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'provider_message_id' => $message->whatsapp_message_id,
            'status' => 'sent',
            'attempts' => 1,
        ]);

        $processor = app(GatewayEventProcessor::class);

        // 1. Baileys server error ACK (raw_status => 0)
        $result = $processor->process([
            'event_id' => 'evt_baileys_err_ack_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_BAILEYS_RAW_FAIL_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'failed',
                'raw_status' => 0,
            ],
        ]);

        $this->assertSame(['status' => 'processed'], $result);
        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame('failed', $claim->fresh()->status);
        $this->assertSame(0, $message->fresh()->metadata['provider_error_code'] ?? null);

        // 2. Numeric provider_error_code on another message
        $message2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_uuid_provider_code_fail_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Provider error code failure test',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_PROV_CODE_FAIL_001',
        ]);

        $claim2 = WhatsAppOutboundClaim::create([
            'business_id' => $this->business->id,
            'connection_id' => (string) $this->connection->id,
            'message_id' => $message2->id,
            'client_message_id' => $message2->client_message_id,
            'provider_message_id' => $message2->whatsapp_message_id,
            'status' => 'sent',
            'attempts' => 1,
        ]);

        $result2 = $processor->process([
            'event_id' => 'evt_prov_code_fail_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_PROV_CODE_FAIL_001',
                'client_message_id' => $message2->client_message_id,
                'status' => 'failed',
                'provider_error_code' => 131026,
            ],
        ]);

        $this->assertSame(['status' => 'processed'], $result2);
        $this->assertSame('failed', $message2->fresh()->status);
        $this->assertSame('failed', $claim2->fresh()->status);
        $this->assertSame(131026, $message2->fresh()->metadata['provider_error_code'] ?? null);
    }

    /** 26. In multi-connection setups, unverified status updates fail closed */
    public function test_unverified_message_in_multi_connection_business_fails_closed(): void
    {
        // Add a second connection to the business
        $connectionB = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => "business_{$this->business->id}_second",
            'status' => 'connected',
            'phone_number' => '+923005554433',
        ]);

        // Create an unverified message (no claim, no conversation connection_id, no metadata)
        $unverifiedConversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'status' => 'active',
            'channel' => 'whatsapp',
            'remote_jid' => '923009998877@s.whatsapp.net',
        ]);

        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $unverifiedConversation->id,
            'client_message_id' => 'client_uuid_unverified_multi_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Unverified message in multi-connection business',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_UNVERIFIED_MULTI_001',
        ]);

        $processor = app(GatewayEventProcessor::class);

        // Status update arrives on connection A
        $resultA = $processor->process([
            'event_id' => 'evt_multi_fail_closed_a',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_UNVERIFIED_MULTI_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'delivered',
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'connection_mismatch'], $resultA);
        $this->assertSame('sent', $message->fresh()->status, 'Message must not update when connection ownership is unverified in multi-conn business');

        // Status update arrives on connection B
        $resultB = $processor->process([
            'event_id' => 'evt_multi_fail_closed_b',
            'event_type' => 'message.status',
            'session_id' => $connectionB->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_UNVERIFIED_MULTI_001',
                'client_message_id' => $message->client_message_id,
                'status' => 'delivered',
            ],
        ]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'connection_mismatch'], $resultB);
        $this->assertSame('sent', $message->fresh()->status);
    }

    /** 27. In single-connection setups, legacy unverified messages pass ownership verification */
    public function test_legacy_message_in_single_connection_business_passes_ownership(): void
    {
        // Business has only 1 connection ($this->connection)
        $this->assertSame(1, WhatsAppConnection::where('business_id', $this->business->id)->count());

        $legacyConversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'status' => 'active',
            'channel' => 'whatsapp',
            'remote_jid' => '923009998877@s.whatsapp.net',
        ]);

        $legacyMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $legacyConversation->id,
            'client_message_id' => 'client_uuid_legacy_single_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Legacy message in single connection business',
            'status' => 'sent',
            'whatsapp_message_id' => 'WAMID_LEGACY_SINGLE_001',
        ]);

        $processor = app(GatewayEventProcessor::class);

        $result = $processor->process([
            'event_id' => 'evt_legacy_single_1',
            'event_type' => 'message.status',
            'session_id' => $this->connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'WAMID_LEGACY_SINGLE_001',
                'client_message_id' => $legacyMessage->client_message_id,
                'status' => 'delivered',
                'timestamp' => 1729191000,
            ],
        ]);

        $this->assertSame(['status' => 'processed'], $result);
        $this->assertSame('delivered', $legacyMessage->fresh()->status);
    }

    /** Gate A Regression 1: HTTP 408 Request Timeout marks claim uncertain and blocks resend */
    public function test_gate_a_http_408_request_timeout_marks_claim_uncertain_and_blocks_resend(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_gate_a_408',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Gate A 408 Test',
            'status' => 'queued',
        ]);

        $mockGateway1 = $this->createMock(WhatsAppGateway::class);
        $mockGateway1->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => false,
                'status_code' => 408,
                'error' => 'Request Timeout',
            ]);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job1->handle($mockGateway1);

        $claim = WhatsAppOutboundClaim::where('client_message_id', 'client_gate_a_408')->first();
        $this->assertNotNull($claim);
        $this->assertSame('uncertain', $claim->status);
        $this->assertSame('uncertain', $message->fresh()->status);

        // Subsequent queue attempt must NOT resend
        $mockGateway2 = $this->createMock(WhatsAppGateway::class);
        $mockGateway2->expects($this->never())->method('sendMessage');

        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job2->handle($mockGateway2);

        $this->assertSame('uncertain', $claim->fresh()->status);
        $this->assertSame('uncertain', $message->fresh()->status);
    }

    /** Gate A Regression 2: HTTP 429 Too Many Requests marks claim uncertain and blocks resend */
    public function test_gate_a_http_429_too_many_requests_marks_claim_uncertain_and_blocks_resend(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_gate_a_429',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Gate A 429 Test',
            'status' => 'queued',
        ]);

        $mockGateway1 = $this->createMock(WhatsAppGateway::class);
        $mockGateway1->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => false,
                'status_code' => 429,
                'error' => 'Outbound send in progress for this client_message_id',
            ]);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job1->handle($mockGateway1);

        $claim = WhatsAppOutboundClaim::where('client_message_id', 'client_gate_a_429')->first();
        $this->assertNotNull($claim);
        $this->assertSame('uncertain', $claim->status);
        $this->assertSame('uncertain', $message->fresh()->status);

        // Subsequent attempt must NOT resend
        $mockGateway2 = $this->createMock(WhatsAppGateway::class);
        $mockGateway2->expects($this->never())->method('sendMessage');

        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job2->handle($mockGateway2);

        $this->assertSame('uncertain', $claim->fresh()->status);
        $this->assertSame('uncertain', $message->fresh()->status);
    }

    /** Gate A Regression 3: HTTP 500 Internal Server Error marks claim uncertain and blocks resend */
    public function test_gate_a_http_500_internal_error_marks_claim_uncertain_and_blocks_resend(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_gate_a_500',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Gate A 500 Test',
            'status' => 'queued',
        ]);

        $mockGateway1 = $this->createMock(WhatsAppGateway::class);
        $mockGateway1->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => false,
                'status_code' => 500,
                'error' => 'Internal gateway crash after dispatch',
            ]);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job1->handle($mockGateway1);

        $claim = WhatsAppOutboundClaim::where('client_message_id', 'client_gate_a_500')->first();
        $this->assertNotNull($claim);
        $this->assertSame('uncertain', $claim->status);
        $this->assertSame('uncertain', $message->fresh()->status);

        // Subsequent attempt must NOT resend
        $mockGateway2 = $this->createMock(WhatsAppGateway::class);
        $mockGateway2->expects($this->never())->method('sendMessage');

        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job2->handle($mockGateway2);

        $this->assertSame('uncertain', $claim->fresh()->status);
        $this->assertSame('uncertain', $message->fresh()->status);
    }

    /** Gate A Regression 4: HTTP 504 Gateway Timeout preserves claim and blocks resend */
    public function test_gate_a_http_504_gateway_timeout_preserves_claim_and_blocks_resend(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_gate_a_504',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Gate A 504 Test',
            'status' => 'queued',
        ]);

        $mockGateway1 = $this->createMock(WhatsAppGateway::class);
        $mockGateway1->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => false,
                'status_code' => 504,
                'error' => 'Upstream gateway socket timed out',
                'uncertain' => true,
            ]);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job1->handle($mockGateway1);

        $claim = WhatsAppOutboundClaim::where('client_message_id', 'client_gate_a_504')->first();
        $this->assertNotNull($claim);
        $this->assertSame('uncertain', $claim->status);
        $this->assertSame('uncertain', $message->fresh()->status);

        // Claim must NOT be deleted and queue retry must never invoke gateway
        $mockGateway2 = $this->createMock(WhatsAppGateway::class);
        $mockGateway2->expects($this->never())->method('sendMessage');

        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job2->handle($mockGateway2);

        $this->assertSame('uncertain', $claim->fresh()->status);
        $this->assertSame('uncertain', $message->fresh()->status);
    }

    /** Gate A Regression 5: Lost ACK connection exception marks claim uncertain and blocks resend */
    public function test_gate_a_lost_ack_connection_exception_marks_claim_uncertain_and_blocks_resend(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_gate_a_lost_ack',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Gate A Lost ACK Test',
            'status' => 'queued',
        ]);

        $mockGateway1 = $this->createMock(WhatsAppGateway::class);
        $mockGateway1->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => false,
                'status_code' => 504,
                'error' => 'cURL error 28: Operation timed out after 10000 milliseconds with 0 bytes received',
                'uncertain' => true,
            ]);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job1->handle($mockGateway1);

        $claim = WhatsAppOutboundClaim::where('client_message_id', 'client_gate_a_lost_ack')->first();
        $this->assertNotNull($claim);
        $this->assertSame('uncertain', $claim->status);
        $this->assertSame('uncertain', $message->fresh()->status);

        // Subsequent attempt must NOT resend
        $mockGateway2 = $this->createMock(WhatsAppGateway::class);
        $mockGateway2->expects($this->never())->method('sendMessage');

        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job2->handle($mockGateway2);

        $this->assertSame('uncertain', $claim->fresh()->status);
        $this->assertSame('uncertain', $message->fresh()->status);
    }

    /** Gate A Regression 6: Definitive pre-send failure updates claim to pending_retry without deletion and retries */
    public function test_gate_a_definite_pre_send_failure_updates_claim_to_pending_retry_without_deletion(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_gate_a_pre_send_retry',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Gate A Pre Send Retry Test',
            'status' => 'queued',
        ]);

        $mockGateway1 = $this->createMock(WhatsAppGateway::class);
        $mockGateway1->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => false,
                'status_code' => 503,
                'error' => 'Connection refused: local gateway process not reachable',
                'retryable' => true,
                'definitive_pre_send' => true,
                'uncertain' => false,
            ]);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );

        $caughtException = false;
        try {
            $job1->handle($mockGateway1);
        } catch (\RuntimeException $e) {
            $caughtException = true;
            $this->assertStringContainsString('definitive pre-send', $e->getMessage());
        }

        $this->assertTrue($caughtException);

        // Claim must NOT be deleted; it transitions to pending_retry
        $claim = WhatsAppOutboundClaim::where('client_message_id', 'client_gate_a_pre_send_retry')->first();
        $this->assertNotNull($claim);
        $this->assertSame('pending_retry', $claim->status);
        $this->assertSame(1, $claim->attempts);
        $this->assertSame('queued', $message->fresh()->status);

        // Second queue attempt re-claims the existing claim and succeeds
        $mockGateway2 = $this->createMock(WhatsAppGateway::class);
        $mockGateway2->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => true,
                'message_id' => 'WAMID_PRE_SEND_RETRY_OK_789',
            ]);

        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job2->handle($mockGateway2);

        $claim->refresh();
        $this->assertSame('sent', $claim->status);
        $this->assertSame('WAMID_PRE_SEND_RETRY_OK_789', $claim->provider_message_id);
        $this->assertSame(2, $claim->attempts);
        $this->assertSame('sent', $message->fresh()->status);
    }

    /** Gate A Regression 7: Duplicate queue execution never double-sends to gateway */
    public function test_gate_a_duplicate_queue_execution_never_double_sends_to_gateway(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'client_gate_a_dup_queue',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Gate A Duplicate Queue Test',
            'status' => 'queued',
        ]);

        // First attempt succeeds
        $mockGateway1 = $this->createMock(WhatsAppGateway::class);
        $mockGateway1->expects($this->once())
            ->method('sendMessage')
            ->willReturn([
                'success' => true,
                'message_id' => 'WAMID_DUP_QUEUE_101',
            ]);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job1->handle($mockGateway1);

        $this->assertSame('sent', $message->fresh()->status);

        // Duplicate queue execution runs for identical client_message_id
        $mockGateway2 = $this->createMock(WhatsAppGateway::class);
        $mockGateway2->expects($this->never())->method('sendMessage');

        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => $message->client_message_id]
        );
        $job2->handle($mockGateway2);

        $this->assertSame('sent', $message->fresh()->status);
        $this->assertSame(1, WhatsAppOutboundClaim::where('client_message_id', 'client_gate_a_dup_queue')->count());
    }
}
