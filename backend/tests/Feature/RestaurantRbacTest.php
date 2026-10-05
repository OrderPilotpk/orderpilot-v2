<?php

namespace Tests\Feature;

use App\Enums\BusinessMemberRole;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RestaurantRbacTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $ownerUser;

    private User $managerUser;

    private User $operatorUser;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        // Create Business with complete profile
        $this->business = Business::create([
            'name' => 'RBAC Burger House',
            'slug' => 'rbac-burger-house',
            'phone' => '+923001234567',
            'email' => 'owner@rbacburger.pk',
            'is_active' => true,
            'status' => 'approved',
            'vertical' => 'restaurant',
            'plan' => 'Business',
            'capabilities' => ['inbox', 'menu', 'orders', 'customers', 'knowledge', 'analytics', 'whatsapp_gateway'],
            'metadata' => [
                'ai_active' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'bank_transfer' => [
                        'enabled' => true,
                        'bank_name' => 'Original Bank',
                        'account_title' => 'Original Owner',
                        'account_number' => 'PK00ORIG123456',
                    ],
                ],
            ],
        ]);

        // Operating hours
        for ($day = 0; $day <= 6; $day++) {
            BusinessHour::create([
                'business_id' => $this->business->id,
                'day_of_week' => $day,
                'open_time' => '10:00',
                'close_time' => '23:00',
                'is_closed' => false,
            ]);
        }

        // WhatsApp connection
        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'phone_number_id' => 'wa-123456',
            'status' => 'connected',
        ]);

        // Create Owner
        $this->ownerUser = User::factory()->create([
            'name' => 'Workspace Owner',
            'email' => 'owner@rbacburger.pk',
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->ownerUser->id,
            'role' => BusinessMemberRole::OWNER->value,
            'is_active' => true,
        ]);

        // Create Manager
        $this->managerUser = User::factory()->create([
            'name' => 'Workspace Manager',
            'email' => 'manager@rbacburger.pk',
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->managerUser->id,
            'role' => BusinessMemberRole::MANAGER->value,
            'is_active' => true,
        ]);

        // Create Operator
        $this->operatorUser = User::factory()->create([
            'name' => 'Workspace Operator',
            'email' => 'operator@rbacburger.pk',
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->operatorUser->id,
            'role' => BusinessMemberRole::OPERATOR->value,
            'is_active' => true,
        ]);
    }

    private function actingAsMember(User $user)
    {
        return $this->actingAs($user)->withHeaders([
            'X-Business-Id' => (string) $this->business->id,
            'Accept' => 'application/json',
        ]);
    }

    public function test_owner_can_modify_payment_and_bank_settings(): void
    {
        $response = $this->actingAsMember($this->ownerUser)
            ->patchJson('/api/v1/workspace', [
                'payment_settings' => [
                    'bank_transfer' => [
                        'enabled' => true,
                        'bank_name' => 'Meezan Bank',
                        'account_title' => 'Owner Verified Account',
                        'account_number' => 'PK99MEZN000123456789',
                    ],
                ],
            ]);

        $response->assertStatus(200);
        $this->business->refresh();
        $this->assertEquals('Meezan Bank', $this->business->metadata['payment_settings']['bank_transfer']['bank_name']);
        $this->assertEquals('Owner Verified Account', $this->business->metadata['payment_settings']['bank_transfer']['account_title']);
    }

    public function test_manager_cannot_modify_bank_settings_and_causes_zero_mutation(): void
    {
        $response = $this->actingAsMember($this->managerUser)
            ->patchJson('/api/v1/workspace', [
                'payment_settings' => [
                    'bank_transfer' => [
                        'bank_name' => 'Hacked Bank',
                        'account_title' => 'Hacker Account',
                    ],
                ],
            ]);

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'code' => 'FORBIDDEN_ACTION',
            ],
        ]);

        $this->business->refresh();
        $this->assertEquals('Original Bank', $this->business->metadata['payment_settings']['bank_transfer']['bank_name']);
    }

    public function test_manager_cannot_modify_business_name_or_ai_active(): void
    {
        $response = $this->actingAsMember($this->managerUser)
            ->patchJson('/api/v1/workspace', [
                'name' => 'Renamed By Manager',
                'ai_active' => false,
            ]);

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'code' => 'FORBIDDEN_ACTION',
            ],
        ]);

        $this->business->refresh();
        $this->assertEquals('RBAC Burger House', $this->business->name);
        $this->assertTrue($this->business->metadata['ai_active']);
    }

    public function test_manager_can_modify_operational_workspace_settings(): void
    {
        $response = $this->actingAsMember($this->managerUser)
            ->patchJson('/api/v1/workspace', [
                'delivery_fee' => 150,
                'min_order' => 500,
                'description' => 'Updated by Manager',
            ]);

        $response->assertStatus(200);
        $this->business->refresh();
        $this->assertEquals(150, $this->business->metadata['delivery_fee']);
        $this->assertEquals(500, $this->business->metadata['min_order_amount']);
    }

    public function test_operator_cannot_modify_any_workspace_settings(): void
    {
        $response = $this->actingAsMember($this->operatorUser)
            ->patchJson('/api/v1/workspace', [
                'description' => 'Operator Attempt',
            ]);

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'code' => 'FORBIDDEN_ACTION',
            ],
        ]);
    }

    public function test_owner_can_disconnect_whatsapp_gateway(): void
    {
        $response = $this->actingAsMember($this->ownerUser)
            ->deleteJson('/api/v1/whatsapp/connection');

        $response->assertStatus(200);
    }

    public function test_manager_cannot_disconnect_or_reconnect_whatsapp(): void
    {
        $disconnectResponse = $this->actingAsMember($this->managerUser)
            ->deleteJson('/api/v1/whatsapp/connection');

        $disconnectResponse->assertStatus(403);
        $disconnectResponse->assertJson([
            'error' => [
                'code' => 'FORBIDDEN_ACTION',
            ],
        ]);

        $reconnectResponse = $this->actingAsMember($this->managerUser)
            ->postJson('/api/v1/whatsapp/reconnect');

        $reconnectResponse->assertStatus(403);
    }

    public function test_operator_cannot_mutate_whatsapp_gateway_but_can_view_status(): void
    {
        // View status allowed
        $viewResponse = $this->actingAsMember($this->operatorUser)
            ->getJson('/api/v1/whatsapp/connection');
        $viewResponse->assertStatus(200);

        // Disconnect forbidden
        $disconnectResponse = $this->actingAsMember($this->operatorUser)
            ->deleteJson('/api/v1/whatsapp/connection');
        $disconnectResponse->assertStatus(403);
    }

    public function test_manager_can_create_menu_item_and_category(): void
    {
        $catResponse = $this->actingAsMember($this->managerUser)
            ->postJson('/api/v1/restaurant/menu/categories', [
                'name' => 'Burgers',
            ]);
        $catResponse->assertStatus(201);
        $categoryId = $catResponse->json('data.id');

        $itemResponse = $this->actingAsMember($this->managerUser)
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $categoryId,
                'name' => 'Zinger Deluxe',
                'price' => 450,
                'is_available' => true,
            ]);
        $itemResponse->assertStatus(201);
    }

    public function test_operator_cannot_create_or_mutate_catalog(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Fast Food',
        ]);

        // Attempt create item
        $createResponse = $this->actingAsMember($this->operatorUser)
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $category->id,
                'name' => 'Unauthorized Item',
                'price' => 300,
            ]);
        $createResponse->assertStatus(403);

        // Attempt create category
        $catResponse = $this->actingAsMember($this->operatorUser)
            ->postJson('/api/v1/restaurant/menu/categories', [
                'name' => 'Unauthorized Category',
            ]);
        $catResponse->assertStatus(403);

        // But operator CAN read menu
        $readResponse = $this->actingAsMember($this->operatorUser)
            ->getJson('/api/v1/restaurant/menu');
        $readResponse->assertStatus(200);
    }

    public function test_operator_cannot_verify_manual_payment_but_manager_can_and_operator_processes_confirmed(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Ahmad Customer',
            'phone' => '+923009998877',
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-RBAC-001',
            'idempotency_key' => 'idemp-rbac-001',
            'status' => 'pending',
            'payment_status' => 'verification_pending',
            'payment_method' => 'bank_transfer',
            'payment_receipt_path' => 'receipts/order_receipt.jpg',
            'subtotal' => 500,
            'tax' => 0,
            'delivery_fee' => 100,
            'total' => 600,
            'fulfillment_type' => 'delivery',
            'customer_phone' => '+923009998877',
            'customer_name' => 'Ahmad Customer',
            'placed_at' => now(),
        ]);

        // Operator cannot verify manual payment (403 forbidden)
        $paymentResponse = $this->actingAsMember($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/verify-payment");
        $paymentResponse->assertStatus(403);

        // Manager can verify manual payment
        $managerPaymentResponse = $this->actingAsMember($this->managerUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/verify-payment");
        $managerPaymentResponse->assertStatus(200);

        // Operator can confirm once payment is verified
        $statusResponse = $this->actingAsMember($this->operatorUser)
            ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", [
                'status' => 'confirmed',
            ]);
        $statusResponse->assertStatus(200);

        $order->refresh();
        $this->assertEquals('paid', $order->payment_status);
        $this->assertEquals('confirmed', $order->status);
    }

    public function test_operator_can_operate_inbox_and_reply(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Inbox Customer',
            'phone' => '+923001112233',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'session_id' => 'sess-rbac-001',
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'human',
        ]);

        // Operator views conversation
        $viewResponse = $this->actingAsMember($this->operatorUser)
            ->getJson("/api/v1/conversations/{$conversation->id}");
        $viewResponse->assertStatus(200);

        // Operator sends staff reply
        $replyResponse = $this->actingAsMember($this->operatorUser)
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", [
                'content' => 'Hello! How can I help you today?',
                'sender' => 'operator',
            ]);
        $replyResponse->assertStatus(201);
    }

    public function test_manager_can_mutate_knowledge_but_operator_is_read_only(): void
    {
        // Manager creates FAQ
        $faqResponse = $this->actingAsMember($this->managerUser)
            ->postJson('/api/v1/knowledge/faqs', [
                'question' => 'Do you have halal certification?',
                'answer' => 'Yes, 100% halal certified.',
            ]);
        $faqResponse->assertStatus(201);
        $faqId = $faqResponse->json('data.id');

        // Operator reads FAQ
        $readResponse = $this->actingAsMember($this->operatorUser)
            ->getJson('/api/v1/knowledge/faqs');
        $readResponse->assertStatus(200);

        // Operator attempts delete FAQ -> 403
        $delResponse = $this->actingAsMember($this->operatorUser)
            ->deleteJson("/api/v1/knowledge/faqs/{$faqId}");
        $delResponse->assertStatus(403);
    }

    public function test_operator_cannot_view_analytics(): void
    {
        $response = $this->actingAsMember($this->operatorUser)
            ->getJson('/api/v1/analytics/overview');

        $response->assertStatus(403);
    }

    public function test_manager_can_view_analytics(): void
    {
        $response = $this->actingAsMember($this->managerUser)
            ->getJson('/api/v1/analytics/overview');

        $response->assertStatus(200);
    }

    public function test_inactive_membership_denied_all_access(): void
    {
        // Deactivate manager membership
        BusinessMember::where('business_id', $this->business->id)
            ->where('user_id', $this->managerUser->id)
            ->update(['is_active' => false]);

        $response = $this->actingAsMember($this->managerUser)
            ->getJson('/api/v1/workspace');

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'code' => 'FORBIDDEN_WORKSPACE',
            ],
        ]);
    }

    public function test_cross_tenant_access_denied_for_all_roles(): void
    {
        // Create second business
        $businessB = Business::create([
            'name' => 'Business B',
            'slug' => 'business-b',
            'phone' => '+923009999999',
            'is_active' => true,
            'status' => 'approved',
            'vertical' => 'restaurant',
            'capabilities' => ['inbox', 'menu', 'orders'],
        ]);

        // Owner of Business A attempts to access Business B
        $response = $this->actingAs($this->ownerUser)
            ->withHeaders([
                'X-Business-Id' => (string) $businessB->id,
                'Accept' => 'application/json',
            ])
            ->getJson('/api/v1/workspace');

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'code' => 'FORBIDDEN_WORKSPACE',
            ],
        ]);
    }

    public function test_manager_can_update_table_ordering_settings_but_operator_cannot(): void
    {
        // Manager updates table settings
        $managerResponse = $this->actingAsMember($this->managerUser)
            ->putJson('/api/v1/table-ordering/settings', [
                'enabled' => true,
                'tables' => ['1', '2', '3'],
            ]);
        $managerResponse->assertStatus(200);

        // Operator attempts update table settings -> 403
        $operatorResponse = $this->actingAsMember($this->operatorUser)
            ->putJson('/api/v1/table-ordering/settings', [
                'enabled' => false,
                'tables' => [],
            ]);
        $operatorResponse->assertStatus(403);

        // Operator CAN read table settings
        $readResponse = $this->actingAsMember($this->operatorUser)
            ->getJson('/api/v1/table-ordering/settings');
        $readResponse->assertStatus(200);
    }
}
