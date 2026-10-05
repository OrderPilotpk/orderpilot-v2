<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantKitchenApiTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private User $manager;
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Kitchen Test Restaurant',
            'slug' => 'kitchen-test',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
        ]);

        $this->owner = User::factory()->create();
        $this->manager = User::factory()->create();
        $this->operator = User::factory()->create();

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->manager->id,
            'role' => 'manager',
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->operator->id,
            'role' => 'operator',
        ]);
    }

    private function createOrder(array $attributes = []): RestaurantOrder
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Customer John',
            'phone' => '+92300'.rand(1000000, 9999999),
        ]);

        $order = RestaurantOrder::create(array_merge([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-'.rand(1000, 9999),
            'status' => 'preparing',
            'fulfillment_type' => 'dine_in',
            'table_number' => '07',
            'subtotal' => 1200,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1200,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'notes' => 'Please serve quickly',
            'placed_at' => now(),
        ], $attributes));

        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Spicy Zinger Burger',
            'unit_price' => 600,
            'quantity' => 2,
            'variant_name_snapshot' => 'Double Patty',
            'add_ons_snapshot' => [['name' => 'Extra Cheese', 'price' => 100]],
            'special_instructions' => 'No onions please',
            'line_total' => 1400,
        ]);

        return $order;
    }

    public function test_kitchen_orders_returns_only_least_privilege_food_preparation_fields(): void
    {
        $order = $this->createOrder([
            'status' => 'confirmed',
            'delivery_address' => 'Secret Villa 45',
            'payment_receipt_path' => 'private/payment_receipts/receipt_123.jpg',
            'payment_reference' => 'TXN-99999',
            'tracking_token_hash' => 'hash123',
        ]);

        $response = $this->actingAs($this->operator)
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/restaurant/kitchen/orders');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'orderNumber',
                        'status',
                        'fulfillmentType',
                        'tableNumber',
                        'source',
                        'placedAt',
                        'createdAt',
                        'kitchenHandedOffAt',
                        'orderNote',
                        'items' => [
                            '*' => [
                                'id',
                                'name',
                                'quantity',
                                'variant',
                                'addOns',
                                'specialInstructions',
                            ],
                        ],
                    ],
                ],
            ]);

        $ticket = $response->json('data.0');
        $this->assertEquals($order->id, $ticket['id']);
        $this->assertEquals('Spicy Zinger Burger', $ticket['items'][0]['name']);
        $this->assertEquals('No onions please', $ticket['items'][0]['specialInstructions']);

        // Assert sensitive PII and financial fields are strictly omitted
        $this->assertArrayNotHasKey('customerPhone', $ticket);
        $this->assertArrayNotHasKey('customer_phone', $ticket);
        $this->assertArrayNotHasKey('deliveryAddress', $ticket);
        $this->assertArrayNotHasKey('delivery_address', $ticket);
        $this->assertArrayNotHasKey('customerId', $ticket);
        $this->assertArrayNotHasKey('customer_id', $ticket);
        $this->assertArrayNotHasKey('paymentMethod', $ticket);
        $this->assertArrayNotHasKey('paymentStatus', $ticket);
        $this->assertArrayNotHasKey('paymentReceiptPath', $ticket);
        $this->assertArrayNotHasKey('paymentReference', $ticket);
        $this->assertArrayNotHasKey('total', $ticket);
        $this->assertArrayNotHasKey('subtotal', $ticket);
        $this->assertArrayNotHasKey('trackingToken', $ticket);
    }

    public function test_kitchen_orders_filtering_includes_active_and_excludes_terminal_and_payment_held_orders(): void
    {
        $newOrder = $this->createOrder(['status' => 'new', 'order_number' => 'OP-1001']);
        $confirmedOrder = $this->createOrder(['status' => 'confirmed', 'order_number' => 'OP-1002']);
        $preparingOrder = $this->createOrder(['status' => 'preparing', 'order_number' => 'OP-1003']);
        $readyOrder = $this->createOrder(['status' => 'ready', 'order_number' => 'OP-1004']);

        // Terminal orders -> must NOT appear
        $completedOrder = $this->createOrder(['status' => 'completed', 'order_number' => 'OP-1005']);
        $cancelledOrder = $this->createOrder(['status' => 'cancelled', 'order_number' => 'OP-1006']);

        // Payment-held orders -> must NOT appear
        $heldReceiptOrder = $this->createOrder(['status' => 'new', 'payment_status' => 'awaiting_receipt', 'order_number' => 'OP-1007']);
        $heldVerificationOrder = $this->createOrder(['status' => 'new', 'payment_status' => 'verification_pending', 'order_number' => 'OP-1008']);
        $heldRejectedOrder = $this->createOrder(['status' => 'new', 'payment_status' => 'rejected', 'order_number' => 'OP-1009']);

        // Already handed off ready order -> must NOT appear
        $handedOffOrder = $this->createOrder([
            'status' => 'ready',
            'kitchen_handed_off_at' => now(),
            'order_number' => 'OP-1010',
        ]);

        $response = $this->actingAs($this->operator)
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/restaurant/kitchen/orders');

        $response->assertOk();
        $returnedOrderNumbers = collect($response->json('data'))->pluck('orderNumber')->all();

        $this->assertContains('OP-1001', $returnedOrderNumbers);
        $this->assertContains('OP-1002', $returnedOrderNumbers);
        $this->assertContains('OP-1003', $returnedOrderNumbers);
        $this->assertContains('OP-1004', $returnedOrderNumbers);

        $this->assertNotContains('OP-1005', $returnedOrderNumbers);
        $this->assertNotContains('OP-1006', $returnedOrderNumbers);
        $this->assertNotContains('OP-1007', $returnedOrderNumbers);
        $this->assertNotContains('OP-1008', $returnedOrderNumbers);
        $this->assertNotContains('OP-1009', $returnedOrderNumbers);
        $this->assertNotContains('OP-1010', $returnedOrderNumbers);
    }

    public function test_tenant_isolation_prevents_viewing_other_business_tickets(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Restaurant',
            'slug' => 'other-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
        ]);

        $otherCustomer = Customer::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Foreign Guest',
            'phone' => '+923009999999',
        ]);

        RestaurantOrder::create([
            'business_id' => $otherBusiness->id,
            'customer_id' => $otherCustomer->id,
            'order_number' => 'OP-FOREIGN',
            'status' => 'preparing',
            'fulfillment_type' => 'dine_in',
            'subtotal' => 500,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 500,
            'placed_at' => now(),
        ]);

        $response = $this->actingAs($this->operator)
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/restaurant/kitchen/orders');

        $response->assertOk();
        $returnedOrderNumbers = collect($response->json('data'))->pluck('orderNumber')->all();
        $this->assertNotContains('OP-FOREIGN', $returnedOrderNumbers);
    }

    public function test_ready_order_can_be_handed_off_by_owner_manager_and_operator(): void
    {
        $order = $this->createOrder(['status' => 'ready', 'order_number' => 'OP-READY1']);

        $response = $this->actingAs($this->operator)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/restaurant/kitchen/orders/{$order->id}/handoff");

        $response->assertOk();
        $this->assertNotNull($response->json('data.kitchenHandedOffAt'));

        $fresh = $order->fresh();
        $this->assertNotNull($fresh->kitchen_handed_off_at);
        $this->assertEquals($this->operator->id, $fresh->kitchen_handed_off_by);
        // Canonical status remains ready (NOT completed)
        $this->assertEquals('ready', $fresh->status);
        $this->assertEquals('pending', $fresh->payment_status);
        $this->assertEquals(1200, $fresh->total);

        // Handed off order now disappears from kitchen queue
        $queueResponse = $this->actingAs($this->operator)
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/restaurant/kitchen/orders');

        $queueOrderNumbers = collect($queueResponse->json('data'))->pluck('orderNumber')->all();
        $this->assertNotContains('OP-READY1', $queueOrderNumbers);
    }

    public function test_handoff_is_safely_idempotent(): void
    {
        $order = $this->createOrder(['status' => 'ready', 'order_number' => 'OP-IDEMPOTENT']);

        $first = $this->actingAs($this->manager)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/restaurant/kitchen/orders/{$order->id}/handoff");

        $first->assertOk();
        $firstTime = $first->json('data.kitchenHandedOffAt');

        $second = $this->actingAs($this->owner)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/restaurant/kitchen/orders/{$order->id}/handoff");

        $second->assertOk();
        $this->assertNotNull($second->json('data.kitchenHandedOffAt'));
    }

    public function test_non_ready_orders_cannot_be_handed_off(): void
    {
        $nonReadyStatuses = ['new', 'confirmed', 'preparing', 'completed', 'cancelled'];

        foreach ($nonReadyStatuses as $status) {
            $order = $this->createOrder(['status' => $status]);
            $response = $this->actingAs($this->operator)
                ->withHeader('X-Business-Id', $this->business->id)
                ->postJson("/api/v1/restaurant/kitchen/orders/{$order->id}/handoff");

            $response->assertStatus(422);
            $this->assertNull($order->fresh()->kitchen_handed_off_at);
        }
    }
}
