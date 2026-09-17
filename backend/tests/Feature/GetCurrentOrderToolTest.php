<?php

namespace Tests\Feature;

use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\GetCurrentOrderTool;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GetCurrentOrderToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_current_order_returns_exact_db_truth_for_confirmed_paid_order(): void
    {
        $business = Business::create([
            'name' => 'Burger House Test',
            'slug' => 'burger-house-test',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Customer',
            'phone' => '+923009876543',
            'address' => 'House 12, Latifabad Unit 7',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conversation->id,
            'order_number' => 'OP-0018',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'total' => 3370.00,
            'subtotal' => 3250.00,
            'delivery_fee' => 120.00,
            'payment_method' => 'easypaisa',
            'delivery_address' => 'House 12, Latifabad Unit 7',
            'payment_receipt_path' => 'receipts/test_receipt.jpg',
            'placed_at' => now(),
        ]);

        /** @var AiToolRegistry $registry */
        $registry = app(AiToolRegistry::class);

        // Execute tool via registry
        $context = [
            'business_id' => (string) $business->id,
            'conversation_id' => (string) $conversation->id,
            'customer_id' => (string) $customer->id,
        ];

        $result = $registry->execute('Get_Current_Order', [], $context);

        // Assert exact authoritative DB facts
        $this->assertTrue($result['found']);
        $this->assertEquals('OP-0018', $result['order_number']);
        $this->assertEquals('confirmed', $result['status']);
        $this->assertEquals('paid', $result['payment_status']);
        $this->assertEquals(3370.00, $result['total']);
        $this->assertEquals('easypaisa', $result['payment_method']);
        $this->assertEquals('House 12, Latifabad Unit 7', $result['delivery_address']);
        $this->assertTrue($result['has_payment_receipt']);

        // Assert zero mutation
        $this->assertDatabaseHas('restaurant_orders', [
            'id' => $order->id,
            'order_number' => 'OP-0018',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'total' => 3370.00,
            'payment_method' => 'easypaisa',
        ]);
    }

    public function test_get_current_order_returns_structured_not_found_when_no_order_exists(): void
    {
        $business = Business::create([
            'name' => 'Burger House Test 2',
            'slug' => 'burger-house-test-2',
            'type' => 'restaurant',
            'phone' => '+923001234568',
            'currency' => 'PKR',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Empty Customer',
            'phone' => '+923001112233',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        $tool = new GetCurrentOrderTool();
        $result = $tool->execute([], [
            'business_id' => (string) $business->id,
            'conversation_id' => (string) $conversation->id,
        ]);

        $this->assertFalse($result['found']);
        $this->assertEquals('No current order found.', $result['message']);
    }
}
