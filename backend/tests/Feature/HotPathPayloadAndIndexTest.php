<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderStatusEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Wave 2 performance fixes: the polled orders list carries no status history (QA-PERF-2), the legacy conversations list is
 * bounded (QA-PERF-10), and the hot foreign keys are indexed (QA-PERF-3).
 */
class HotPathPayloadAndIndexTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $owner;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create(['name' => 'Hot Path Grill', 'slug' => 'hot-path-grill', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
        $this->customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Sana', 'phone' => '+923001112233']);
    }

    private function orderWithHistory(string $number, string $status = 'confirmed'): RestaurantOrder
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id, 'customer_id' => $this->customer->id, 'order_number' => $number,
            'status' => $status, 'subtotal' => 500, 'total' => 500, 'placed_at' => now(),
        ]);
        foreach ([['new', 'created'], [$status, 'confirm']] as [$to, $action]) {
            RestaurantOrderStatusEvent::create([
                'business_id' => $this->business->id, 'order_id' => $order->id, 'from_status' => null, 'to_status' => $to,
                'action' => $action, 'actor_type' => 'system', 'created_at' => now(),
            ]);
        }

        return $order;
    }

    public function test_every_shape_of_the_orders_list_leaves_out_the_status_history(): void
    {
        $this->orderWithHistory('HP-1');
        $this->orderWithHistory('HP-2', 'completed');

        foreach ([
            '/api/v1/restaurant/orders',
            '/api/v1/restaurant/orders?limit=100&include_active=1',
            '/api/v1/restaurant/orders?limit=20&include_active=1',
            '/api/v1/restaurant/orders?page=1&per_page=25',
            '/api/v1/restaurant/orders?status=active',
        ] as $url) {
            $rows = $this->actingAs($this->owner)->getJson($url)->assertOk()->json('data');
            $this->assertNotEmpty($rows, $url);
            foreach ($rows as $row) {
                $this->assertArrayNotHasKey('statusEvents', $row, $url);
                $this->assertArrayHasKey('items', $row, $url);
                $this->assertArrayHasKey('updatedAt', $row, $url);
            }
        }
    }

    public function test_the_single_order_still_carries_its_status_history_for_the_drawer(): void
    {
        $order = $this->orderWithHistory('HP-3');

        $events = $this->actingAs($this->owner)->getJson("/api/v1/restaurant/orders/{$order->id}")->assertOk()->json('data.statusEvents');

        $this->assertCount(2, $events);
        $this->assertEqualsCanonicalizing(['created', 'confirm'], array_column($events, 'action'));
    }

    public function test_the_conversations_list_without_parameters_is_capped_at_fifty(): void
    {
        for ($i = 0; $i < 53; $i++) {
            $customer = Customer::create(['business_id' => $this->business->id, 'name' => "Guest {$i}", 'phone' => sprintf('+92300%07d', $i)]);
            $conversation = Conversation::create(['business_id' => $this->business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai']);
            Message::create(['business_id' => $this->business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => "Hello {$i}", 'status' => 'received']);
        }

        $rows = $this->actingAs($this->owner)->getJson('/api/v1/conversations')->assertOk()->json('data');

        $this->assertCount(50, $rows);
        // Same full shape as before (messages included), only bounded.
        $this->assertArrayHasKey('messages', $rows[0]);
        $this->assertCount(1, $rows[0]['messages']);
    }

    public function test_the_hot_foreign_keys_are_indexed_and_the_migration_is_safe_to_run_again(): void
    {
        $expected = [
            'restaurant_order_items' => ['restaurant_order_id'],
            'menu_items' => ['business_id', 'sort_order'],
            'restaurant_orders' => ['customer_id'],
        ];
        foreach ($expected as $table => $columns) {
            $this->assertTrue(Schema::hasIndex($table, $columns), "{$table}(".implode(', ', $columns).')');
        }
        $this->assertTrue(Schema::hasIndex('restaurant_orders', ['conversation_id']));

        $migration = require database_path('migrations/2026_12_21_000001_add_hot_foreign_key_indexes.php');
        $migration->up();   // already applied: adds nothing, fails on nothing

        $this->assertTrue(Schema::hasIndex('restaurant_order_items', 'restaurant_order_items_restaurant_order_id_index'));
        // Existing indexes are untouched.
        $this->assertTrue(Schema::hasIndex('restaurant_orders', ['business_id', 'status', 'created_at']));
    }
}
