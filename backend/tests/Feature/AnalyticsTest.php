<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_analytics_overview_returns_real_database_metrics(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Test Restaurant',
            'slug' => 'test-restaurant',
            'type' => 'restaurant',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        // Create a menu category and menu item
        $category = \App\Models\MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $menuItem = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Special Zinger Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        // Create a customer
        $customer = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'John Doe',
            'phone' => '923001234567',
        ]);

        // Create real restaurant order today
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-1001',
            'status' => 'confirmed',
            'subtotal' => 1100,
            'delivery_fee' => 100,
            'discount' => 0,
            'total' => 1200,
            'source' => 'whatsapp_ai',
            'placed_at' => now(),
        ]);

        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'menu_item_id' => $menuItem->id,
            'item_name_snapshot' => 'Special Zinger Burger',
            'unit_price' => 550,
            'quantity' => 2,
            'line_total' => 1100,
        ]);

        // Create conversation
        Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001234567@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 1200)
            ->assertJsonPath('data.ordersToday', 1)
            ->assertJsonPath('data.activeOrders', 1)
            ->assertJsonPath('data.aiHandledPercentage', 100)
            ->assertJsonPath('data.topItems.0.name', 'Special Zinger Burger')
            ->assertJsonPath('data.topItems.0.count', 2);
    }

    public function test_analytics_overview_filters_by_date_range(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Date Filter Restaurant',
            'slug' => 'date-filter-restaurant',
            'type' => 'restaurant',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        // Query yesterday should have 0 orders
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=yesterday');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 0);
    }
}
