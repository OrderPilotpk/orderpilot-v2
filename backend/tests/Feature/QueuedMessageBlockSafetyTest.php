<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QueuedMessageBlockSafetyTest extends TestCase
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
            'name' => 'Burger House',
            'slug' => 'burger-house',
            'type' => 'restaurant',
            'settings' => [
                'features' => [
                    'baileys_gateway' => true,
                ],
            ],
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Usman Tariq',
            'phone' => '+923001122334',
            'whatsapp_jid' => '923001122334@s.whatsapp.net',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923001122334@s.whatsapp.net',
            'canonical_reply_jid' => '923001122334@s.whatsapp.net',
            'handling_mode' => 'human',
            'ai_status' => 'normal',
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => (string) $this->business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);
    }

    /**
     * Scenario 1: Operator message queued, then conversation blocked: gateway never called.
     */
    public function test_operator_message_queued_then_conversation_blocked_suppresses_delivery(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'op-msg-blocked-1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Your order is being prepared',
            'status' => 'queued',
        ]);

        // Conversation is blocked before the queue job runs
        $this->conversation->update([
            'blocked_at' => now(),
            'blocked_by' => 'staff_user_1',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'op-msg-blocked-1']
        );

        $job->handle($mockGateway);

        $freshMsg = $message->fresh();
        $this->assertEquals('failed', $freshMsg->status);
        $this->assertEquals('conversation_blocked', $freshMsg->metadata['failure_reason'] ?? null);
    }

    /**
     * Scenario 2: AI message queued, then conversation blocked: gateway never called.
     */
    public function test_ai_message_queued_then_conversation_blocked_suppresses_delivery(): void
    {
        $this->conversation->update(['handling_mode' => 'ai']);

        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'ai-msg-blocked-1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Here is our menu',
            'status' => 'queued',
        ]);

        // Conversation is blocked
        $this->conversation->update([
            'blocked_at' => now(),
            'blocked_by' => 'staff_user_1',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'ai-msg-blocked-1']
        );

        $job->handle($mockGateway);

        $freshMsg = $message->fresh();
        $this->assertEquals('failed', $freshMsg->status);
        $this->assertEquals('conversation_blocked', $freshMsg->metadata['failure_reason'] ?? null);
    }

    /**
     * Scenario 3: Non-blocked operator message: delivery still permitted.
     */
    public function test_non_blocked_operator_message_delivery_still_permitted(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'op-msg-ok-1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Thank you for your order!',
            'status' => 'queued',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'message_id' => 'wa-sent-op-123']);

        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'op-msg-ok-1']
        );

        $job->handle($mockGateway);

        $freshMsg = $message->fresh();
        $this->assertEquals('sent', $freshMsg->status);
        $this->assertEquals('wa-sent-op-123', $freshMsg->whatsapp_message_id);
    }

    /**
     * Scenario 4: AI message with valid existing handoff acknowledgement: existing policy preserved.
     */
    public function test_ai_handoff_acknowledgement_preserved_when_not_blocked(): void
    {
        // Conversation is in human mode, but not blocked
        $this->conversation->update(['handling_mode' => 'human']);

        $ackMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'ai-ack-msg-1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'I am handing you over to a human agent.',
            'status' => 'queued',
            'metadata' => [
                'is_handoff_acknowledgement' => true,
            ],
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'message_id' => 'wa-ack-sent-456']);

        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $ackMessage->content,
            ['client_message_id' => 'ai-ack-msg-1']
        );

        $job->handle($mockGateway);

        $freshMsg = $ackMessage->fresh();
        $this->assertEquals('sent', $freshMsg->status);
        $this->assertEquals('wa-ack-sent-456', $freshMsg->whatsapp_message_id);
    }

    /**
     * Scenario 5: Blocked suppression records the correct message status and reason.
     */
    public function test_blocked_suppression_records_correct_status_and_reason(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'op-suppress-check-1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Testing suppression fields',
            'status' => 'queued',
            'metadata' => ['existing_key' => 'existing_val'],
        ]);

        $this->conversation->update(['blocked_at' => now()]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'op-suppress-check-1']
        );

        $job->handle($mockGateway);

        $freshMsg = $message->fresh();
        $this->assertEquals('failed', $freshMsg->status);
        $this->assertEquals('conversation_blocked', $freshMsg->metadata['failure_reason']);
        $this->assertNotEmpty($freshMsg->metadata['suppressed_at']);
        $this->assertEquals('existing_val', $freshMsg->metadata['existing_key']);
    }

    /**
     * Scenario 6: Worker retried while blocked: no WhatsApp delivery.
     */
    public function test_worker_retried_while_blocked_no_whatsapp_delivery(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'op-retry-test-1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Retry message test',
            'status' => 'queued',
        ]);

        $this->conversation->update(['blocked_at' => now()]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'op-retry-test-1']
        );

        // First execution suppresses the message
        $job->handle($mockGateway);

        $this->assertEquals('failed', $message->fresh()->status);
        $this->assertEquals('conversation_blocked', $message->fresh()->metadata['failure_reason']);

        // Second execution (worker retry while still blocked): Gateway must still never receive sendMessage
        $retryJob = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'op-retry-test-1']
        );
        $retryJob->handle($mockGateway);

        // Third execution: Even if conversation is unblocked later, already suppressed message must never deliver
        $this->conversation->update(['blocked_at' => null]);
        $unblockedRetryJob = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'op-retry-test-1']
        );
        $unblockedRetryJob->handle($mockGateway);

        $this->assertEquals('failed', $message->fresh()->status);
        $this->assertEquals('conversation_blocked', $message->fresh()->metadata['failure_reason']);
    }

    /**
     * Scenario 7: Another business's conversation cannot affect this message.
     */
    public function test_another_business_blocked_conversation_cannot_affect_this_message(): void
    {
        // Business B with a blocked conversation
        $businessB = Business::create([
            'name' => 'Pizza Palace',
            'slug' => 'pizza-palace',
            'type' => 'restaurant',
            'settings' => ['features' => ['baileys_gateway' => true]],
        ]);

        $customerB = Customer::create([
            'business_id' => $businessB->id,
            'name' => 'Tariq Aziz',
            'phone' => '+923009999999',
            'whatsapp_jid' => '923009999999@s.whatsapp.net',
        ]);

        $blockedConvB = Conversation::create([
            'business_id' => $businessB->id,
            'customer_id' => $customerB->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923009999999@s.whatsapp.net',
            'blocked_at' => now(),
        ]);

        // Message belonging to Business A
        $messageA = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id, // Conversation A is NOT blocked
            'client_message_id' => 'biz-a-msg-1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Business A message',
            'status' => 'queued',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'message_id' => 'wa-biz-a-123']);

        // Even if options maliciously or erroneously passed Business B's blocked conversation_id,
        // tenant isolation ensures Business B's conversation is not loaded for Business A.
        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $messageA->content,
            [
                'client_message_id' => 'biz-a-msg-1',
                'conversation_id' => $blockedConvB->id,
            ]
        );

        $job->handle($mockGateway);

        $freshMsg = $messageA->fresh();
        $this->assertEquals('sent', $freshMsg->status);
        $this->assertEquals('wa-biz-a-123', $freshMsg->whatsapp_message_id);
    }

    /**
     * Scenario 8: Already delivered/read status is not overwritten.
     */
    public function test_already_delivered_or_read_status_is_not_overwritten(): void
    {
        $deliveredMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'delivered-msg-1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Already delivered message',
            'status' => 'delivered',
            'metadata' => ['delivered_at' => now()->toIso8601String()],
        ]);

        $readMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'read-msg-1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Already read message',
            'status' => 'read',
            'metadata' => ['read_at' => now()->toIso8601String()],
        ]);

        // Conversation is blocked
        $this->conversation->update(['blocked_at' => now()]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        // Execute job for delivered message
        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $deliveredMessage->content,
            ['client_message_id' => 'delivered-msg-1']
        );
        $job1->handle($mockGateway);

        $freshDelivered = $deliveredMessage->fresh();
        $this->assertEquals('delivered', $freshDelivered->status);
        $this->assertArrayNotHasKey('failure_reason', $freshDelivered->metadata ?? []);

        // Execute job for read message
        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $readMessage->content,
            ['client_message_id' => 'read-msg-1']
        );
        $job2->handle($mockGateway);

        $freshRead = $readMessage->fresh();
        $this->assertEquals('read', $freshRead->status);
        $this->assertArrayNotHasKey('failure_reason', $freshRead->metadata ?? []);
    }

    /**
     * Scenario 9: Transactional notification without identifiable conversation proceeds safely.
     */
    public function test_transactional_notification_without_conversation_proceeds_safely(): void
    {
        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'message_id' => 'wa-transactional-1']);

        // Direct dispatch without client_message_id and without conversation_id
        $job = new SendWhatsAppMessage(
            $this->business->id,
            '+923005556677',
            'Your order #1001 status is Confirmed.',
            ['to_jid' => '923005556677@s.whatsapp.net']
        );

        $job->handle($mockGateway);
    }
}
