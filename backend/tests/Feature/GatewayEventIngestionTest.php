<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Jobs\ProcessConversationMessage;
use App\Models\WhatsAppGatewayEvent;
use App\Services\GatewayEventProcessor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
            'turn_sequence' => 1,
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
        $this->assertSame(2, (int) Conversation::firstOrFail()->next_inbound_sequence);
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

    public function test_failed_gateway_event_is_reclaimed_without_duplicate_message(): void
    {
        WhatsAppGatewayEvent::create([
            'business_id' => $this->business->id,
            'event_id' => 'evt_failed_replay_1',
            'gateway_message_id' => 'evt_failed_replay_1',
            'event_type' => 'message.received',
            'payload' => [],
            'status' => 'failed',
            'attempts' => 1,
            'last_error' => 'temporary database failure',
        ]);

        $result = app(GatewayEventProcessor::class)->process([
            'event_id' => 'evt_failed_replay_1',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_failed_replay_1',
                'from_phone' => '+923001234567',
                'content' => 'retry this inbound message',
            ],
        ]);

        $this->assertSame('processed', $result['status']);
        $this->assertSame(1, Message::where('whatsapp_message_id', 'wamid_failed_replay_1')->count());
        $this->assertDatabaseHas('whatsapp_gateway_events', [
            'event_id' => 'evt_failed_replay_1',
            'status' => 'processed',
            'attempts' => 2,
        ]);
    }

    public function test_processed_or_exhausted_gateway_event_remains_deduplicated(): void
    {
        foreach ([['evt_processed_1', 'processed', 1], ['evt_exhausted_1', 'failed', 3]] as [$eventId, $status, $attempts]) {
            WhatsAppGatewayEvent::create([
                'business_id' => $this->business->id,
                'event_id' => $eventId,
                'gateway_message_id' => $eventId,
                'event_type' => 'message.received',
                'payload' => [],
                'status' => $status,
                'attempts' => $attempts,
            ]);

            $result = app(GatewayEventProcessor::class)->process([
                'event_id' => $eventId,
                'event_type' => 'message.received',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => "wamid_{$eventId}",
                    'from_phone' => '+923001234567',
                    'content' => 'must not be inserted',
                ],
            ]);

            $this->assertSame('duplicate_ignored', $result['status']);
            $this->assertSame(0, Message::where('whatsapp_message_id', "wamid_{$eventId}")->count());
        }
    }

    public function test_expired_processing_lease_is_reclaimed_once_with_a_new_claim_token(): void
    {
        $event = WhatsAppGatewayEvent::create([
            'business_id' => $this->business->id,
            'event_id' => 'evt_expired_lease_1',
            'gateway_message_id' => 'evt_expired_lease_1',
            'event_type' => 'message.received',
            'payload' => [],
            'status' => 'processing',
            'attempts' => 1,
            'claim_token' => (string) \Illuminate\Support\Str::uuid(),
            'lease_until' => now()->subSecond(),
        ]);

        $result = app(GatewayEventProcessor::class)->process([
            'event_id' => $event->event_id,
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_expired_lease_1',
                'from_phone' => '+923001234567',
                'content' => 'lease recovery',
            ],
        ]);

        $this->assertSame('processed', $result['status']);
        $this->assertSame(1, Message::where('whatsapp_message_id', 'wamid_expired_lease_1')->count());
        $this->assertSame(2, $event->fresh()->attempts);
        $this->assertSame('processed', $event->fresh()->status);
    }

    public function test_inbound_job_is_not_dispatched_when_outer_transaction_rolls_back(): void
    {
        Queue::fake([ProcessConversationMessage::class]);
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Rollback Customer',
            'phone' => '+923001234567',
        ]);
        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);
        DB::beginTransaction();

        try {
            $result = app(GatewayEventProcessor::class)->process([
                'event_id' => 'evt_rollback_after_commit_1',
                'event_type' => 'message.received',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => 'wamid_rollback_after_commit_1',
                    'from_phone' => '+923001234567',
                    'content' => 'do not dispatch before commit',
                ],
            ]);

            $this->assertSame('processed', $result['status']);
            Queue::assertNothingPushed();
        } finally {
            DB::rollBack();
        }

        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('messages', ['whatsapp_message_id' => 'wamid_rollback_after_commit_1']);
        $this->assertSame(1, (int) $conversation->fresh()->next_inbound_sequence);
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

    public function test_sequential_duplicate_inbound_message_is_cleanly_suppressed(): void
    {
        Queue::fake([ProcessConversationMessage::class]);
        $this->business->update(['is_active' => true]);
        $this->business->setFeatureOverride('ai_bot', true);

        $payload1 = [
            'event_id' => 'evt_seq_dup_1',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_seq_dup_123',
                'from_phone' => '+923001112233',
                'push_name' => 'Seq Tester',
                'message_type' => 'text',
                'content' => 'First delivery',
            ],
        ];

        $res1 = $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload1);
        $res1->assertStatus(200);

        $conversation = Conversation::where('business_id', $this->business->id)->firstOrFail();
        $this->assertSame(2, (int) $conversation->next_inbound_sequence);
        $this->assertSame(1, Message::where('business_id', $this->business->id)->where('whatsapp_message_id', 'wamid_seq_dup_123')->count());
        Queue::assertPushed(ProcessConversationMessage::class, 1);

        // Second delivery with distinct event_id but identical whatsapp_message_id
        $payload2 = [
            'event_id' => 'evt_seq_dup_2',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_seq_dup_123',
                'from_phone' => '+923001112233',
                'push_name' => 'Seq Tester',
                'message_type' => 'text',
                'content' => 'First delivery replay',
            ],
        ];

        $res2 = $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload2);
        $res2->assertStatus(200);

        // Sequence must NOT have incremented, message count must still be 1, no second queue dispatch
        $conversation->refresh();
        $this->assertSame(2, (int) $conversation->next_inbound_sequence);
        $this->assertSame(1, Message::where('business_id', $this->business->id)->where('whatsapp_message_id', 'wamid_seq_dup_123')->count());
        Queue::assertPushed(ProcessConversationMessage::class, 1);
    }

    public function test_soft_deleted_message_replay_is_cleanly_suppressed(): void
    {
        Queue::fake([ProcessConversationMessage::class]);

        // First delivery
        $payload1 = [
            'event_id' => 'evt_soft_del_1',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_soft_del_456',
                'from_phone' => '+923002223344',
                'message_type' => 'text',
                'content' => 'Will be cleared by staff',
            ],
        ];

        $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload1)
            ->assertStatus(200);

        $message = Message::where('business_id', $this->business->id)
            ->where('whatsapp_message_id', 'wamid_soft_del_456')
            ->firstOrFail();

        // Simulate operator clearing conversation (soft deletes messages)
        $message->delete();
        $this->assertTrue($message->trashed());

        $conversation = Conversation::where('business_id', $this->business->id)->firstOrFail();
        $seqBefore = (int) $conversation->next_inbound_sequence;

        // Replay delivery with new event_id but same whatsapp_message_id
        $payload2 = [
            'event_id' => 'evt_soft_del_2',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => 'wamid_soft_del_456',
                'from_phone' => '+923002223344',
                'message_type' => 'text',
                'content' => 'Will be cleared by staff replay',
            ],
        ];

        $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload2)
            ->assertStatus(200);

        // Sequence must NOT be burned, no new active message row
        $conversation->refresh();
        $this->assertSame($seqBefore, (int) $conversation->next_inbound_sequence);
        $this->assertSame(0, Message::where('business_id', $this->business->id)->where('whatsapp_message_id', 'wamid_soft_del_456')->count());
        $this->assertSame(1, Message::withTrashed()->where('business_id', $this->business->id)->where('whatsapp_message_id', 'wamid_soft_del_456')->count());
    }

    public function test_cross_tenant_identical_wamid_is_isolated_and_permitted(): void
    {
        $businessB = Business::create([
            'name' => 'Second Restaurant',
            'slug' => 'second-restaurant',
            'type' => 'restaurant',
        ]);

        WhatsAppConnection::create([
            'business_id' => $businessB->id,
            'session_id' => $businessB->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $sharedWamid = 'wamid_shared_cross_tenant_789';

        // Delivery to Business A
        $payloadA = [
            'event_id' => 'evt_cross_tenant_A',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => $sharedWamid,
                'from_phone' => '+923003334455',
                'message_type' => 'text',
                'content' => 'Message to Business A',
            ],
        ];

        $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payloadA)
            ->assertStatus(200);

        // Delivery to Business B with same WAMID
        $payloadB = [
            'event_id' => 'evt_cross_tenant_B',
            'event_type' => 'message.received',
            'session_id' => $businessB->id,
            'payload' => [
                'whatsapp_message_id' => $sharedWamid,
                'from_phone' => '+923003334455',
                'message_type' => 'text',
                'content' => 'Message to Business B',
            ],
        ];

        $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payloadB)
            ->assertStatus(200);

        // Verify both businesses have exactly one message with this WAMID
        $this->assertSame(1, Message::where('business_id', $this->business->id)->where('whatsapp_message_id', $sharedWamid)->count());
        $this->assertSame(1, Message::where('business_id', $businessB->id)->where('whatsapp_message_id', $sharedWamid)->count());
    }

    public function test_smb_coexistence_echo_deduplication(): void
    {
        $echoWamid = 'wamid_echo_smb_101';

        $payloadEcho1 = [
            'event_id' => 'evt_echo_1',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => $echoWamid,
                'from_phone' => '+923004445566',
                'direction' => 'outbound',
                'from_me' => true,
                'is_echo' => true,
                'message_type' => 'text',
                'content' => 'Echo from mobile app',
            ],
        ];

        $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payloadEcho1)
            ->assertStatus(200);

        $this->assertSame(1, Message::where('business_id', $this->business->id)->where('whatsapp_message_id', $echoWamid)->count());
        $echoMsg = Message::where('business_id', $this->business->id)->where('whatsapp_message_id', $echoWamid)->first();
        $this->assertSame('outbound', $echoMsg->direction);
        $this->assertNull($echoMsg->turn_sequence);

        // Redelivery of echo
        $payloadEcho2 = [
            'event_id' => 'evt_echo_2',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => $echoWamid,
                'from_phone' => '+923004445566',
                'direction' => 'outbound',
                'from_me' => true,
                'is_echo' => true,
                'message_type' => 'text',
                'content' => 'Echo from mobile app replay',
            ],
        ];

        $this->withHeader('X-Gateway-Secret', $this->secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payloadEcho2)
            ->assertStatus(200);

        $this->assertSame(1, Message::where('business_id', $this->business->id)->where('whatsapp_message_id', $echoWamid)->count());
    }

    public function test_multiple_outbound_messages_with_null_wamid_do_not_collide(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Outbound Null Test Customer',
            'phone' => '+923005556677',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        // Create multiple pending outbound messages with null whatsapp_message_id
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => null,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Pending send 1',
            'status' => 'queued',
        ]);

        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => null,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Pending send 2',
            'status' => 'queued',
        ]);

        $this->assertNotNull($msg1->id);
        $this->assertNotNull($msg2->id);
        $this->assertSame(2, Message::where('business_id', $this->business->id)->whereNull('whatsapp_message_id')->count());
    }

    public function test_unrelated_unique_constraint_violation_is_not_suppressed_as_duplicate_message(): void
    {
        $dispatcher = Message::getEventDispatcher();
        Message::saving(function ($message) {
            if ($message->whatsapp_message_id === 'wamid_unrelated_fail_999') {
                throw new \Illuminate\Database\UniqueConstraintViolationException(
                    'sqlite',
                    'INSERT INTO messages ...',
                    [],
                    new \Exception('UNIQUE constraint failed: unrelated_table.unrelated_column')
                );
            }
        });

        try {
            $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

            app(GatewayEventProcessor::class)->process([
                'event_id' => 'evt_unrelated_violation_1',
                'event_type' => 'message.received',
                'session_id' => $this->business->id,
                'payload' => [
                    'whatsapp_message_id' => 'wamid_unrelated_fail_999',
                    'from_phone' => '+923007778899',
                    'message_type' => 'text',
                    'content' => 'Simulate unexpected unique violation',
                ],
            ]);
        } finally {
            Message::flushEventListeners();
            if ($dispatcher) {
                Message::setEventDispatcher($dispatcher);
            }
        }

        $this->assertDatabaseMissing('messages', [
            'whatsapp_message_id' => 'wamid_unrelated_fail_999',
        ]);
    }
}
