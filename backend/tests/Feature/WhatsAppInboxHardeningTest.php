<?php

namespace Tests\Feature;

use App\Events\WhatsAppConnectionUpdated;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppGatewayEvent;
use App\Services\GatewayEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WhatsAppInboxHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $operator;

    private User $manager;

    private Business $business;

    private string $ownerToken;

    private string $operatorToken;

    private string $managerToken;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([
            WhatsAppConnectionUpdated::class,
        ]);

        $this->owner = User::factory()->create(['name' => 'Owner User']);
        $this->manager = User::factory()->create(['name' => 'Manager User']);
        $this->operator = User::factory()->create(['name' => 'Operator User']);

        $this->business = Business::create([
            'name' => 'Burger Queen',
            'slug' => 'burger-queen',
            'type' => 'restaurant',
            'features' => [
                'baileys_gateway' => true,
                'meta_cloud_api' => true,
            ],
        ]);
        $this->business->setFeatureOverride('baileys_gateway', true, 'test: WhatsApp Web is opt-in');

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->manager->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->operator->id,
            'role' => 'operator',
            'is_active' => true,
        ]);

        $this->ownerToken = $this->owner->createToken('owner')->plainTextToken;
        $this->managerToken = $this->manager->createToken('manager')->plainTextToken;
        $this->operatorToken = $this->operator->createToken('operator')->plainTextToken;

        // Default active session for business
        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => "business_{$this->business->id}",
            'status' => 'connected',
            'transport' => 'baileys',
        ]);
    }

    /** 1. Non-owner cannot obtain QR */
    public function test_non_owner_cannot_obtain_qr(): void
    {
        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/whatsapp/connection/qr');

        $res->assertStatus(403);
    }

    /** 2. Generic connection response contains no QR */
    public function test_generic_connection_response_contains_no_qr(): void
    {
        $conn = WhatsAppConnection::where('business_id', $this->business->id)->first();
        $conn->update([
            'status' => 'qr_ready',
            'qr_code' => 'data:image/png;base64,mock_qr_secret',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/whatsapp/connection');

        $res->assertStatus(200);
        $res->assertJsonPath('data.status', 'qr_ready');
        $this->assertArrayNotHasKey('qr_code', $res->json('data'));
        $this->assertArrayNotHasKey('session_id', $res->json('data'));
    }

    /** 3. Owner can obtain QR from dedicated endpoint */
    public function test_owner_can_obtain_qr(): void
    {
        $conn = WhatsAppConnection::where('business_id', $this->business->id)->first();
        $conn->update([
            'status' => 'qr_ready',
            'qr_code' => 'data:image/png;base64,mock_qr_secret',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->ownerToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/whatsapp/connection/qr');

        $res->assertStatus(200);
        $res->assertJsonPath('data.qr_code', 'data:image/png;base64,mock_qr_secret');
        $res->assertJsonPath('data.status', 'qr_ready');
    }

    /** 4. message.sent reconciles provisional -> real ID */
    public function test_message_sent_reconciliation_replaces_provisional_id(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Alice Customer',
            'phone' => '+923001234567',
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'human',
            'channel' => 'whatsapp',
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Hello Alice!',
            'status' => 'queued',
            'client_message_id' => 'client_uuid_123',
            'whatsapp_message_id' => 'out_temp_999',
        ]);

        $processor = app(GatewayEventProcessor::class);
        $processor->process([
            'event_id' => 'evt_sent_001',
            'event_type' => 'message.sent',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'client_message_id' => 'client_uuid_123',
                'whatsapp_message_id' => 'BAE5_REAL_WA_ID_777',
            ],
        ]);

        $msg->refresh();
        $this->assertEquals('BAE5_REAL_WA_ID_777', $msg->whatsapp_message_id);
        $this->assertEquals('sent', $msg->status);
    }

    /** 5. Monotonic state transition: sent -> delivered -> read */
    public function test_monotonic_state_progression_sent_delivered_read(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Bob Customer',
            'phone' => '+923007654321',
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'human',
            'channel' => 'whatsapp',
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Your order is ready',
            'status' => 'sent',
            'whatsapp_message_id' => 'WA_MSG_BOB_101',
        ]);

        $processor = app(GatewayEventProcessor::class);

        // Transition to delivered
        $processor->process([
            'event_id' => 'evt_stat_001',
            'event_type' => 'message.status',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'whatsapp_message_id' => 'WA_MSG_BOB_101',
                'status' => 'delivered',
            ],
        ]);

        $msg->refresh();
        $this->assertEquals('delivered', $msg->status);

        // Transition to read
        $processor->process([
            'event_id' => 'evt_stat_002',
            'event_type' => 'message.status',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'whatsapp_message_id' => 'WA_MSG_BOB_101',
                'status' => 'read',
            ],
        ]);

        $msg->refresh();
        $this->assertEquals('read', $msg->status);
    }

    /** 6. Delayed sent event does not downgrade read status */
    public function test_delayed_sent_event_cannot_downgrade_read(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Charlie Customer',
            'phone' => '+923001112233',
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'human',
            'channel' => 'whatsapp',
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Welcome Charlie',
            'status' => 'read',
            'client_message_id' => 'client_charlie_1',
            'whatsapp_message_id' => 'WA_CHARLIE_1',
        ]);

        $processor = app(GatewayEventProcessor::class);
        $processor->process([
            'event_id' => 'evt_charlie_delayed',
            'event_type' => 'message.sent',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'client_message_id' => 'client_charlie_1',
                'whatsapp_message_id' => 'WA_CHARLIE_1',
            ],
        ]);

        $msg->refresh();
        $this->assertEquals('read', $msg->status);
    }

    /** 7. Failed send becomes failed */
    public function test_failed_send_status_update(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Dan Customer',
            'phone' => '+923009998877',
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'human',
            'channel' => 'whatsapp',
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'direction' => 'outbound',
            'sender_type' => 'operator',
            'content' => 'Test message',
            'status' => 'queued',
            'whatsapp_message_id' => 'WA_DAN_FAIL',
        ]);

        $processor = app(GatewayEventProcessor::class);
        $processor->process([
            'event_id' => 'evt_dan_failed',
            'event_type' => 'message.status',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'whatsapp_message_id' => 'WA_DAN_FAIL',
                'status' => 'failed',
            ],
        ]);

        $msg->refresh();
        $this->assertEquals('failed', $msg->status);
    }

    /** 8. Staff cannot send in AI mode */
    public function test_staff_cannot_send_when_handling_mode_is_ai(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Eve Customer',
            'phone' => '+923005554433',
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'ai',
            'channel' => 'whatsapp',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/messages", [
                'content' => 'Unauthorized manual send attempt',
            ]);

        $res->assertStatus(422);
        $res->assertJsonPath('error.code', 'HUMAN_TAKEOVER_REQUIRED');
    }

    /** 9. Staff cannot impersonate sender=ai */
    public function test_staff_cannot_impersonate_sender_ai(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Frank Customer',
            'phone' => '+923004443322',
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'human',
            'channel' => 'whatsapp',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/messages", [
                'content' => 'Staff pretending to be AI',
                'sender' => 'ai',
            ]);

        $res->assertStatus(201);
        $msg = Message::where('conversation_id', $conv->id)->first();
        $this->assertNotNull($msg);
        $this->assertEquals('operator', $msg->sender_type);
    }

    /** 10. Disabled WhatsApp feature blocks outbound messages */
    public function test_disabled_whatsapp_feature_blocks_outbound(): void
    {
        $disabledBusiness = Business::create([
            'name' => 'Disabled Restaurant',
            'slug' => 'disabled-rest',
            'type' => 'restaurant',
        ]);
        $disabledBusiness->setFeatureOverride('baileys_gateway', false);
        $disabledBusiness->setFeatureOverride('meta_cloud_api', false);

        BusinessMember::create([
            'business_id' => $disabledBusiness->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        WhatsAppConnection::create([
            'business_id' => $disabledBusiness->id,
            'session_id' => "business_{$disabledBusiness->id}",
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $customer = Customer::create([
            'business_id' => $disabledBusiness->id,
            'name' => 'Grace Customer',
            'phone' => '+923007778899',
        ]);

        $conv = Conversation::create([
            'business_id' => $disabledBusiness->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'human',
            'channel' => 'whatsapp',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->ownerToken}")
            ->withHeader('X-Business-Id', $disabledBusiness->id)
            ->postJson("/api/v1/conversations/{$conv->id}/messages", [
                'content' => 'Attempting send with revoked transport',
            ]);

        $res->assertStatus(403);
        $res->assertJsonPath('error.code', 'FEATURE_DISABLED');
    }

    /** 11. Disabled feature ignores inbound without AI/order processing */
    public function test_disabled_feature_ignores_inbound_safely(): void
    {
        $disabledBusiness = Business::create([
            'name' => 'Revoked Biz',
            'slug' => 'revoked-biz',
            'type' => 'restaurant',
        ]);
        $disabledBusiness->setFeatureOverride('baileys_gateway', false);
        $disabledBusiness->setFeatureOverride('meta_cloud_api', false);

        WhatsAppConnection::create([
            'business_id' => $disabledBusiness->id,
            'session_id' => "business_{$disabledBusiness->id}",
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        $processor = app(GatewayEventProcessor::class);
        $res = $processor->process([
            'event_id' => 'evt_inbound_revoked',
            'event_type' => 'message.received',
            'session_id' => "business_{$disabledBusiness->id}",
            'payload' => [
                'whatsapp_message_id' => 'WA_REVOKED_MSG',
                'from_jid' => '923009991122@s.whatsapp.net',
                'content' => 'I want to order 5 pizzas',
            ],
        ]);

        $this->assertEquals('ignored', $res['status']);
        $this->assertEquals('feature_disabled', $res['reason']);
        $this->assertDatabaseMissing('customers', [
            'business_id' => $disabledBusiness->id,
            'phone' => '+923009991122',
        ]);
    }

    /** 12. Nullable customerPhone / area contract */
    public function test_nullable_customer_phone_and_area_summary_contract(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'LID Only Customer',
            'phone' => null,
            'delivery_area' => null,
            'delivery_address' => null,
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'ai',
            'channel' => 'whatsapp',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations');

        $res->assertStatus(200);
        $data = $res->json('data');
        $found = collect($data)->firstWhere('id', $conv->id);
        $this->assertNotNull($found);
        $this->assertNull($found['customerPhone']);
        $this->assertNull($found['area']);
    }

    /** 13. Test conversation creation RBAC (owner/manager only) */
    public function test_test_conversation_creation_rbac(): void
    {
        // Operator should be forbidden (403)
        $opRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/conversations/test');
        $opRes->assertStatus(403);

        auth()->forgetGuards();

        // Manager should be allowed (201)
        $mgrRes = $this->withHeader('Authorization', "Bearer {$this->managerToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/conversations/test');
        $mgrRes->assertStatus(201);
        $this->assertTrue($mgrRes->json('data.isTest'));

        auth()->forgetGuards();

        // Owner should be allowed (201)
        $ownerRes = $this->withHeader('Authorization', "Bearer {$this->ownerToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/conversations/test');
        $ownerRes->assertStatus(201);
        $this->assertTrue($ownerRes->json('data.isTest'));
    }

    /** 14. Newsletter / non-person JID rejected at ingestion */
    public function test_non_person_jids_rejected_at_ingestion(): void
    {
        $processor = app(GatewayEventProcessor::class);

        $newsletterRes = $processor->process([
            'event_id' => 'evt_nl_001',
            'event_type' => 'message.received',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'whatsapp_message_id' => 'WA_NL_1',
                'from_jid' => '1203630248234@newsletter',
                'content' => 'Broadcast newsletter update',
            ],
        ]);

        $this->assertEquals('ignored', $newsletterRes['status']);
        $this->assertEquals('non_person_jid', $newsletterRes['reason']);

        $groupRes = $processor->process([
            'event_id' => 'evt_group_001',
            'event_type' => 'message.received',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'whatsapp_message_id' => 'WA_GRP_1',
                'from_jid' => '1203630248234-16234@g.us',
                'content' => 'Group message',
            ],
        ]);

        $this->assertEquals('ignored', $groupRes['status']);
        $this->assertEquals('non_person_jid', $groupRes['reason']);
    }

    /** 15. Private media storage and authenticated endpoint */
    public function test_private_media_storage_and_authorization(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Henry Customer',
            'phone' => '+923008889900',
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'handling_mode' => 'human',
            'channel' => 'whatsapp',
        ]);

        $processor = app(GatewayEventProcessor::class);
        $processor->process([
            'event_id' => 'evt_media_001',
            'event_type' => 'message.received',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'whatsapp_message_id' => 'WA_IMG_RECEIPT_01',
                'from_jid' => '923008889900@s.whatsapp.net',
                'from_phone' => '+923008889900',
                'content' => 'Here is my receipt',
                'message_type' => 'image',
                'image_base64' => base64_encode('fake_image_bytes'),
                'mime_type' => 'image/jpeg',
            ],
        ]);

        $msg = Message::where('whatsapp_message_id', 'WA_IMG_RECEIPT_01')->first();
        $this->assertNotNull($msg);

        // Verify Base64 is removed from metadata
        $this->assertArrayNotHasKey('image_base64', $msg->metadata ?? []);
        $this->assertArrayNotHasKey('raw_base64', $msg->metadata ?? []);

        // Verify media_path is present
        $this->assertNotNull($msg->media_path);
        $fullPath = storage_path("app/private/{$msg->media_path}");
        $this->assertFileExists($fullPath);

        // Authenticated user can stream media
        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->get("/api/v1/conversations/{$conv->id}/messages/{$msg->id}/media");

        $res->assertStatus(200);
        $res->assertHeader('X-Content-Type-Options', 'nosniff');

        auth()->forgetGuards();

        // Cross-tenant user cannot access media
        $otherUser = User::factory()->create();
        $otherToken = $otherUser->createToken('other')->plainTextToken;
        $unauthorizedRes = $this->withHeader('Authorization', "Bearer {$otherToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->get("/api/v1/conversations/{$conv->id}/messages/{$msg->id}/media");

        $unauthorizedRes->assertStatus(403);

        $this->flushHeaders();
        auth()->forgetGuards();

        // Missing authentication is rejected
        $missingAuthRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/{$msg->id}/media");
        $missingAuthRes->assertStatus(401);

        $this->flushHeaders();

        // Query-string login token alone cannot bypass authentication
        $queryTokenRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/{$msg->id}/media?token={$this->operatorToken}");
        $queryTokenRes->assertStatus(401);

        $this->flushHeaders();

        $queryApiTokenRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/{$msg->id}/media?api_token={$this->operatorToken}");
        $queryApiTokenRes->assertStatus(401);

        // Clean up test file
        if (file_exists($fullPath)) {
            @unlink($fullPath);
        }
    }

    /** 16. Event deduplication by event_id */
    public function test_event_id_deduplication_is_idempotent(): void
    {
        $processor = app(GatewayEventProcessor::class);

        $payload = [
            'event_id' => 'evt_duplicate_test_100',
            'event_type' => 'message.received',
            'session_id' => "business_{$this->business->id}",
            'payload' => [
                'whatsapp_message_id' => 'WA_DUP_001',
                'from_jid' => '923001234123@s.whatsapp.net',
                'from_phone' => '+923001234123',
                'content' => 'First transmission',
            ],
        ];

        $first = $processor->process($payload);
        $this->assertEquals('processed', $first['status']);

        // Duplicate event with same event_id
        $second = $processor->process($payload);
        $this->assertEquals('duplicate_ignored', $second['status']);

        $this->assertEquals(1, WhatsAppGatewayEvent::where('event_id', 'evt_duplicate_test_100')->count());
    }

    /** 17. Meta asset cross-business duplicate prevention */
    public function test_meta_asset_duplicate_prevention_across_businesses(): void
    {
        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'status' => 'connected',
            'transport' => 'meta_cloud',
            'meta_waba_id' => 'waba_unique_123',
            'meta_phone_number_id' => 'phone_id_unique_123',
        ]);

        $otherBiz = Business::create([
            'name' => 'Second Restaurant',
            'slug' => 'second-rest',
            'type' => 'restaurant',
        ]);

        BusinessMember::create([
            'business_id' => $otherBiz->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->ownerToken}")
            ->withHeader('X-Business-Id', $otherBiz->id)
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'waba_id' => 'waba_unique_123',
                'phone_number_id' => 'phone_id_unique_123',
                'accessToken' => 'mock_token',
            ]);

        $res->assertStatus(422);
        $res->assertJsonPath('error.code', 'META_ASSET_ALREADY_LINKED');
    }

    /** 18. Pagination for conversations list */
    public function test_conversation_list_pagination(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $cust = Customer::create([
                'business_id' => $this->business->id,
                'name' => "Customer {$i}",
                'phone' => "+9230000000{$i}",
            ]);
            Conversation::create([
                'business_id' => $this->business->id,
                'customer_id' => $cust->id,
                'status' => 'active',
                'handling_mode' => 'ai',
                'channel' => 'whatsapp',
                'last_message_at' => now()->subMinutes(30 - $i),
            ]);
        }

        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?per_page=10&page=1');

        $res->assertStatus(200);
        $data = $res->json('data');
        $this->assertCount(10, $data);
        $this->assertEquals(25, $res->json('meta.total'));
    }

    /** 19. Pagination for conversation messages */
    public function test_conversation_messages_pagination(): void
    {
        $cust = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Active Customer',
            'phone' => '+923001239999',
        ]);
        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $cust->id,
            'status' => 'active',
            'handling_mode' => 'human',
            'channel' => 'whatsapp',
        ]);

        for ($i = 1; $i <= 30; $i++) {
            Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $conv->id,
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => "Message number {$i}",
                'status' => 'delivered',
                'created_at' => now()->subMinutes(35 - $i),
            ]);
        }

        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages?per_page=10&page=1");

        $res->assertStatus(200);
        $data = $res->json('data');
        $this->assertCount(10, $data);
        $this->assertEquals(30, $res->json('meta.total'));
    }
}
