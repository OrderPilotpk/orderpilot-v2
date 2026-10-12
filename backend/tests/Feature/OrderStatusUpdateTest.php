<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OrderStatusUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_updating_order_status_updates_customer_stats_and_notifies_whatsapp(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Order Test Cafe',
            'slug' => 'order-test-cafe',
            'type' => 'restaurant',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Wajid Khan',
            'phone' => '+923111960100',
            'total_orders' => 0,
            'total_spend' => 0,
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923111960100@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conversation->id,
            'order_number' => 'OP-9999',
            'status' => 'new',
            'fulfillment_type' => 'delivery',
            'subtotal' => 3000,
            'delivery_fee' => 100,
            'discount' => 0,
            'total' => 3100,
            'payment_method' => 'cod',
            'placed_at' => now(),
        ]);

        $token = $user->createToken('test')->plainTextToken;

        foreach (['confirmed', 'preparing', 'ready', 'completed'] as $status) {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->withHeader('X-Business-Id', $business->id)
                ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", ['status' => $status])
                ->assertStatus(200)
                ->assertJsonPath('data.status', $status);
        }

        // 1. Verify Customer Model stats updated
        $customer->refresh();
        $this->assertEquals(1, $customer->total_orders);
        $this->assertEquals(3100, $customer->total_spend);
        $this->assertNotNull($customer->last_active_at);

        // 2. Verify WhatsApp notification message logged in messages table
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
        ]);
        $this->assertTrue($conversation->messages()->where('content', 'like', '%dispatch ke liye wait%')->exists());

        // 3. Verify SendWhatsAppMessage job dispatched
        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    public function test_ready_notification_is_fulfillment_specific_without_claiming_handoff(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $business = Business::create(['name' => 'Ready Semantics Cafe', 'slug' => 'ready-semantics-cafe', 'type' => 'restaurant']);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Ready Customer', 'phone' => '+923111960101']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'remote_jid' => '923111960101@s.whatsapp.net', 'channel' => 'whatsapp', 'status' => 'active', 'handling_mode' => 'ai']);

        foreach ([
            ['fulfillment_type' => 'pickup', 'needle' => 'pickup ke liye tayyar'],
            ['fulfillment_type' => 'dine_in', 'table_number' => '5', 'needle' => 'service ke liye tayyar'],
        ] as $index => $attributes) {
            $order = RestaurantOrder::create(array_merge([
                'business_id' => $business->id, 'customer_id' => $customer->id, 'conversation_id' => $conversation->id,
                'order_number' => 'OP-READY-'.$index, 'status' => 'new', 'subtotal' => 300, 'delivery_fee' => 0,
                'discount' => 0, 'total' => 300, 'payment_method' => 'cod', 'placed_at' => now(),
            ], $attributes));
            foreach (['confirmed', 'preparing', 'ready'] as $status) {
                $this->actingAs($user)->withHeader('X-Business-Id', $business->id)
                    ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", ['status' => $status])->assertOk();
            }
            $this->assertTrue($conversation->messages()->where('content', 'like', '%'.$attributes['needle'].'%')->exists());
            $this->assertFalse($conversation->messages()->where('content', 'like', '%rider ke hawale%')->exists());
            $this->assertFalse($conversation->messages()->where('content', 'like', '%serve kiya ja raha%')->exists());
        }
    }
}
