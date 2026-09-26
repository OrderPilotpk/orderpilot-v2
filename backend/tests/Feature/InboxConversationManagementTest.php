<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\GatewayEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InboxConversationManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $manager;
    private User $operator;
    private User $otherUser;
    private Business $business;
    private Business $otherBusiness;
    private string $ownerToken;
    private string $managerToken;
    private string $operatorToken;
    private string $otherToken;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([
            \App\Events\ConversationUpdated::class,
            \App\Events\MessageCreated::class,
            \App\Events\WhatsAppConnectionUpdated::class,
        ]);

        $this->owner = User::factory()->create(['name' => 'Owner']);
        $this->manager = User::factory()->create(['name' => 'Manager']);
        $this->operator = User::factory()->create(['name' => 'Operator']);
        $this->otherUser = User::factory()->create(['name' => 'Other User']);

        $this->business = Business::create([
            'name' => 'Pizza House',
            'slug' => 'pizza-house',
            'type' => 'restaurant',
            'is_active' => true,
            'features' => [
                'baileys_gateway' => true,
                'meta_cloud_api' => true,
            ],
        ]);

        $this->otherBusiness = Business::create([
            'name' => 'Other Shop',
            'slug' => 'other-shop',
            'type' => 'restaurant',
            'is_active' => true,
            'features' => [
                'baileys_gateway' => true,
            ],
        ]);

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

        BusinessMember::create([
            'business_id' => $this->otherBusiness->id,
            'user_id' => $this->otherUser->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->ownerToken = $this->owner->createToken('test', ['*'])->plainTextToken;
        $this->managerToken = $this->manager->createToken('test', ['*'])->plainTextToken;
        $this->operatorToken = $this->operator->createToken('test', ['*'])->plainTextToken;
        $this->otherToken = $this->otherUser->createToken('test', ['*'])->plainTextToken;
    }

    private function createCustomerConversation(string $phone = '+923001112233', array $convAttributes = []): Conversation
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'phone' => $phone,
            'whatsapp_jid' => preg_replace('/\D/', '', $phone) . '@s.whatsapp.net',
            'name' => 'Customer ' . $phone,
            'is_test' => false,
        ]);

        return Conversation::create(array_merge([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'remote_jid' => $customer->whatsapp_jid,
            'canonical_reply_jid' => $customer->whatsapp_jid,
            'status' => 'open',
            'handling_mode' => 'human',
            'unread_count' => 0,
            'last_message_at' => now(),
            'last_message_preview' => 'Hello',
        ], $convAttributes));
    }

    public function test_pin_and_unpin_conversation(): void
    {
        $conv = $this->createCustomerConversation('+923001000001');

        $pinRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/pin");

        $pinRes->assertOk();
        $this->assertTrue($pinRes->json('data.isPinned'));
        $this->assertNotNull($conv->fresh()->pinned_at);

        $unpinRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/unpin");

        $unpinRes->assertOk();
        $this->assertFalse($unpinRes->json('data.isPinned'));
        $this->assertNull($conv->fresh()->pinned_at);
    }

    public function test_pinned_conversations_appear_first_in_ordering(): void
    {
        $conv1 = $this->createCustomerConversation('+923001000001', [
            'last_message_at' => now()->subMinutes(10),
            'pinned_at' => null,
        ]);

        $conv2 = $this->createCustomerConversation('+923001000002', [
            'last_message_at' => now()->subMinutes(1),
            'pinned_at' => null,
        ]);

        // Prior to pin: conv2 is newer than conv1
        $listRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations');

        $listRes->assertOk();
        $this->assertEquals($conv2->id, $listRes->json('data.0.id'));

        // Pin older conv1 -> conv1 must now appear first
        $conv1->update(['pinned_at' => now()]);

        $listResAfterPin = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations');

        $listResAfterPin->assertOk();
        $this->assertEquals($conv1->id, $listResAfterPin->json('data.0.id'));
        $this->assertEquals($conv2->id, $listResAfterPin->json('data.1.id'));
    }

    public function test_archive_and_unarchive_conversation(): void
    {
        $conv = $this->createCustomerConversation('+923001000003');

        $archiveRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/archive");

        $archiveRes->assertOk();
        $this->assertTrue($archiveRes->json('data.isArchived'));
        $this->assertNotNull($conv->fresh()->archived_at);

        // Excluded from default 'all' filter
        $allRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?filter=all');
        $this->assertEmpty($allRes->json('data'));

        // Appears in 'archived' filter
        $archivedRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?filter=archived');
        $this->assertCount(1, $archivedRes->json('data'));
        $this->assertEquals($conv->id, $archivedRes->json('data.0.id'));

        // Unarchive
        $unarchiveRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/unarchive");

        $unarchiveRes->assertOk();
        $this->assertFalse($unarchiveRes->json('data.isArchived'));
        $this->assertNull($conv->fresh()->archived_at);
    }

    public function test_new_inbound_message_automatically_unarchives_conversation(): void
    {
        $conv = $this->createCustomerConversation('+923001000004', [
            'archived_at' => now()->subDay(),
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => $this->business->id,
            'status' => 'connected',
        ]);

        $processor = app(GatewayEventProcessor::class);
        $processor->process([
            'event_id' => 'evt_inbound_unarchive_1',
            'event_type' => 'message.received',
            'session_id' => $connection->session_id,
            'payload' => [
                'whatsapp_message_id' => 'wam_unarchive_test_1',
                'from_phone' => '+923001000004',
                'remote_jid' => '923001000004@s.whatsapp.net',
                'content' => 'Hey, I want to order again!',
            ],
        ]);

        $this->assertNull($conv->fresh()->archived_at, 'Inbound customer message must auto-unarchive conversation');
    }

    public function test_mark_read_and_manual_mark_unread(): void
    {
        $conv = $this->createCustomerConversation('+923001000005', [
            'unread_count' => 3,
        ]);

        // Mark as Read
        $readRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/read");

        $readRes->assertOk();
        $this->assertEquals(0, $conv->fresh()->unread_count);
        $this->assertNull($conv->fresh()->manually_unread_at);

        // Mark as Unread (manual reminder flag)
        $unreadRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/unread");

        $unreadRes->assertOk();
        $this->assertTrue($unreadRes->json('data.isManuallyUnread'));
        $this->assertNotNull($conv->fresh()->manually_unread_at);

        // Appears in 'unread' filter even if provider unread_count is 0
        $unreadFilterRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?filter=unread');

        $unreadFilterRes->assertOk();
        $this->assertCount(1, $unreadFilterRes->json('data'));
        $this->assertEquals($conv->id, $unreadFilterRes->json('data.0.id'));
    }

    public function test_block_and_unblock_enforces_rbac_and_stops_operator_and_ai_sends(): void
    {
        $conv = $this->createCustomerConversation('+923001000006');

        // Operator cannot block (RBAC check)
        \Laravel\Sanctum\Sanctum::actingAs($this->operator);
        $opBlockRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/block");

        $opBlockRes->assertForbidden();

        // Manager can block
        \Laravel\Sanctum\Sanctum::actingAs($this->manager);
        $mgrBlockRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/block");

        $mgrBlockRes->assertOk();
        $this->assertTrue($mgrBlockRes->json('data.isBlocked'));
        $this->assertNotNull($conv->fresh()->blocked_at);

        // Operator send attempt is blocked with 422 CONVERSATION_BLOCKED
        \Laravel\Sanctum\Sanctum::actingAs($this->operator);
        $sendRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/messages", [
                'content' => 'Hello customer',
            ]);

        $sendRes->assertStatus(422);
        $sendRes->assertJsonPath('error.code', 'CONVERSATION_BLOCKED');

        // Unblock (Manager / Owner)
        \Laravel\Sanctum\Sanctum::actingAs($this->manager);
        $unblockRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/unblock");

        $unblockRes->assertOk();
        $this->assertFalse($unblockRes->json('data.isBlocked'));
        $this->assertNull($conv->fresh()->blocked_at);
    }

    public function test_clear_chat_sets_history_boundary_and_hides_previous_messages(): void
    {
        $conv = $this->createCustomerConversation('+923001000007');

        // Pre-clear message
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'whatsapp_message_id' => 'wam_clear_1',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Old message before clear',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subMinutes(5),
        ]);

        // Operator cannot clear chat (RBAC check)
        \Laravel\Sanctum\Sanctum::actingAs($this->operator);
        $opClearRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/clear");
        $opClearRes->assertForbidden();

        // Owner clears chat
        \Laravel\Sanctum\Sanctum::actingAs($this->owner);
        $ownerClearRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/clear");

        $ownerClearRes->assertOk();
        $this->assertNotNull($conv->fresh()->cleared_at);

        // Fetching messages returns empty (pre-clear hidden)
        \Laravel\Sanctum\Sanctum::actingAs($this->operator);
        $msgsRes1 = $this->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages");

        $msgsRes1->assertOk();
        $this->assertEmpty($msgsRes1->json('data'));

        // Post-clear new message arrives (advance time by 1 minute)
        \Carbon\Carbon::setTestNow(now()->addMinute());

        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'whatsapp_message_id' => 'wam_clear_2',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'New message after clear',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        $msgsRes2 = $this->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages");

        $msgsRes2->assertOk();
        $this->assertCount(1, $msgsRes2->json('data'));
        $this->assertEquals('New message after clear', $msgsRes2->json('data.0.content'));
    }

    public function test_bulk_delete_messages_soft_deletes_and_excludes_from_history_and_search(): void
    {
        $conv = $this->createCustomerConversation('+923001000008');

        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'whatsapp_message_id' => 'wam_del_1',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Confidential secret password',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'whatsapp_message_id' => 'wam_del_2',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Normal message to keep',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        // Operator cannot delete messages (RBAC check)
        \Laravel\Sanctum\Sanctum::actingAs($this->operator);
        $opDelRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/messages/bulk-delete", [
                'message_ids' => [$msg1->id],
            ]);
        $opDelRes->assertForbidden();

        // Manager bulk deletes msg1
        \Laravel\Sanctum\Sanctum::actingAs($this->manager);
        $mgrDelRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/messages/bulk-delete", [
                'message_ids' => [$msg1->id],
            ]);

        $mgrDelRes->assertOk();
        $this->assertEquals(1, $mgrDelRes->json('data.deleted_count'));
        $this->assertSoftDeleted('messages', ['id' => $msg1->id]);

        // Excluded from normal history
        \Laravel\Sanctum\Sanctum::actingAs($this->operator);
        $historyRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages");

        $historyRes->assertOk();
        $this->assertCount(1, $historyRes->json('data'));
        $this->assertEquals('Normal message to keep', $historyRes->json('data.0.content'));

        // Excluded from message search
        $searchRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/search?q=secret");

        $searchRes->assertOk();
        $this->assertEmpty($searchRes->json('data'));
    }

    public function test_message_search_across_full_conversation_history(): void
    {
        $conv = $this->createCustomerConversation('+923001000009');

        for ($i = 1; $i <= 5; $i++) {
            Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $conv->id,
                'whatsapp_message_id' => "wam_search_{$i}",
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => $i === 3 ? 'Special keyword target message' : "Random chatter {$i}",
                'message_type' => 'text',
                'status' => 'received',
                'created_at' => now()->subMinutes(10 - $i),
            ]);
        }

        $searchRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/search?q=target");

        $searchRes->assertOk();
        $this->assertCount(1, $searchRes->json('data'));
        $this->assertEquals('Special keyword target message', $searchRes->json('data.0.content'));
    }

    public function test_active_order_receipt_extraction_and_filtering(): void
    {
        $conv = $this->createCustomerConversation('+923001000010');
        $customer = $conv->customer;

        // 1. Completed order (Must be ignored)
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conv->id,
            'order_number' => 'ORD-1001',
            'status' => 'completed',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
            'is_test' => false,
        ]);

        // 2. Cancelled order (Must be ignored)
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conv->id,
            'order_number' => 'ORD-1002',
            'status' => 'cancelled',
            'subtotal' => 600,
            'total' => 600,
            'placed_at' => now(),
            'is_test' => false,
        ]);

        // 3. Test order for real customer (Must be ignored)
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conv->id,
            'order_number' => 'ORD-1003',
            'status' => 'preparing',
            'subtotal' => 700,
            'total' => 700,
            'placed_at' => now(),
            'is_test' => true,
        ]);

        // When only completed/cancelled/test exist -> returns null
        $emptyActiveRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/active-order");

        $emptyActiveRes->assertOk();
        $this->assertNull($emptyActiveRes->json('data'));

        // 4. Real active order (preparing) with items
        $activeOrder = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conv->id,
            'order_number' => 'ORD-1004',
            'status' => 'preparing',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 12, Street 4, F-7/2',
            'area' => 'F-7',
            'subtotal' => 1200,
            'delivery_fee' => 100,
            'discount' => 50,
            'total' => 1250,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'placed_at' => now(),
            'is_test' => false,
        ]);

        RestaurantOrderItem::create([
            'restaurant_order_id' => $activeOrder->id,
            'item_name_snapshot' => 'Chicken Tikka Pizza',
            'unit_price' => 1200,
            'quantity' => 1,
            'variant_name_snapshot' => 'Large',
            'add_ons_snapshot' => [['name' => 'Extra Cheese', 'price' => 150]],
            'line_total' => 1200,
        ]);

        $activeRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/active-order");

        $activeRes->assertOk();
        $this->assertEquals('ORD-1004', $activeRes->json('data.orderNumber'));
        $this->assertEquals('preparing', $activeRes->json('data.status'));
        $this->assertEquals(1250, $activeRes->json('data.total'));
        $this->assertEquals('House 12, Street 4, F-7/2', $activeRes->json('data.deliveryAddress'));
        $this->assertCount(1, $activeRes->json('data.items'));
        $this->assertEquals('Chicken Tikka Pizza', $activeRes->json('data.items.0.name'));
        $this->assertEquals('Large', $activeRes->json('data.items.0.variantName'));
    }

    public function test_cross_tenant_idor_rejected(): void
    {
        $conv = $this->createCustomerConversation('+923001000011');

        // Other business user attempts to pin/block/view conv
        $idorRes = $this->withHeader('Authorization', "Bearer {$this->otherToken}")
            ->withHeader('X-Business-Id', $this->otherBusiness->id)
            ->postJson("/api/v1/conversations/{$conv->id}/pin");

        $idorRes->assertNotFound();
    }

    public function test_presence_endpoint_truthful_and_tenant_scoped(): void
    {
        $conv = $this->createCustomerConversation('+923001000012');

        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => $this->business->id,
            'status' => 'connected',
        ]);

        Http::fake([
            '*/internal/sessions/*/presence*' => Http::response([
                'data' => [
                    'presence' => 'available',
                    'lastSeen' => null,
                ],
            ], 200),
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/presence");

        $res->assertOk();
        $this->assertEquals('available', $res->json('data.presence'));
        $this->assertEquals('Online', $res->json('data.status_text'));
        $this->assertTrue($res->json('data.supported'));
    }

    public function test_profile_picture_endpoint_truthful_and_tenant_scoped(): void
    {
        $conv = $this->createCustomerConversation('+923001000013');

        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => $this->business->id,
            'status' => 'connected',
        ]);

        Http::fake([
            '*/internal/sessions/*/profile-picture*' => Http::response([
                'data' => [
                    'url' => 'https://pps.whatsapp.net/v/t61.24694-24/test.jpg',
                ],
            ], 200),
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/profile-picture");

        $res->assertOk();
        $this->assertEquals('https://pps.whatsapp.net/v/t61.24694-24/test.jpg', $res->json('data.url'));
    }

    public function test_bulk_delete_messages_fails_all_or_nothing_when_foreign_message_smuggled(): void
    {
        $conv = $this->createCustomerConversation('+923001000015');
        $otherConv = $this->createCustomerConversation('+923001000016');

        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'whatsapp_message_id' => 'wam_valid_1',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Valid message in current conv',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        $foreignMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $otherConv->id,
            'whatsapp_message_id' => 'wam_foreign_1',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Foreign message in another conv',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        \Laravel\Sanctum\Sanctum::actingAs($this->manager);
        $smuggleRes = $this->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/conversations/{$conv->id}/messages/bulk-delete", [
                'message_ids' => [$msg1->id, $foreignMsg->id],
            ]);

        $smuggleRes->assertStatus(422);

        // Transaction must roll back completely (neither message deleted)
        $this->assertNotSoftDeleted('messages', ['id' => $msg1->id]);
        $this->assertNotSoftDeleted('messages', ['id' => $foreignMsg->id]);
    }

    public function test_meta_cloud_profile_picture_and_presence_unsupported_and_does_not_call_baileys(): void
    {
        $conv = $this->createCustomerConversation('+923001000017', [
            'metadata' => ['transport' => 'meta_cloud'],
        ]);

        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'status' => 'connected',
            'settings' => ['transport' => 'meta_cloud'],
        ]);

        Http::fake([
            '*/internal/sessions/*' => Http::response([], 500),
        ]);

        // 1. Profile Picture: returns supported=false, url=null, fallback initials
        $profRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/profile-picture");

        $profRes->assertOk();
        $this->assertNull($profRes->json('data.url'));
        $this->assertEquals('CU', $profRes->json('data.fallback'));

        // 2. Presence: returns supported=false, presence=unsupported
        $presRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/presence");

        $presRes->assertOk();
        $this->assertFalse($presRes->json('data.supported'));
        $this->assertEquals('unsupported', $presRes->json('data.presence'));
        $this->assertNull($presRes->json('data.last_seen'));

        Http::assertNothingSent();
    }

    public function test_message_search_over_50_historical_messages_excluding_cleared_and_soft_deleted(): void
    {
        $conv = $this->createCustomerConversation('+923001000018');

        // Create 60 older messages
        for ($i = 1; $i <= 60; $i++) {
            Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $conv->id,
                'whatsapp_message_id' => "wam_hist_{$i}",
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => $i === 15 ? 'Secret deep history golden ticket' : "Chat log line {$i}",
                'message_type' => 'text',
                'status' => 'received',
                'created_at' => now()->subHours(65 - $i),
            ]);
        }

        // Search finds message #15 deep in historical messages outside page 1
        $searchRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/search?q=golden+ticket");

        $searchRes->assertOk();
        $this->assertCount(1, $searchRes->json('data'));
        $this->assertEquals('Secret deep history golden ticket', $searchRes->json('data.0.content'));

        // Soft deleting message #15 hides it from search
        $targetMsg = Message::where('content', 'Secret deep history golden ticket')->firstOrFail();
        $targetMsg->delete();

        $searchResAfterDel = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/search?q=golden+ticket");

        $searchResAfterDel->assertOk();
        $this->assertEmpty($searchResAfterDel->json('data'));
    }

    public function test_queued_ai_job_aborts_immediately_if_conversation_becomes_blocked(): void
    {
        $conv = $this->createCustomerConversation('+923001000014', [
            'handling_mode' => 'ai',
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'whatsapp_message_id' => 'wam_ai_block_1',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'I want 2 large pizzas',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        // Conversation gets blocked before or while AI job runs
        $conv->update(['blocked_at' => now()]);

        $job = new \App\Jobs\ProcessConversationMessage($conv->id, $msg->id);
        $mockEngine = $this->createMock(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $mockEngine->expects($this->never())->method('respond');

        $job->handle($mockEngine);

        // Verify no outbound AI messages created
        $outboundCount = Message::where('conversation_id', $conv->id)
            ->where('direction', 'outbound')
            ->count();

        $this->assertEquals(0, $outboundCount, 'Blocked conversation must not generate or send AI replies');
    }

    public function test_blocked_inbound_message_does_not_auto_unblock(): void
    {
        $conv = $this->createCustomerConversation('+923001000019', [
            'blocked_at' => now(),
        ]);

        $processor = app(GatewayEventProcessor::class);
        $processor->process([
            'event_id' => 'evt_test_blocked_inbound',
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'data' => [
                'remote_jid' => $conv->remote_jid,
                'whatsapp_message_id' => 'wam_inbound_blocked',
                'phone' => '+923001000019',
                'text' => 'Hello while blocked',
            ],
        ]);

        $this->assertNotNull($conv->fresh()->blocked_at, 'Blocked conversation must remain blocked on inbound');
    }

    public function test_message_context_retrieval_for_search_jump_over_80_messages(): void
    {
        $conv = $this->createCustomerConversation('+923001000020');

        // Create 85 messages spread over time
        $messages = [];
        for ($i = 1; $i <= 85; $i++) {
            $msg = Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $conv->id,
                'whatsapp_message_id' => "wam_context_jump_{$i}",
                'direction' => $i % 2 === 0 ? 'outbound' : 'inbound',
                'sender_type' => $i % 2 === 0 ? 'operator' : 'customer',
                'content' => $i === 20 ? 'Target deep historical order confirmation code ABC-99' : "Message log item {$i}",
                'message_type' => 'text',
                'status' => 'received',
                'created_at' => now()->subMinutes(90 - $i),
            ]);
            $messages[$i] = $msg;
        }

        $targetMsg = $messages[20];

        // 1. Search returns target
        $searchRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/search-messages?q=ABC-99");

        $searchRes->assertOk();
        $this->assertCount(1, $searchRes->json('data'));
        $this->assertEquals($targetMsg->id, $searchRes->json('data.0.id'));

        // 2. Context endpoint returns bounded window containing target
        $contextRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/{$targetMsg->id}/context?before=10&after=10");

        $contextRes->assertOk();
        $this->assertEquals($targetMsg->id, $contextRes->json('data.target_id'));
        $contextMsgs = $contextRes->json('data.messages');
        $this->assertCount(21, $contextMsgs, 'Window must contain 10 before + target + 10 after');
        $this->assertTrue(collect($contextMsgs)->pluck('id')->contains($targetMsg->id));
        $this->assertTrue($contextRes->json('data.has_more_before'));
        $this->assertTrue($contextRes->json('data.has_more_after'));

        // 3. Foreign tenant cannot fetch context (403/404)
        $foreignRes = $this->withHeader('Authorization', "Bearer {$this->otherToken}")
            ->withHeader('X-Business-Id', $this->otherBusiness->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/{$targetMsg->id}/context");

        $this->assertTrue(in_array($foreignRes->status(), [403, 404]), 'Cross tenant context request must be rejected');

        // 4. Deleted target cannot be opened (404)
        $targetMsg->delete();
        $deletedRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/{$targetMsg->id}/context");

        $deletedRes->assertNotFound();

        // 5. Pre-clear target cannot be opened (404)
        $preClearMsg = $messages[5];
        $conv->update(['cleared_at' => now()->subMinutes(80)]); // cleared after msg 5, before msg 20
        $clearedRes = $this->withHeader('Authorization', "Bearer {$this->operatorToken}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$conv->id}/messages/{$preClearMsg->id}/context");

        $clearedRes->assertNotFound();
    }
}
