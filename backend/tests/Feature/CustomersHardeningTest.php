<?php

namespace Tests\Feature;

use App\Domain\AI\Services\ConversationStateSnapshotService;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\Restaurant\Services\CustomerMetricsService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\CustomerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomersHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $owner;

    private string $token;

    private CustomerService $customerService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Test Restaurant',
            'slug' => 'test-restaurant',
            'currency' => 'PKR',
            'vertical' => 'restaurant',
        ]);

        $this->owner = User::create([
            'name' => 'Owner User',
            'email' => 'owner@test.com',
            'password' => bcrypt('password123'),
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);
        $this->token = $this->owner->createToken('test')->plainTextToken;
        $this->customerService = app(CustomerService::class);
    }

    /**
     * 1. Address Corruption Repair & AI Safe Address Snapshot
     */
    public function test_corrupted_delivery_address_is_cleared_and_ai_requires_address(): void
    {
        // Corrupted customer where delivery_address equals notes
        $corruptedCust = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Ahmed Khan',
            'phone' => '+923219876543',
            'notes' => 'Prefers spicy food, regular delivery customer in Clifton Block 4.',
            'delivery_address' => 'Prefers spicy food, regular delivery customer in Clifton Block 4.',
        ]);

        // Legitimate customer with real address
        $legitCust = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Sara Farooq',
            'phone' => '+923334445556',
            'notes' => 'Call before arriving',
            'delivery_address' => 'House 45, Street 12, Phase 5, DHA, Karachi',
        ]);

        // Run repair logic
        DB::table('customers')
            ->whereNotNull('delivery_address')
            ->whereNotNull('notes')
            ->whereColumn('delivery_address', 'notes')
            ->where('notes', '!=', '')
            ->update(['delivery_address' => null]);

        $corruptedCust->refresh();
        $legitCust->refresh();

        $this->assertNull($corruptedCust->delivery_address);
        $this->assertEquals('Prefers spicy food, regular delivery customer in Clifton Block 4.', $corruptedCust->notes);
        $this->assertEquals('House 45, Street 12, Phase 5, DHA, Karachi', $legitCust->delivery_address);

        // AI Conversation State Snapshot check
        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $corruptedCust->id,
            'channel' => 'whatsapp',
            'status' => 'open',
        ]);

        $snapshotService = app(ConversationStateSnapshotService::class);
        $snapshot = $snapshotService->buildSnapshot($this->business, $conv);

        $this->assertFalse($snapshot['has_saved_delivery_address']);
        $this->assertNull($snapshot['saved_delivery_address']);
    }

    /**
     * 2. AI CreateOrderTool fails when delivery address is missing
     */
    public function test_create_order_tool_requires_delivery_address_when_not_saved(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Ali Raza',
            'phone' => '+923001112233',
            'delivery_address' => null,
        ]);

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Main Course',
        ]);

        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Biryani',
            'price' => 500.00,
            'is_available' => true,
        ]);

        $cart = Cart::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'subtotal' => 500.00,
            'total' => 500.00,
        ]);

        $cart->items()->create([
            'menu_item_id' => $item->id,
            'item_name_snapshot' => 'Biryani',
            'unit_price' => 500.00,
            'quantity' => 1,
            'line_total' => 500.00,
        ]);

        $tool = app(CreateOrderTool::class);
        $result = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => '',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $conv->id,
            'incoming_text' => 'deliver to me',
        ]);

        $this->assertFalse($result['success'] ?? false);
        $this->assertEquals('DELIVERY_ADDRESS_NOT_GROUNDED', $result['error']);
    }

    /**
     * 3. Nullable Phone Support
     */
    public function test_customer_with_null_phone_is_supported_and_searchable(): void
    {
        $nullPhoneCust = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'No Phone Guest',
            'phone' => null,
            'email' => 'guest@example.com',
            'delivery_area' => 'Gulshan',
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/customers?search=Guest');

        $response->assertStatus(200);
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals('No Phone Guest', $response->json('data.0.name'));
        $this->assertNull($response->json('data.0.phone'));
    }

    /**
     * 4. Canonical Completed Orders and Paid LTV Semantics
     */
    public function test_canonical_customer_metrics_semantics(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Metrics Test Customer',
            'phone' => '+923001234567',
        ]);

        // 1. Confirmed unpaid online order -> total_orders = 0, total_spend = 0
        $order1 = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'OP-1001',
            'customer_id' => $customer->id,
            'status' => 'confirmed',
            'payment_method' => 'jazzcash',
            'payment_status' => 'verification_pending',
            'subtotal' => 1500.00,
            'total' => 1500.00,
            'placed_at' => now(),
        ]);
        CustomerMetricsService::recalculate($customer);
        $customer->refresh();
        $this->assertEquals(0, $customer->total_orders);
        $this->assertEquals(0.00, (float) $customer->total_spend);

        // 2. Rejected payment order -> total_spend = 0
        $order2 = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'OP-1002',
            'customer_id' => $customer->id,
            'status' => 'new',
            'payment_method' => 'easypaisa',
            'payment_status' => 'rejected',
            'subtotal' => 2000.00,
            'total' => 2000.00,
            'placed_at' => now(),
        ]);
        CustomerMetricsService::recalculate($customer);
        $customer->refresh();
        $this->assertEquals(0, $customer->total_orders);
        $this->assertEquals(0.00, (float) $customer->total_spend);

        // 3. Paid verified online order in preparing -> total_orders = 0 (not completed), total_spend = 1200
        $order3 = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'OP-1003',
            'customer_id' => $customer->id,
            'status' => 'preparing',
            'payment_method' => 'bank_transfer',
            'payment_status' => 'paid',
            'subtotal' => 1200.00,
            'total' => 1200.00,
            'placed_at' => now(),
        ]);
        CustomerMetricsService::recalculate($customer);
        $customer->refresh();
        $this->assertEquals(0, $customer->total_orders);
        $this->assertEquals(1200.00, (float) $customer->total_spend);

        // 4. Completed COD order -> total_orders = 1, total_spend = 1200 + 800 = 2000
        $order4 = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'OP-1004',
            'customer_id' => $customer->id,
            'status' => 'completed',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'subtotal' => 800.00,
            'total' => 800.00,
            'placed_at' => now(),
        ]);
        CustomerMetricsService::recalculate($customer);
        $customer->refresh();
        $this->assertEquals(1, $customer->total_orders);
        $this->assertEquals(2000.00, (float) $customer->total_spend);

        // 5. Cancelled order -> no contribution
        $order5 = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'OP-1005',
            'customer_id' => $customer->id,
            'status' => 'cancelled',
            'payment_method' => 'cod',
            'subtotal' => 5000.00,
            'total' => 5000.00,
            'placed_at' => now(),
        ]);
        CustomerMetricsService::recalculate($customer);
        $customer->refresh();
        $this->assertEquals(1, $customer->total_orders);
        $this->assertEquals(2000.00, (float) $customer->total_spend);
    }

    /**
     * 5. Test Data Isolation & Newsletter Exclusion
     */
    public function test_test_data_and_newsletter_entities_are_excluded_from_directory(): void
    {
        // Real customer
        Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Real Patron',
            'phone' => '+923001239999',
            'is_test' => false,
        ]);

        // Test customer
        Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Test Customer',
            'phone' => 'TEST-001',
            'whatsapp_jid' => 'test_customer@test.local',
            'is_test' => true,
        ]);

        // Newsletter entity
        Customer::create([
            'business_id' => $this->business->id,
            'name' => 'WhatsApp Newsletter',
            'phone' => null,
            'whatsapp_jid' => '120363377933003170@newsletter',
            'is_test' => false,
        ]);

        $paginator = $this->customerService->listCustomers();
        $this->assertEquals(1, $paginator->total());
        $this->assertEquals('Real Patron', $paginator->items()[0]->name);
    }

    /**
     * 6. Server Pagination & per_page Clamping
     */
    public function test_server_pagination_clamps_per_page_to_100(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            Customer::create([
                'business_id' => $this->business->id,
                'name' => "Customer {$i}",
                'phone' => '+92300'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
            ]);
        }

        // Default 20 per page
        $res1 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/customers');

        $res1->assertStatus(200);
        $this->assertEquals(25, $res1->json('meta.total'));
        $this->assertEquals(20, $res1->json('meta.per_page'));
        $this->assertEquals(2, $res1->json('meta.last_page'));
        $this->assertCount(20, $res1->json('data'));

        // Clamp excessive per_page=500 to 100
        $res2 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/customers?per_page=500');

        $res2->assertStatus(200);
        $this->assertEquals(100, $res2->json('meta.per_page'));
        $this->assertCount(25, $res2->json('data'));
    }

    /**
     * 7. Tenant Isolation for Customer Details and Updates
     */
    public function test_cross_tenant_customer_access_is_forbidden(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Restaurant',
            'slug' => 'other-restaurant',
            'currency' => 'PKR',
        ]);

        $foreignCustomer = Customer::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Foreign Customer',
            'phone' => '+923007778899',
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/customers/{$foreignCustomer->id}");

        $response->assertStatus(404);
    }

    /**
     * 8. Phone Normalization on Customer Creation and Update
     */
    public function test_phone_normalization_converges_to_e164(): void
    {
        $createRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/customers', [
                'name' => 'Hamza Tariq',
                'phone' => '0300 123 4567',
                'delivery_area' => 'Bahria Town',
                'delivery_address' => 'Villa 12, Precinct 4',
            ]);

        $createRes->assertStatus(201);
        $this->assertEquals('+923001234567', $createRes->json('data.phone'));
        $this->assertEquals('Bahria Town', $createRes->json('data.area'));
        $this->assertEquals('Villa 12, Precinct 4', $createRes->json('data.address'));

        $id = $createRes->json('data.id');

        $updateRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/customers/{$id}", [
                'phone' => '923219998877',
            ]);

        $updateRes->assertStatus(200);
        $this->assertEquals('+923219998877', $updateRes->json('data.phone'));
    }

    /**
     * 9. Last Active Timestamp & VIP Tags Grounding
     */
    public function test_last_active_and_tags_reflect_truthful_data(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'VIP Customer',
            'phone' => '+923005556677',
            'last_active_at' => now()->subDay(),
        ]);

        for ($i = 1; $i <= 5; $i++) {
            RestaurantOrder::create([
                'business_id' => $this->business->id,
                'order_number' => "VIP-00{$i}",
                'customer_id' => $customer->id,
                'status' => 'completed',
                'payment_method' => 'cod',
                'subtotal' => 1200.00,
                'total' => 1200.00,
                'is_test' => false,
                'placed_at' => now(),
            ]);
        }

        $conv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        CustomerMetricsService::recalculate($customer);
        $customer->refresh();

        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/customers/{$customer->id}");

        $res->assertStatus(200);
        $this->assertTrue($res->json('data.isVip'));
        $this->assertContains('⭐ VIP Buyer', $res->json('data.tags'));
        $this->assertTrue($res->json('data.hasConversation'));
        $this->assertEquals($conv->id, $res->json('data.conversationId'));
    }

    /**
     * 10. Profile Update & Notes Update Endpoint
     */
    public function test_customer_update_endpoint_updates_profile_fields_and_notes(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Original Name',
            'phone' => '+923001112233',
            'delivery_address' => 'Old Address',
            'notes' => 'Old notes',
        ]);

        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/customers/{$customer->id}", [
                'name' => 'Updated Name',
                'delivery_address' => 'New Address 123',
                'delivery_area' => 'Clifton',
                'notes' => 'Prefers mild spices',
            ]);

        $res->assertStatus(200);
        $this->assertEquals('Updated Name', $res->json('data.name'));
        $this->assertEquals('New Address 123', $res->json('data.address'));
        $this->assertEquals('Clifton', $res->json('data.area'));
        $this->assertEquals('Prefers mild spices', $res->json('data.notes'));

        // Test dedicated notes endpoint
        $notesRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/customers/{$customer->id}/notes", [
                'notes' => 'Direct notes update',
            ]);

        $notesRes->assertStatus(200);
        $this->assertEquals('Direct notes update', $notesRes->json('data.notes'));
    }

    /**
     * 11. Canonical Phone Duplicate Prevention (422 Rejection on Variations)
     */
    public function test_canonical_phone_duplicate_prevention_rejects_variations_with_422(): void
    {
        // 1. Initial creation with local format
        $res1 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/customers', [
                'name' => 'Original Customer',
                'phone' => '0300 123 4567',
            ]);
        $res1->assertStatus(201);
        $this->assertEquals('+923001234567', $res1->json('data.phone'));

        // 2. Duplicate attempt with +92 prefix
        $res2 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/customers', [
                'name' => 'Duplicate 1',
                'phone' => '+923001234567',
            ]);
        $res2->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $res2->json('error.code'));
        $this->assertArrayHasKey('phone', $res2->json('error.details'));

        // 3. Duplicate attempt with 92 prefix without plus
        $res3 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/customers', [
                'name' => 'Duplicate 2',
                'phone' => '923001234567',
            ]);
        $res3->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $res3->json('error.code'));
        $this->assertArrayHasKey('phone', $res3->json('error.details'));

        // 4. Duplicate attempt with spaced format
        $res4 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/customers', [
                'name' => 'Duplicate 3',
                'phone' => '+92 300 1234567',
            ]);
        $res4->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $res4->json('error.code'));
        $this->assertArrayHasKey('phone', $res4->json('error.details'));
    }

    /**
     * 12. Cross-Business Same Canonical Phone Independence
     */
    public function test_different_businesses_can_independently_have_same_canonical_phone(): void
    {
        $biz2 = Business::create([
            'name' => 'Second Restaurant',
            'slug' => 'second-restaurant',
            'currency' => 'PKR',
        ]);
        BusinessMember::create([
            'business_id' => $biz2->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);

        $resBiz1 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/customers', [
                'name' => 'Patron at Biz 1',
                'phone' => '0300 999 8877',
            ]);
        $resBiz1->assertStatus(201);

        $resBiz2 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $biz2->id)
            ->postJson('/api/v1/customers', [
                'name' => 'Patron at Biz 2',
                'phone' => '+92 300 9998877',
            ]);
        $resBiz2->assertStatus(201);
        $this->assertEquals('+923009998877', $resBiz1->json('data.phone'));
        $this->assertEquals('+923009998877', $resBiz2->json('data.phone'));
    }

    /**
     * 13. Multiple NULL Phone Customers Allowed
     */
    public function test_multiple_null_phone_customers_allowed_in_same_business(): void
    {
        $cust1 = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Walk-in Guest 1',
            'phone' => null,
        ]);

        $cust2 = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Walk-in Guest 2',
            'phone' => null,
        ]);

        $cust3 = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Walk-in Guest 3',
            'phone' => null,
        ]);

        $this->assertNotNull($cust1->id);
        $this->assertNotNull($cust2->id);
        $this->assertNotNull($cust3->id);
        $this->assertEquals(3, Customer::where('business_id', $this->business->id)->whereNull('phone')->count());
    }

    /**
     * 14. Test Orders Excluded from Customer LTV and VIP
     */
    public function test_test_orders_excluded_from_customer_ltv_and_vip(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Patron with Test Orders',
            'phone' => '+923004443322',
        ]);

        // Real paid order (Rs 1500)
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'REAL-001',
            'customer_id' => $customer->id,
            'status' => 'completed',
            'payment_method' => 'cod',
            'subtotal' => 1500.00,
            'total' => 1500.00,
            'is_test' => false,
            'placed_at' => now(),
        ]);

        // Test paid order (Rs 50000)
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'TEST-ORD-999',
            'customer_id' => $customer->id,
            'status' => 'completed',
            'payment_method' => 'cod',
            'subtotal' => 50000.00,
            'total' => 50000.00,
            'is_test' => true,
            'placed_at' => now(),
        ]);

        CustomerMetricsService::recalculate($customer);
        $customer->refresh();

        $this->assertEquals(1, $customer->total_orders);
        $this->assertEquals(1500.00, (float) $customer->total_spend);
        $this->assertFalse((bool) $customer->is_vip);

        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/customers/{$customer->id}");

        $res->assertStatus(200);
        $this->assertEquals(1, $res->json('data.totalOrders'));
        $this->assertEquals(1500.00, $res->json('data.totalSpent'));
        $this->assertFalse($res->json('data.isVip'));
        $this->assertNotContains('⭐ VIP Buyer', $res->json('data.tags'));
    }

    /**
     * 15. N+1 Query Proof: Directory Query Count is Bounded
     */
    public function test_customer_directory_query_count_is_bounded_and_eliminates_n_plus_one(): void
    {
        // Seed 25 customers, each with orders and conversations
        for ($i = 1; $i <= 25; $i++) {
            $c = Customer::create([
                'business_id' => $this->business->id,
                'name' => "Patron {$i}",
                'phone' => '+92300'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
                'total_orders' => 2,
                'total_spend' => 3000.00,
                'last_active_at' => now(),
            ]);

            Conversation::create([
                'business_id' => $this->business->id,
                'customer_id' => $c->id,
                'channel' => 'whatsapp',
                'status' => 'open',
                'last_message_at' => now(),
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/customers?per_page=20');

        $res->assertStatus(200);
        $queries = DB::getQueryLog();
        $queryCount = count($queries);

        // Max expected bounded queries: Auth user, Business tenant check, Customers count, Customers page, Eager loaded conversations
        // Query count MUST NOT be >= 20 (which would indicate 1 + N order/customer loops)
        $this->assertLessThanOrEqual(10, $queryCount);
        $this->assertCount(20, $res->json('data'));
    }

    public function test_customer_directory_filters_list_and_segment_counts_by_date_range(): void
    {
        Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Current Month VIP',
            'phone' => '+923001119001',
            'total_orders' => 5,
            'total_spend' => 6000,
            'last_active_at' => now()->startOfMonth()->addHours(2),
            'is_test' => false,
        ]);

        Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Older Customer',
            'phone' => '+923001119002',
            'total_orders' => 2,
            'total_spend' => 1500,
            'last_active_at' => now()->subMonths(2),
            'is_test' => false,
        ]);

        $start = now()->startOfMonth()->toDateString();
        $end = now()->toDateString();

        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/customers?start_date={$start}&end_date={$end}");

        $res->assertStatus(200);
        $res->assertJsonCount(1, 'data');
        $this->assertSame('Current Month VIP', $res->json('data.0.name'));
        $this->assertSame(1, $res->json('meta.segment_counts.vip'));
        $this->assertSame(0, $res->json('meta.segment_counts.regulars'));
    }
}
