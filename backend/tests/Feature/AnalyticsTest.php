<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Carbon\Carbon;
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
            ->assertJsonPath('data.orders_today.count', 1)
            ->assertJsonPath('data.orders_today.change_pct', 100)
            ->assertJsonPath('data.orders_today.is_positive', true)
            ->assertJsonPath('data.revenue_today.amount', 1200)
            ->assertJsonPath('data.customers_today.count', 1)
            ->assertJsonPath('data.pending_orders_count', 1)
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
            'timezone' => 'Asia/Karachi',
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

    public function test_analytics_calculates_exact_comparisons_and_pending_orders(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Karachi House',
            'slug' => 'karachi-house',
            'type' => 'restaurant',
            'timezone' => 'Asia/Karachi',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $customer1 = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Customer Yesterday',
            'phone' => '923001111111',
        ]);

        $customer2 = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Customer Today',
            'phone' => '923002222222',
        ]);

        $tz = 'Asia/Karachi';
        $yesterdayTime = Carbon::now($tz)->subDay()->startOfDay()->addHours(12)->setTimezone('UTC');
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(2)->setTimezone('UTC');

        // Order yesterday: 1000 PKR
        $orderYesterday = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer1->id,
            'order_number' => 'OP-YEST-1',
            'status' => 'completed',
            'subtotal' => 1000,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1000,
            'placed_at' => $yesterdayTime,
        ]);
        $orderYesterday->created_at = $yesterdayTime;
        $orderYesterday->updated_at = $yesterdayTime;
        $orderYesterday->save();

        // Order today 1: 1500 PKR, status new
        $orderToday1 = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer2->id,
            'order_number' => 'OP-TODAY-1',
            'status' => 'new',
            'subtotal' => 1500,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1500,
            'placed_at' => $todayTime,
        ]);
        $orderToday1->created_at = $todayTime;
        $orderToday1->updated_at = $todayTime;
        $orderToday1->save();

        // Order today 2: 500 PKR, status preparing
        $orderToday2 = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer2->id,
            'order_number' => 'OP-TODAY-2',
            'status' => 'preparing',
            'subtotal' => 500,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 500,
            'placed_at' => $todayTime,
        ]);
        $orderToday2->created_at = $todayTime;
        $orderToday2->updated_at = $todayTime;
        $orderToday2->save();

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview');

        // Today: 2 orders, 2000 PKR, 1 unique customer. Yesterday: 1 order, 1000 PKR, 1 customer.
        // Orders change: ((2 - 1) / 1) * 100 = +100%
        // Revenue change: ((2000 - 1000) / 1000) * 100 = +100%
        // Customers change: ((1 - 1) / 1) * 100 = 0%
        // Pending orders: 2 (1 new + 1 preparing)
        $response->assertStatus(200)
            ->assertJsonPath('data.orders_today.count', 2)
            ->assertJsonPath('data.orders_today.change_pct', 100)
            ->assertJsonPath('data.orders_today.is_positive', true)
            ->assertJsonPath('data.revenue_today.amount', 2000)
            ->assertJsonPath('data.revenue_today.change_pct', 100)
            ->assertJsonPath('data.revenue_today.is_positive', true)
            ->assertJsonPath('data.customers_today.count', 1)
            ->assertJsonPath('data.customers_today.change_pct', 0)
            ->assertJsonPath('data.pending_orders_count', 2);
    }
}
