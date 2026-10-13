<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DuplicateMessageSendProtectionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    private Customer $customer;

    private Conversation $conversation;

    private string $token;

    private WhatsAppConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();

        $this->business = Business::create([
            'name' => 'Pizza Station',
            'slug' => 'pizza-station',
            'type' => 'restaurant',
            'settings' => [
                'features' => [
                    'baileys_gateway' => true,
                ],
            ],
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);

        $this->token = $this->user->createToken('test')->plainTextToken;

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Kamran Akmal',
            'phone' => '+923004455667',
            'whatsapp_jid' => '923004455667@s.whatsapp.net',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923004455667@s.whatsapp.net',
            'canonical_reply_jid' => '923004455667@s.whatsapp.net',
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
     * Scenario 1: Same ID + same message submitted twice creates one database message.
     */
    public function test_same_client_message_id_submitted_twice_returns_existing_without_duplicate(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $clientMsgId = 'client_op_idempotent_1';
        $payload = [
            'content' => 'Your pizza is in the oven',
            'sender' => 'operator',
            'client_message_id' => $clientMsgId,
        ];

        // First submission
        $res1 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", $payload);

        $res1->assertStatus(201);
        $messageId1 = $res1->json('data.id');

        // Second submission (rapid retry or network replay)
        $res2 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", $payload);

        $res2->assertStatus(200);
        $messageId2 = $res2->json('data.id');

        $this->assertEquals($messageId1, $messageId2);

        // Exactly one database record exists
        $this->assertEquals(
            1,
            Message::where('business_id', $this->business->id)
                ->where('client_message_id', $clientMsgId)
                ->count()
        );

        // Exactly one outbound job was pushed
        Queue::assertPushed(SendWhatsAppMessage::class, 1);
    }

    /**
     * Scenario 2: Concurrent requests with same ID create one message and one dispatch.
     */
    public function test_concurrent_service_invocations_with_same_id_safely_handle_duplicate_key(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $service = app(ConversationService::class);
        $clientMsgId = 'client_concurrent_race_1';
        $content = 'Table is reserved';

        // First call creates the message and dispatches the queue job
        $msg1 = $service->sendMessage($this->conversation, $content, 'operator', $clientMsgId);

        // Second call (simulating race or retry after insert) returns existing message
        $msg2 = $service->sendMessage($this->conversation, $content, 'operator', $clientMsgId);

        $this->assertEquals($msg1->id, $msg2->id);

        $this->assertEquals(
            1,
            Message::where('business_id', $this->business->id)
                ->where('client_message_id', $clientMsgId)
                ->count()
        );

        Queue::assertPushed(SendWhatsAppMessage::class, 1);
    }

    /**
     * Scenario 3: Same ID + different payload is rejected with 409 Conflict.
     */
    public function test_same_id_with_different_payload_is_rejected_with_conflict(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $clientMsgId = 'client_conflict_key_1';

        // First submission
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => 'Original content',
                'sender' => 'operator',
                'client_message_id' => $clientMsgId,
            ])
            ->assertStatus(201);

        // Reusing same client_message_id with conflicting content
        $resConflict = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => 'Tampered / different content',
                'sender' => 'operator',
                'client_message_id' => $clientMsgId,
            ]);

        $resConflict->assertStatus(409);
        $this->assertEquals('IDEMPOTENCY_CONFLICT', $resConflict->json('error.code'));

        // Another conversation conflict
        $conv2 = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'human',
        ]);

        $resConvConflict = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv2->id}/messages", [
                'content' => 'Original content',
                'sender' => 'operator',
                'client_message_id' => $clientMsgId,
            ]);

        $resConvConflict->assertStatus(409);
        $this->assertEquals('IDEMPOTENCY_CONFLICT', $resConvConflict->json('error.code'));
    }

    /**
     * Scenario 4: Same ID from another business cannot retrieve or manipulate the original message.
     */
    public function test_same_id_from_another_business_strictly_isolated(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $userB = User::factory()->create();
        $businessB = Business::create([
            'name' => 'Burger Bar',
            'slug' => 'burger-bar',
            'type' => 'restaurant',
            'settings' => ['features' => ['baileys_gateway' => true]],
        ]);
        BusinessMember::create([
            'business_id' => $businessB->id,
            'user_id' => $userB->id,
            'role' => 'owner',
        ]);
        $tokenB = $userB->createToken('testB')->plainTextToken;

        $customerB = Customer::create([
            'business_id' => $businessB->id,
            'name' => 'Customer B',
            'phone' => '+923008889900',
            'whatsapp_jid' => '923008889900@s.whatsapp.net',
        ]);
        $convB = Conversation::create([
            'business_id' => $businessB->id,
            'customer_id' => $customerB->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'human',
        ]);

        $sharedClientMsgId = 'shared_client_msg_id_1';

        // Business A creates message
        $resA = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => 'Message for Business A',
                'sender' => 'operator',
                'client_message_id' => $sharedClientMsgId,
            ]);
        $resA->assertStatus(201);
        $msgIdA = $resA->json('data.id');

        WhatsAppConnection::create([
            'business_id' => $businessB->id,
            'session_id' => (string) $businessB->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        // Business B creates message with the same client_message_id
        $resB = $this->withHeader('Authorization', "Bearer {$tokenB}")
            ->withHeader('X-Business-Id', $businessB->id)
            ->postJson("/api/v1/conversations/{$convB->id}/messages", [
                'content' => 'Message for Business B',
                'sender' => 'operator',
                'client_message_id' => $sharedClientMsgId,
            ]);
        $resB->assertStatus(201);
        $msgIdB = $resB->json('data.id');

        // Both messages exist independently, scoped to their respective business_id
        $this->assertNotEquals($msgIdA, $msgIdB);
        $this->assertEquals(1, Message::where('business_id', $this->business->id)->where('client_message_id', $sharedClientMsgId)->count());
        $this->assertEquals(1, Message::where('business_id', $businessB->id)->where('client_message_id', $sharedClientMsgId)->count());
    }

    /**
     * Scenario 5: New IDs permit intentional identical content.
     */
    public function test_new_client_message_ids_permit_intentional_identical_content(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $content = 'Yes, we are open today!';

        $res1 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => $content,
                'sender' => 'operator',
                'client_message_id' => 'msg_distinct_id_1',
            ]);
        $res1->assertStatus(201);

        $res2 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => $content,
                'sender' => 'operator',
                'client_message_id' => 'msg_distinct_id_2',
            ]);
        $res2->assertStatus(201);

        $this->assertNotEquals($res1->json('data.id'), $res2->json('data.id'));
        $this->assertEquals(2, Message::where('conversation_id', $this->conversation->id)->count());
        Queue::assertPushed(SendWhatsAppMessage::class, 2);
    }

    /**
     * Scenario 6: Duplicate queue execution after successful send does not call gateway twice.
     */
    public function test_duplicate_queue_execution_after_successful_send_suppressed(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'worker_dedup_msg_1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'First delivery attempt',
            'status' => 'queued',
        ]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        // Gateway must only receive sendMessage EXACTLY ONCE across multiple executions
        $mockGateway->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'message_id' => 'wa_live_msg_101']);

        $job1 = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'worker_dedup_msg_1']
        );

        // Run 1: Sends message successfully
        $job1->handle($mockGateway);

        $freshMsg = $message->fresh();
        $this->assertEquals('sent', $freshMsg->status);
        $this->assertEquals('wa_live_msg_101', $freshMsg->whatsapp_message_id);

        // Run 2: Re-executing the job (e.g. queue replay, duplicated message on queue)
        $job2 = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'worker_dedup_msg_1']
        );
        $job2->handle($mockGateway);

        // Message remains 'sent'
        $this->assertEquals('sent', $message->fresh()->status);

        // Run 3: Delivered message re-execution
        $message->update(['status' => 'delivered']);
        $job3 = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'worker_dedup_msg_1']
        );
        $job3->handle($mockGateway);
        $this->assertEquals('delivered', $message->fresh()->status);
    }

    /**
     * Scenario 7: Blocked message suppression still works.
     */
    public function test_blocked_message_suppression_still_functions(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'blocked_check_msg_1',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Blocked customer check',
            'status' => 'queued',
        ]);

        $this->conversation->update(['blocked_at' => now()]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'blocked_check_msg_1']
        );
        $job->handle($mockGateway);

        $this->assertEquals('failed', $message->fresh()->status);
        $this->assertEquals('conversation_blocked', $message->fresh()->metadata['failure_reason']);
    }

    /**
     * Scenario 8: Existing test/sandbox sending behavior remains intact.
     */
    public function test_test_sandbox_sending_behavior_remains_intact(): void
    {
        $testConv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'test',
            'handling_mode' => 'human',
        ]);

        // Operator send in test mode
        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$testConv->id}/messages", [
                'content' => 'Test operator message',
                'sender' => 'operator',
                'client_message_id' => 'test_op_msg_1',
            ]);

        $res->assertStatus(201);
        $this->assertEquals('sent', $res->json('data.status'));
        $this->assertEquals('operator', $res->json('data.sender'));

        // Replay of same message in test mode
        $resReplay = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$testConv->id}/messages", [
                'content' => 'Test operator message',
                'sender' => 'operator',
                'client_message_id' => 'test_op_msg_1',
            ]);
        $resReplay->assertStatus(200);
        $this->assertEquals($res->json('data.id'), $resReplay->json('data.id'));
    }

    /**
     * Blocker 1 Regression: Send succeeds -> conversation becomes blocked -> queue job replayed -> gateway not called again and status remains sent.
     */
    public function test_sent_message_not_downgraded_to_failed_when_conversation_blocked_and_job_replayed(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'blocker1_regression_key',
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Already sent message before block',
            'status' => 'sent',
            'whatsapp_message_id' => 'wa_sent_12345',
        ]);

        // Conversation becomes blocked after message was already sent
        $this->conversation->update(['blocked_at' => now()]);

        $mockGateway = $this->createMock(WhatsAppGateway::class);
        $mockGateway->expects($this->never())->method('sendMessage');

        $job = new SendWhatsAppMessage(
            $this->business->id,
            (string) $this->customer->whatsapp_jid,
            $message->content,
            ['client_message_id' => 'blocker1_regression_key']
        );
        $job->handle($mockGateway);

        // Status must remain 'sent' (NEVER downgraded to 'failed')
        $fresh = $message->fresh();
        $this->assertEquals('sent', $fresh->status);
        $this->assertEquals('wa_sent_12345', $fresh->whatsapp_message_id);
    }

    /**
     * Blocker 2 Regression 1: Same key replay after soft delete returns existing message without another dispatch and message remains soft-deleted.
     */
    public function test_soft_deleted_message_idempotency_replay_without_dispatch(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $clientMsgId = 'soft_deleted_replay_key_1';
        $content = 'Important order confirmation';

        // 1. Initial creation
        $res1 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => $content,
                'sender' => 'operator',
                'client_message_id' => $clientMsgId,
            ]);
        $res1->assertStatus(201);
        $msgId = $res1->json('data.id');

        // Message is soft deleted
        $message = Message::findOrFail($msgId);
        $message->delete();
        $this->assertTrue($message->fresh()->trashed());

        // Clear queue fake assertions
        Queue::fake([SendWhatsAppMessage::class]);

        // 2. Replay with same key and same payload
        $resReplay = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => $content,
                'sender' => 'operator',
                'client_message_id' => $clientMsgId,
            ]);

        $resReplay->assertStatus(200);
        $this->assertEquals($msgId, $resReplay->json('data.id'));

        // No new message created in DB (only 1 row exists, soft-deleted)
        $this->assertEquals(1, Message::withTrashed()->where('client_message_id', $clientMsgId)->count());
        $this->assertEquals(0, Message::where('client_message_id', $clientMsgId)->count());

        // No new job dispatched
        Queue::assertNothingPushed();

        // Message remains soft-deleted (not restored to inbox)
        $this->assertTrue($message->fresh()->trashed());
        $this->assertNotNull($message->fresh()->deleted_at);
    }

    /**
     * Blocker 2 Regression 2: Conflicting payload after soft delete returns 409 and message remains soft-deleted.
     */
    public function test_soft_deleted_message_conflicting_payload_returns_409(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $clientMsgId = 'soft_deleted_conflict_key_1';

        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => $clientMsgId,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Original soft-deleted content',
            'status' => 'sent',
        ]);
        $message->delete();
        $this->assertTrue($message->fresh()->trashed());

        // Submit conflicting content with same key
        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$this->conversation->id}/messages", [
                'content' => 'Completely different content',
                'sender' => 'operator',
                'client_message_id' => $clientMsgId,
            ]);

        $res->assertStatus(409);
        $res->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        // Original message remains untouched and soft-deleted
        $this->assertTrue($message->fresh()->trashed());
        $this->assertEquals('Original soft-deleted content', $message->fresh()->content);
    }

    /**
     * Blocker 2 Regression 3: Cross-tenant isolation remains enforced when a message is soft-deleted.
     */
    public function test_soft_deleted_message_cross_tenant_isolation_enforced(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $sharedKey = 'tenant_soft_del_key_1';

        // Business A has a soft-deleted message
        $msgA = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => $sharedKey,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Business A confidential note',
            'status' => 'sent',
        ]);
        $msgA->delete();
        $this->assertTrue($msgA->fresh()->trashed());

        // Setup Business B
        $userB = User::factory()->create();
        $businessB = Business::create([
            'name' => 'Burger Lab',
            'slug' => 'burger-lab',
            'type' => 'restaurant',
            'settings' => ['features' => ['baileys_gateway' => true]],
        ]);
        BusinessMember::create([
            'business_id' => $businessB->id,
            'user_id' => $userB->id,
            'role' => 'owner',
        ]);
        $tokenB = $userB->createToken('test_b')->plainTextToken;
        $custB = Customer::create([
            'business_id' => $businessB->id,
            'name' => 'Customer B',
            'phone' => '+923009998877',
            'whatsapp_jid' => '923009998877@s.whatsapp.net',
        ]);
        $convB = Conversation::create([
            'business_id' => $businessB->id,
            'customer_id' => $custB->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923009998877@s.whatsapp.net',
            'canonical_reply_jid' => '923009998877@s.whatsapp.net',
            'handling_mode' => 'human',
        ]);
        WhatsAppConnection::create([
            'business_id' => $businessB->id,
            'session_id' => (string) $businessB->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        // Business B submits same key
        $resB = $this->withHeader('Authorization', "Bearer {$tokenB}")
            ->withHeader('X-Business-Id', $businessB->id)
            ->postJson("/api/v1/conversations/{$convB->id}/messages", [
                'content' => 'Business B message',
                'sender' => 'operator',
                'client_message_id' => $sharedKey,
            ]);

        $resB->assertStatus(201);
        $msgIdB = $resB->json('data.id');

        $this->assertNotEquals($msgA->id, $msgIdB);
        $this->assertEquals(1, Message::withTrashed()->where('business_id', $this->business->id)->where('client_message_id', $sharedKey)->count());
        $this->assertEquals(1, Message::where('business_id', $businessB->id)->where('client_message_id', $sharedKey)->count());
    }
}

