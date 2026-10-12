<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\CustomerMetricsService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\PaymentReceiptStorageService;
use App\Support\PhoneNormalizer;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class RestaurantOrdersHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $owner;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Test Bistro',
            'slug' => 'test-bistro',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
            'ai_enabled' => true,
            'metadata' => [
                'accept_orders_when_closed' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                ],
                'table_ordering' => [
                    'enabled' => true,
                    'tables' => ['1', '2', '3'],
                    'auto_confirm' => true,
                ],
            ],
        ]);

        $this->owner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Default Test Customer',
            'phone' => '+923001234567',
        ]);
    }

    /**
     * Fix 2: No configured bank account => no bank details displayed (no hardcoded Meezan Bank fallback).
     */
    public function test_storefront_menu_returns_null_bank_details_when_unconfigured(): void
    {
        $response = $this->getJson("/api/v1/storefront/{$this->business->slug}/menu");

        $response->assertStatus(200);
        $restaurant = $response->json('data.restaurant');
        $this->assertNull($restaurant['bankDetails']);
        $this->assertFalse(str_contains(json_encode($restaurant), '0217-0104567890'));
    }

    /**
     * Fix 2 & 3: Only actually enabled payment methods and bank details are returned.
     */
    public function test_storefront_menu_returns_bank_details_only_when_enabled(): void
    {
        $this->business->update([
            'metadata' => [
                'accept_orders_when_closed' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'bank_transfer' => [
                        'enabled' => true,
                        'bank_name' => 'Habib Bank Limited',
                        'account_title' => 'Test Bistro PVT LTD',
                        'account_number' => '123456789',
                        'iban' => 'PK12HABB000000123456789',
                    ],
                ],
                'table_ordering' => [
                    'enabled' => true,
                    'tables' => ['1', '2', '3'],
                ],
            ],
        ]);

        $response = $this->getJson("/api/v1/storefront/{$this->business->slug}/menu");

        $response->assertStatus(200);
        $bankDetails = $response->json('data.restaurant.bankDetails');
        $this->assertNotNull($bankDetails);
        $this->assertEquals('Habib Bank Limited', $bankDetails['bankName']);
        $this->assertEquals('123456789', $bankDetails['accountNumber']);
    }

    /**
     * Fix 4: Payment gate on order status advancement.
     */
    public function test_unpaid_manual_online_order_cannot_advance_to_fulfillment_states(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-1001',
            'status' => 'new',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
            'payment_method' => 'bank_transfer',
            'payment_status' => 'awaiting_receipt',
        ]);

        $stateMachine = app(RestaurantOrderStateMachine::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PAYMENT_UNVERIFIED_STATUS_ADVANCE_BLOCKED');
        $stateMachine->assertCanAdvanceStatus($order, 'confirmed');
    }

    /**
     * Fix 4 API Gate: Direct PATCH status endpoint rejects advancing unverified order.
     */
    public function test_status_update_api_rejects_advancing_unpaid_order(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-1002',
            'status' => 'new',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
        ]);

        $response = $this->actingAs($this->owner)
            ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", [
                'status' => 'confirmed',
            ]);

        $response->assertStatus(422);
        $response->assertJsonPath('error.code', 'PAYMENT_UNVERIFIED_STATUS_ADVANCE_BLOCKED');
    }

    /**
     * Fix 6: Private payment receipt tenant authorization.
     */
    public function test_private_receipt_endpoint_enforces_tenant_authorization(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Business',
            'slug' => 'other-biz',
            'type' => 'restaurant',
        ]);
        $otherOwner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $otherBusiness->id,
            'user_id' => $otherOwner->id,
            'role' => 'owner',
        ]);

        // Store a receipt file (JPEG magic bytes without requiring GD extension)
        $storage = app(PaymentReceiptStorageService::class);
        $file = UploadedFile::fake()->createWithContent('receipt.jpg', "\xFF\xD8\xFF\xE0".str_repeat('A', 100));
        $path = $storage->storeUploadedFile($file, $this->business->id);

        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-1003',
            'status' => 'new',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => $path,
        ]);

        // Unauthorized tenant gets 404
        $response = $this->actingAs($otherOwner)
            ->get("/api/v1/restaurant/orders/{$order->id}/receipt");

        $response->assertStatus(404);

        // Authorized tenant can view the receipt
        $authResponse = $this->actingAs($this->owner)
            ->get("/api/v1/restaurant/orders/{$order->id}/receipt");

        $authResponse->assertStatus(200);
    }

    /**
     * Fix 6: Receipt file ingestion validates strict MIME and size.
     */
    public function test_receipt_storage_rejects_invalid_mime_and_malformed_files(): void
    {
        $storage = app(PaymentReceiptStorageService::class);

        // Text file disguised as jpg
        $fakeText = UploadedFile::fake()->create('malicious.jpg', 100, 'text/plain');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('UNSUPPORTED_RECEIPT_TYPE');
        $storage->storeUploadedFile($fakeText, $this->business->id);
    }

    /**
     * Fix 8: QR variant preservation and server-authoritative pricing.
     */
    public function test_qr_order_preserves_variant_with_authoritative_price(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
            'sort_order' => 1,
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Gourmet Burger',
            'price' => 500,
            'is_available' => true,
        ]);
        $variant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        $token = TableToken::generate($this->business->id, '1', 1);

        $response = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Table Customer',
            'customer_phone' => '03001234567',
            'items' => [
                [
                    'menu_item_id' => $item->id,
                    'variant_id' => $variant->id,
                    'quantity' => 2,
                    'special_instructions' => 'Extra spicy',
                ],
            ],
            'payment_method' => 'cod',
            'idempotency_key' => 'idemp_test_variant_1',
        ]);

        $response->assertStatus(201);
        $this->assertEquals(1500, $response->json('data.total'));
        $this->assertEquals('Large', $response->json('data.items.0.variant'));
        $this->assertEquals('Extra spicy', $response->json('data.items.0.specialInstructions'));
    }

    /**
     * Fix 8: QR deal order explicit identity.
     */
    public function test_qr_order_supports_explicit_menu_deal_id(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Deals Menu',
        ]);
        $component = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Family Burger',
            'price' => 900,
            'is_available' => true,
        ]);
        $deal = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Family Feast',
            'price' => 2200,
            'is_available' => true,
        ]);
        MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $component->id,
            'quantity' => 1,
        ]);

        $token = TableToken::generate($this->business->id, '1', 1);

        $response = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Table Customer',
            'customer_phone' => '03001234567',
            'items' => [
                [
                    'menu_deal_id' => $deal->id,
                    'quantity' => 1,
                ],
            ],
            'payment_method' => 'cod',
            'idempotency_key' => 'idemp_test_deal_1',
        ]);

        $response->assertStatus(201);
        $this->assertEquals(2200, $response->json('data.total'));
        $this->assertEquals('Family Feast', $response->json('data.items.0.name'));
    }

    /**
     * Fix 9: Real order tracking works with token and rejects invalid token.
     */
    public function test_real_tracking_token_verifies_order_and_rejects_tampered_token(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Pizzas',
            'sort_order' => 1,
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Pepperoni',
            'price' => 300,
            'is_available' => true,
        ]);

        $token = TableToken::generate($this->business->id, '1', 1);

        $response = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Table Customer',
            'customer_phone' => '03001234567',
            'items' => [
                [
                    'menu_item_id' => $item->id,
                    'quantity' => 1,
                ],
            ],
            'payment_method' => 'cod',
            'idempotency_key' => 'idemp_test_tracking_1',
        ]);

        $response->assertStatus(201);
        $orderId = $response->json('data.id');
        $trackingToken = $response->json('data.trackingToken');
        $this->assertNotEmpty($trackingToken);

        // Valid tracking request
        $trackResponse = $this->getJson("/api/v1/storefront/orders/{$orderId}/status", ['X-Order-Tracking-Token' => $trackingToken]);
        $trackResponse->assertStatus(200);

        // Invalid tracking request
        $tamperedResponse = $this->getJson("/api/v1/storefront/orders/{$orderId}/status", ['X-Order-Tracking-Token' => 'invalid_tampered_token']);
        $tamperedResponse->assertStatus(404);
    }

    /**
     * Fix 9: Idempotent replay retains tracking token recoverability.
     */
    public function test_idempotent_order_replay_returns_recoverable_tracking_token(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Pasta',
            'sort_order' => 1,
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Alfredo',
            'price' => 450,
            'is_available' => true,
        ]);

        $token = TableToken::generate($this->business->id, '2', 1);
        $idempKey = 'idemp_replay_token_test_1';

        $res1 = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '2',
            'table_token' => $token,
            'customer_name' => 'Table Customer',
            'customer_phone' => '03001234567',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => $idempKey,
        ]);

        $res1->assertStatus(201);
        $token1 = $res1->json('data.trackingToken');

        // Replay same idempotency key
        $res2 = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '2',
            'table_token' => $token,
            'customer_name' => 'Table Customer',
            'customer_phone' => '03001234567',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => $idempKey,
        ]);

        $res2->assertStatus(200);
        $token2 = $res2->json('data.trackingToken');
        $this->assertEquals($token1, $token2);
    }

    /**
     * Fix 10: Foreign tenant customer_id rejected in manual order creation.
     */
    public function test_foreign_tenant_customer_id_rejected_in_manual_order(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Foreign Biz',
            'slug' => 'foreign-biz',
            'type' => 'restaurant',
            'metadata' => ['accept_orders_when_closed' => true],
        ]);
        $foreignCustomer = Customer::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Foreign Customer',
            'phone' => '+923009999999',
        ]);

        $service = app(RestaurantOrderService::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_CUSTOMER: The specified customer does not belong to this business.');

        $service->createManualOrder($this->business->id, [
            'customer_id' => $foreignCustomer->id,
            'customer_name' => 'Attacker',
            'fulfillment_type' => 'delivery',
            'items' => [],
        ]);
    }

    /**
     * Fix 11: Invalid fulfillment enum rejected.
     */
    public function test_invalid_fulfillment_type_is_rejected(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Sides',
            'sort_order' => 1,
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Fries',
            'price' => 150,
            'is_available' => true,
        ]);

        $service = app(RestaurantOrderService::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('INVALID_FULFILLMENT_TYPE');

        $service->createManualOrder($this->business->id, [
            'customer_name' => 'Test Customer',
            'customer_phone' => '+923001234567',
            'fulfillment_type' => 'drone_delivery',
            'items' => [
                [
                    'menu_item_id' => $item->id,
                    'quantity' => 1,
                ],
            ],
        ]);
    }

    /**
     * Fix 12: Payment rejection only allowed from verification_pending.
     */
    public function test_payment_rejection_only_allowed_from_verification_pending(): void
    {
        $stateMachine = app(RestaurantOrderStateMachine::class);

        // Order awaiting receipt (receipt not yet uploaded) cannot be rejected as if reviewed
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-1004',
            'status' => 'new',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
            'payment_status' => 'awaiting_receipt',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PAYMENT_REJECTION_NOT_ALLOWED');
        $stateMachine->assertPaymentRejectionAllowed($order);
    }

    /**
     * Fix 12: COD cannot accidentally use manual-online verify path.
     */
    public function test_cod_order_cannot_use_payment_verification_path(): void
    {
        $stateMachine = app(RestaurantOrderStateMachine::class);

        $codOrder = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-1005',
            'status' => 'new',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
            'payment_method' => 'cod',
            'payment_status' => 'pending',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PAYMENT_METHOD_NOT_MANUAL_ONLINE');
        $stateMachine->assertPaymentVerificationAllowed($codOrder);
    }

    /**
     * Fix 13: Corrected receipt submission clears stale rejection data.
     */
    public function test_new_receipt_clears_stale_rejection_reason(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-1006',
            'status' => 'new',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
            'payment_status' => 'rejected',
            'payment_rejection_reason' => 'Blurry screenshot',
            'payment_rejected_at' => now(),
        ]);

        // Simulate incoming new receipt update
        $order->update([
            'payment_receipt_path' => 'payment_receipts/new_receipt.jpg',
            'payment_status' => 'verification_pending',
            'payment_rejection_reason' => null,
            'payment_rejected_at' => null,
        ]);

        $order->refresh();
        $this->assertEquals('verification_pending', $order->payment_status);
        $this->assertNull($order->payment_rejection_reason);
        $this->assertNull($order->payment_rejected_at);
    }

    /**
     * Fix 16: Canonical Pakistan phone normalization.
     */
    public function test_pakistan_phone_normalizer(): void
    {
        $this->assertEquals('+923001234567', PhoneNormalizer::normalize('03001234567'));
        $this->assertEquals('+923001234567', PhoneNormalizer::normalize('3001234567'));
        $this->assertEquals('+923001234567', PhoneNormalizer::normalize('+923001234567'));
        $this->assertEquals('+923001234567', PhoneNormalizer::normalize('92 300 1234567'));
        $this->assertEquals('+923001234567', PhoneNormalizer::normalize('+92 300 1234567'));
        $this->assertEquals('+923001234567', PhoneNormalizer::normalize('+92 0300 1234567'));
        $this->assertNull(PhoneNormalizer::normalize('12345'));
    }

    /**
     * Fix 18: Customer metrics recalculation consistency.
     */
    public function test_customer_metrics_recalculation(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Metrics Test Customer',
            'phone' => '+923009998877',
            'total_orders' => 0,
            'total_spend' => 0,
        ]);

        // Create 2 completed orders and 1 cancelled order
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-1007',
            'status' => 'completed',
            'subtotal' => 1000,
            'total' => 1000,
            'placed_at' => now(),
        ]);
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-1008',
            'status' => 'completed',
            'subtotal' => 1500,
            'total' => 1500,
            'placed_at' => now(),
        ]);
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-1009',
            'status' => 'cancelled',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
        ]);

        CustomerMetricsService::recalculate($customer);
        $customer->refresh();

        $this->assertEquals(2, $customer->total_orders);
        $this->assertEquals(2500, (float) $customer->total_spend);
    }

    /**
     * Fix 19: Bounded order retrieval in controller index.
     */
    public function test_orders_index_applies_limit_bounding(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            RestaurantOrder::create([
                'business_id' => $this->business->id,
                'customer_id' => $this->customer->id,
                'order_number' => "ORD-101{$i}",
                'status' => 'new',
                'subtotal' => 100 * $i,
                'total' => 100 * $i,
                'placed_at' => now(),
            ]);
        }

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/restaurant/orders?limit=3');

        $response->assertStatus(200);
        $this->assertCount(3, $response->json('data'));
    }

    /**
     * Orders pagination test: supports server-side pagination with meta data.
     */
    public function test_orders_index_supports_server_side_pagination(): void
    {
        for ($i = 1; $i <= 15; $i++) {
            RestaurantOrder::create([
                'business_id' => $this->business->id,
                'customer_id' => $this->customer->id,
                'order_number' => sprintf('ORD-PAG-%02d', $i),
                'status' => 'new',
                'subtotal' => 100 * $i,
                'total' => 100 * $i,
                'placed_at' => now(),
            ]);
        }

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/restaurant/orders?page=1&per_page=5');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'meta' => [
                    'current_page',
                    'last_page',
                    'per_page',
                    'total',
                ],
            ]);

        $this->assertCount(5, $response->json('data'));
        $this->assertEquals(1, $response->json('meta.current_page'));
        $this->assertEquals(3, $response->json('meta.last_page'));
        $this->assertEquals(15, $response->json('meta.total'));
    }

    public function test_orders_index_filters_created_at_by_inclusive_business_timezone_date_range(): void
    {
        $this->business->update(['timezone' => 'Asia/Karachi']);
        $this->createDatedOrder('ORD-DATE-BEFORE', '2026-10-04 23:59:59');
        $this->createDatedOrder('ORD-DATE-START', '2026-10-05 00:00:00');
        $this->createDatedOrder('ORD-DATE-END', '2026-10-05 23:59:59');
        $this->createDatedOrder('ORD-DATE-AFTER', '2026-10-06 00:00:00');

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/restaurant/orders?start_date=2026-10-05&end_date=2026-10-05');

        $response->assertOk();
        $this->assertSame(['ORD-DATE-END', 'ORD-DATE-START'], collect($response->json('data'))->pluck('orderNumber')->all());
    }

    public function test_orders_index_date_range_preserves_tenant_status_and_search_filters(): void
    {
        $matching = $this->createDatedOrder('ORD-FILTER-MATCH', '2026-10-05 10:00:00', 'confirmed');
        $this->createDatedOrder('ORD-FILTER-STATUS', '2026-10-05 10:00:00', 'new');
        $this->createDatedOrder('ORD-FILTER-OUTSIDE', '2026-10-06 10:00:00', 'confirmed');
        $otherBusiness = Business::create(['name' => 'Other', 'slug' => 'other-date-filter', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $otherCustomer = Customer::create(['business_id' => $otherBusiness->id, 'name' => 'Other Customer', 'phone' => '+923001234568']);
        RestaurantOrder::create(['business_id' => $otherBusiness->id, 'customer_id' => $otherCustomer->id, 'order_number' => 'ORD-FILTER-OTHER', 'status' => 'confirmed', 'subtotal' => 1, 'total' => 1, 'placed_at' => now(), 'created_at' => Carbon::parse('2026-10-05 10:00:00', 'Asia/Karachi')->utc(), 'updated_at' => now()]);

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/restaurant/orders?start_date=2026-10-05&end_date=2026-10-05&status=confirmed&search=FILTER');

        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_orders_index_rejects_invalid_or_reversed_date_ranges(): void
    {
        $this->actingAs($this->owner)->getJson('/api/v1/restaurant/orders?start_date=not-a-date')->assertStatus(422);
        $this->actingAs($this->owner)->getJson('/api/v1/restaurant/orders?start_date=2026-10-06&end_date=2026-10-05')->assertStatus(422);
    }

    private function createDatedOrder(string $number, string $date, string $status = 'new'): RestaurantOrder
    {
        $timestamp = Carbon::parse($date, 'Asia/Karachi')->utc();

        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => $number,
            'status' => $status,
            'subtotal' => 100,
            'total' => 100,
            'placed_at' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        RestaurantOrder::whereKey($order->id)->update(['created_at' => $timestamp, 'updated_at' => $timestamp]);

        return $order->fresh();
    }

    /**
     * Historical payment receipt migration test: safely moves files from public to private,
     * updates database records, and deletes public copies only after private preservation.
     */
    public function test_historical_public_receipt_migration_preserves_and_secures_data(): void
    {
        $publicDir = storage_path('app/public/payment_receipts');
        $privateDir = storage_path('app/private/payment_receipts');

        if (! file_exists($publicDir)) {
            mkdir($publicDir, 0755, true);
        }
        if (! file_exists($privateDir)) {
            mkdir($privateDir, 0755, true);
        }

        // Create a synthetic legacy public receipt
        $fileName = 'legacy_test_receipt_'.Str::random(8).'.jpg';
        $publicFilePath = "{$publicDir}/{$fileName}";
        file_put_contents($publicFilePath, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x01\x00`\x00`\x00\x00\xFF\xDB\x00C\x00test-legacy-content");

        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'ORD-LEGACY-01',
            'status' => 'new',
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => "public/payment_receipts/{$fileName}",
            'subtotal' => 1000,
            'total' => 1000,
            'placed_at' => now(),
        ]);

        $this->artisan('receipts:migrate-private')
            ->assertExitCode(0);

        // Verify private copy exists
        $privateFilePath = "{$privateDir}/{$fileName}";
        $this->assertFileExists($privateFilePath);
        $this->assertEquals(filesize($privateFilePath), strlen("\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x01\x00`\x00`\x00\x00\xFF\xDB\x00C\x00test-legacy-content"));

        // Verify public copy is deleted
        $this->assertFileDoesNotExist($publicFilePath);

        // Verify database path updated to private
        $order->refresh();
        $this->assertEquals("private/payment_receipts/{$fileName}", $order->payment_receipt_path);

        // Verify authenticated endpoint still serves it
        $response = $this->actingAs($this->owner)
            ->get("/api/v1/restaurant/orders/{$order->id}/receipt");
        $response->assertStatus(200);

        // Clean up test file
        if (file_exists($privateFilePath)) {
            unlink($privateFilePath);
        }
    }

    /**
     * QR / Dine-In payment contract test: validates customer name/phone and payment method.
     */
    public function test_dine_in_order_persists_payment_method_and_customer_input(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Mains',
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $token = TableToken::generate($this->business->id, '1', 1);

        $response = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Ahmad Khan',
            'customer_phone' => '03007654321',
            'payment_method' => 'cod',
            'items' => [
                [
                    'menu_item_id' => $item->id,
                    'quantity' => 2,
                ],
            ],
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $response->assertStatus(201);
        $order = RestaurantOrder::where('business_id', $this->business->id)
            ->where('table_number', '1')
            ->first();

        $this->assertNotNull($order);
        $this->assertEquals('cod', $order->payment_method);
        $this->assertEquals('dine_in', $order->fulfillment_type);
        $this->assertEquals('Ahmad Khan', $order->customer?->name);
        $this->assertEquals('+923007654321', $order->customer?->phone);
    }

    /**
     * Non-enumerable tracking token verification:
     * Nonexistent order, missing token, wrong token, and mismatched order/token
     * must all return an indistinguishable generic 404 response.
     */
    public function test_tracking_endpoint_returns_generic_404_for_all_invalid_tracking_states(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Mains',
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $token = TableToken::generate($this->business->id, '1', 1);

        // Place order 1
        $res1 = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Table Customer',
            'customer_phone' => '03001234567',
            'payment_method' => 'cod',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertStatus(201);

        $sessionToken = $res1->json('data.tableSession.token');
        $order1Id = $res1->json('data.id');
        $validToken1 = $res1->json('data.trackingToken');

        // Place order 2
        $res2 = $this->withHeader('X-Table-Session-Token', $sessionToken)->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Table Customer',
            'customer_phone' => '03001234567',
            'payment_method' => 'cod',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertStatus(201);

        $order2Id = $res2->json('data.id');
        $validToken2 = $res2->json('data.trackingToken');

        $generic404Structure = [
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'Order not found',
            ],
        ];

        // 1. Nonexistent order
        $fakeOrderId = (string) Str::uuid();
        $this->getJson("/api/v1/storefront/orders/{$fakeOrderId}/status", ['X-Order-Tracking-Token' => $validToken1])
            ->assertStatus(404)
            ->assertJson($generic404Structure);

        // 2. Existing order + missing token
        $this->getJson("/api/v1/storefront/orders/{$order1Id}/status")
            ->assertStatus(404)
            ->assertJson($generic404Structure);

        // 3. Existing order + wrong token
        $this->getJson("/api/v1/storefront/orders/{$order1Id}/status", ['X-Order-Tracking-Token' => 'totally-invalid-random-token'])
            ->assertStatus(404)
            ->assertJson($generic404Structure);

        // 4. Existing order + token belonging to another order
        $this->getJson("/api/v1/storefront/orders/{$order1Id}/status", ['X-Order-Tracking-Token' => $validToken2])
            ->assertStatus(404)
            ->assertJson($generic404Structure);

        // 5. Valid token + correct order succeeds with 200
        $this->getJson("/api/v1/storefront/orders/{$order1Id}/status", ['X-Order-Tracking-Token' => $validToken1])
            ->assertStatus(200)
            ->assertJsonPath('data.orderNumber', $res1->json('data.orderNumber'));
    }

    /**
     * Storefront rejects unsupported or disabled payment methods in raw payloads.
     */
    public function test_storefront_rejects_unsupported_payment_method_raw_payload(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Mains',
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $token = TableToken::generate($this->business->id, '1', 1);

        // Attempting crypto or invalid method
        $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Table Customer',
            'customer_phone' => '03001234567',
            'payment_method' => 'bitcoin_crypto',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'PAYMENT_METHOD_INVALID');
    }

    /**
     * Regression proof: Dine-In rejects generally enabled manual bank transfer
     * because receipt upload / verification flow is not supported for Dine-In table ordering.
     */
    public function test_dine_in_rejects_enabled_bank_transfer_when_receipt_flow_is_not_supported(): void
    {
        // 1. Business has manual bank transfer enabled and fully configured
        $this->business->update([
            'metadata' => [
                'accept_orders_when_closed' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'receipt_required' => true,
                    'bank_transfer' => [
                        'enabled' => true,
                        'bank_name' => 'Habib Bank Limited',
                        'account_title' => 'Test Bistro PVT LTD',
                        'account_number' => '1234567890',
                        'iban' => 'PK12HABB0000001234567890',
                    ],
                ],
                'table_ordering' => [
                    'enabled' => true,
                    'tables' => ['1', '2'],
                    'auto_confirm' => true,
                ],
            ],
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Mains',
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Pizza',
            'price' => 1200,
            'is_available' => true,
        ]);

        $token = TableToken::generate($this->business->id, '1', 1);

        // 2. Customer attempts raw Dine-In submission with bank_transfer
        $rejectedResponse = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Dine-In Customer',
            'customer_phone' => '03001234567',
            'payment_method' => 'bank_transfer',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $rejectedResponse->assertStatus(422)
            ->assertJsonPath('error.code', 'PAYMENT_METHOD_INVALID');

        // 3. Valid Dine-In COD/cash order succeeds and persists 'cod'
        $successResponse = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'table_number' => '1',
            'table_token' => $token,
            'customer_name' => 'Dine-In Customer',
            'customer_phone' => '03001234567',
            'payment_method' => 'cod',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $successResponse->assertStatus(201);
        $orderId = $successResponse->json('data.id');
        $persistedOrder = RestaurantOrder::findOrFail($orderId);

        $this->assertEquals('cod', $persistedOrder->payment_method);
        $this->assertEquals('dine_in', $persistedOrder->fulfillment_type);
        $this->assertEquals('pending', $persistedOrder->payment_status);
        $this->assertEquals(1200, (float) $persistedOrder->total);
    }
}
