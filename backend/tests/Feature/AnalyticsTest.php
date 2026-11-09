<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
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
            'plan' => 'Business',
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
        $category = MenuCategory::create([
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
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'John Doe',
            'phone' => '923001234567',
        ]);

        // Create real restaurant order today (settled paid order)
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-1001',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_verified_at' => now(),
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

        // Create conversation and message
        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001234567@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hello',
            'created_at' => now()->subMinute(),
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'bot',
            'direction' => 'outbound',
            'content' => 'Hello! How can I help you today?',
            'created_at' => now(),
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
            ->assertJsonPath('data.orders_today.change_pct', null)
            ->assertJsonPath('data.orders_today.state', 'new_activity')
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
            'plan' => 'Business',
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
            'plan' => 'Business',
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

        $customer1 = Customer::create([
            'business_id' => $business->id,
            'name' => 'Customer Yesterday',
            'phone' => '923001111111',
        ]);

        $customer2 = Customer::create([
            'business_id' => $business->id,
            'name' => 'Customer Today',
            'phone' => '923002222222',
        ]);

        $tz = 'Asia/Karachi';
        $yesterdayTime = Carbon::now($tz)->subDay()->startOfDay()->addHours(12)->setTimezone('UTC');
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(2)->setTimezone('UTC');

        // Order yesterday: 1000 PKR, paid
        $orderYesterday = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer1->id,
            'order_number' => 'OP-YEST-1',
            'status' => 'completed',
            'payment_status' => 'paid',
            'payment_verified_at' => $yesterdayTime,
            'subtotal' => 1000,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1000,
            'placed_at' => $yesterdayTime,
        ]);
        $orderYesterday->created_at = $yesterdayTime;
        $orderYesterday->updated_at = $yesterdayTime;
        $orderYesterday->save();

        // Order today 1: 1500 PKR, status new, paid
        $orderToday1 = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer2->id,
            'order_number' => 'OP-TODAY-1',
            'status' => 'new',
            'payment_status' => 'paid',
            'payment_verified_at' => $todayTime,
            'subtotal' => 1500,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1500,
            'placed_at' => $todayTime,
        ]);
        $orderToday1->created_at = $todayTime;
        $orderToday1->updated_at = $todayTime;
        $orderToday1->save();

        // Order today 2: 500 PKR, status preparing, paid
        $orderToday2 = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer2->id,
            'order_number' => 'OP-TODAY-2',
            'status' => 'preparing',
            'payment_status' => 'paid',
            'payment_verified_at' => $todayTime,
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

    public function test_exact_one_day_previous_period_comparison_ignores_day_before_yesterday(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'plan' => 'Business',
            'name' => 'Exact Period Restaurant',
            'slug' => 'exact-period-restaurant',
            'type' => 'restaurant',
            'timezone' => 'Asia/Karachi',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Customer MultiDay',
            'phone' => '923009999999',
        ]);

        $tz = 'Asia/Karachi';
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(2)->setTimezone('UTC');
        $yesterdayTime = Carbon::now($tz)->subDay()->startOfDay()->addHours(2)->setTimezone('UTC');
        $dayBeforeYesterdayTime = Carbon::now($tz)->subDays(2)->startOfDay()->addHours(2)->setTimezone('UTC');

        // Day before yesterday: 50 orders (100 PKR each = 5000 PKR, paid)
        for ($i = 0; $i < 50; $i++) {
            $o = RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-DBY-{$i}",
                'status' => 'completed',
                'payment_status' => 'paid',
                'payment_verified_at' => $dayBeforeYesterdayTime,
                'subtotal' => 100,
                'delivery_fee' => 0,
                'discount' => 0,
                'total' => 100,
                'placed_at' => $dayBeforeYesterdayTime,
            ]);
            $o->created_at = $dayBeforeYesterdayTime;
            $o->save();
        }

        // Yesterday: 10 orders (100 PKR each = 1000 PKR, paid)
        for ($i = 0; $i < 10; $i++) {
            $o = RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-YEST-{$i}",
                'status' => 'completed',
                'payment_status' => 'paid',
                'payment_verified_at' => $yesterdayTime,
                'subtotal' => 100,
                'delivery_fee' => 0,
                'discount' => 0,
                'total' => 100,
                'placed_at' => $yesterdayTime,
            ]);
            $o->created_at = $yesterdayTime;
            $o->save();
        }

        // Today: 20 orders (100 PKR each = 2000 PKR, paid)
        for ($i = 0; $i < 20; $i++) {
            $o = RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-TODAY-{$i}",
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_verified_at' => $todayTime,
                'subtotal' => 100,
                'delivery_fee' => 0,
                'discount' => 0,
                'total' => 100,
                'placed_at' => $todayTime,
            ]);
            $o->created_at = $todayTime;
            $o->save();
        }

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        // Today = 20 orders. Yesterday = 10 orders.
        // Comparison: ((20 - 10) / 10) * 100 = +100%
        $response->assertStatus(200)
            ->assertJsonPath('data.orders_today.count', 20)
            ->assertJsonPath('data.orders_today.change_pct', 100)
            ->assertJsonPath('data.orders_today.is_positive', true)
            ->assertJsonPath('data.revenue_today.amount', 2000)
            ->assertJsonPath('data.revenue_today.change_pct', 100)
            ->assertJsonPath('data.revenue_today.is_positive', true);
    }

    public function test_no_data_metrics_return_null_instead_of_fake_defaults(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'plan' => 'Business',
            'name' => 'Empty Metrics Restaurant',
            'slug' => 'empty-metrics-restaurant',
            'type' => 'restaurant',
            'timezone' => 'Asia/Karachi',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview');

        $response->assertStatus(200)
            ->assertJsonPath('data.ordersToday', 0)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.avgFulfillmentMinutes', null)
            ->assertJsonPath('data.aiHandledPercentage', null)
            ->assertJsonPath('data.humanTakeoverPercentage', null)
            ->assertJsonPath('data.topItems', [])
            ->assertJsonPath('data.channelSplit', []);
    }

    public function test_canonical_pending_orders_includes_ready_status(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'plan' => 'Business',
            'name' => 'Pending Orders Restaurant',
            'slug' => 'pending-orders-restaurant',
            'type' => 'restaurant',
            'timezone' => 'Asia/Karachi',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Customer Ready',
            'phone' => '923008888888',
        ]);

        // Create 1 new, 1 preparing, 1 ready, 1 completed, 1 cancelled
        foreach (['new', 'preparing', 'ready', 'completed', 'cancelled'] as $index => $status) {
            RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-STATUS-{$index}",
                'status' => $status,
                'subtotal' => 500,
                'delivery_fee' => 0,
                'discount' => 0,
                'total' => 500,
                'placed_at' => now(),
            ]);
        }

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview');

        // Active/pending operational statuses: new, preparing, ready (3 orders)
        $response->assertStatus(200)
            ->assertJsonPath('data.pending_orders_count', 3)
            ->assertJsonPath('data.activeOrders', 3);
    }

    public function test_analytics_timeseries_and_channel_split_sql_aggregation_scaling(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'plan' => 'Business',
            'name' => 'Scale Analytics Cafe',
            'slug' => 'scale-analytics-cafe',
            'type' => 'restaurant',
            'timezone' => 'Asia/Karachi',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Customer Scaled',
            'phone' => '923005555555',
        ]);

        $tz = 'Asia/Karachi';
        // Create 2 orders across different sources and times
        $time1 = Carbon::now($tz)->startOfDay()->addHours(2)->setTimezone('UTC'); // Slot: 00:00 - 04:00 (hours 0-4)
        $time2 = Carbon::now($tz)->startOfDay()->addHours(10)->setTimezone('UTC'); // Slot: 08:00 - 12:00 (hours 8-12)

        $order1 = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-WA-1',
            'source' => 'whatsapp_ai',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_verified_at' => $time1,
            'subtotal' => 1200,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1200,
            'placed_at' => $time1,
        ]);
        $order1->created_at = $time1;
        $order1->save();

        $order2 = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-QR-1',
            'source' => 'qr_menu',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_verified_at' => $time2,
            'subtotal' => 800,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 800,
            'placed_at' => $time2,
        ]);
        $order2->created_at = $time2;
        $order2->save();

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.ordersToday', 2)
            ->assertJsonPath('data.revenueToday', 2000)
            ->assertJsonPath('data.channelSplit.0.channel', 'WhatsApp')
            ->assertJsonPath('data.channelSplit.0.percentage', 50)
            ->assertJsonPath('data.channelSplit.1.channel', 'QR Menu')
            ->assertJsonPath('data.channelSplit.1.percentage', 50)
            ->assertJsonPath('data.ordersOverTime.0.time', '00:00 - 04:00')
            ->assertJsonPath('data.ordersOverTime.0.orders', 1)
            ->assertJsonPath('data.ordersOverTime.0.revenue', 1200)
            ->assertJsonPath('data.ordersOverTime.2.time', '08:00 - 12:00')
            ->assertJsonPath('data.ordersOverTime.2.orders', 1)
            ->assertJsonPath('data.ordersOverTime.2.revenue', 800);
    }
}
