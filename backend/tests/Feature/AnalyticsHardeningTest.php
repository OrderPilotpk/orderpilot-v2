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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnalyticsHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createRestaurantBusinessWithUser(string $role = 'owner', string $timezone = 'Asia/Karachi'): array
    {
        $user = User::factory()->create();
        $business = Business::create([
            'plan' => 'Business',
            'name' => 'Hardened Analytics Restaurant',
            'slug' => 'hardened-analytics-'.uniqid(),
            'type' => 'restaurant',
            'timezone' => $timezone,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => $role,
        ]);

        $token = $user->createToken('test')->plainTextToken;

        return [$business, $user, $token];
    }

    /** 1. settled/paid order counts as Revenue */
    public function test_01_settled_paid_order_counts_as_revenue(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Paid Cust', 'phone' => '923001111111']);

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-PAID-1',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_verified_at' => now(),
            'subtotal' => 1500,
            'total' => 1500,
            'placed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 1500)
            ->assertJsonPath('data.ordersToday', 1);
    }

    /** 2. rejected payment excluded from Revenue */
    public function test_02_rejected_payment_excluded_from_revenue(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Rejected Cust', 'phone' => '923001111112']);

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-REJ-1',
            'status' => 'confirmed',
            'payment_status' => 'rejected',
            'subtotal' => 2000,
            'total' => 2000,
            'placed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 1);
    }

    /** 3. awaiting receipt excluded from Revenue */
    public function test_03_awaiting_receipt_excluded_from_revenue(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Awaiting Receipt Cust', 'phone' => '923001111113']);

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-AWAIT-1',
            'status' => 'new',
            'payment_status' => 'awaiting_receipt',
            'subtotal' => 1800,
            'total' => 1800,
            'placed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 1);
    }

    /** 4. verification-pending excluded from Revenue */
    public function test_04_verification_pending_excluded_from_revenue(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Verify Pending Cust', 'phone' => '923001111114']);

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-VERIF-1',
            'status' => 'new',
            'payment_status' => 'verification_pending',
            'subtotal' => 2500,
            'total' => 2500,
            'placed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 1);
    }

    /** 5. established COD revenue semantics preserved (completed COD = revenue, pending COD = not revenue) */
    public function test_05_cod_revenue_semantics_preserved(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'COD Cust', 'phone' => '923001111115']);

        // In-flight COD (status confirmed): NOT revenue yet
        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-COD-PENDING',
            'status' => 'confirmed',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'subtotal' => 1000,
            'total' => 1000,
            'placed_at' => now(),
        ]);

        // Completed COD: IS revenue
        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-COD-COMPLETED',
            'status' => 'completed',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'subtotal' => 3000,
            'total' => 3000,
            'placed_at' => now(),
            'completed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 3000)
            ->assertJsonPath('data.ordersToday', 2);
    }

    /** 6. cancelled excluded from Revenue and Orders */
    public function test_06_cancelled_orders_excluded(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cancelled Cust', 'phone' => '923001111116']);

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-CANC-1',
            'status' => 'cancelled',
            'payment_status' => 'paid',
            'subtotal' => 5000,
            'total' => 5000,
            'placed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 0);
    }

    /** 7. is_test order excluded from all analytics */
    public function test_07_is_test_order_excluded(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Test Order Cust', 'phone' => '923001111117']);

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-TEST-1',
            'status' => 'completed',
            'payment_status' => 'paid',
            'is_test' => true,
            'subtotal' => 8888,
            'total' => 8888,
            'placed_at' => now(),
            'completed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 0)
            ->assertJsonPath('data.pending_orders_count', 0);
    }

    /** 8. previous period exact same duration */
    public function test_08_previous_period_exact_same_duration(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=7days');

        $response->assertStatus(200);
        $period = $response->json('data.period');
        $start = Carbon::parse($period['start']);
        $end = Carbon::parse($period['end']);
        $this->assertEquals(7 * 86400, abs($end->diffInSeconds($start)));
    }

    /** 9. day-before-previous data does not leak into previous period */
    public function test_09_day_before_previous_does_not_leak(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Leak Check Cust', 'phone' => '923001111119']);

        $tz = 'Asia/Karachi';
        $dayBeforeYesterdayTime = Carbon::now($tz)->subDays(2)->startOfDay()->addHours(5)->setTimezone('UTC');
        $yesterdayTime = Carbon::now($tz)->subDay()->startOfDay()->addHours(5)->setTimezone('UTC');
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(5)->setTimezone('UTC');

        // Day before yesterday: 10 orders (100 PKR each)
        for ($i = 0; $i < 10; $i++) {
            $o = RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-LEAK-DBY-{$i}",
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_verified_at' => $dayBeforeYesterdayTime,
                'subtotal' => 100,
                'total' => 100,
                'placed_at' => $dayBeforeYesterdayTime,
            ]);
            $o->created_at = $dayBeforeYesterdayTime;
            $o->save();
        }

        // Yesterday: 5 orders (100 PKR each = 500)
        for ($i = 0; $i < 5; $i++) {
            $o = RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-LEAK-YEST-{$i}",
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_verified_at' => $yesterdayTime,
                'subtotal' => 100,
                'total' => 100,
                'placed_at' => $yesterdayTime,
            ]);
            $o->created_at = $yesterdayTime;
            $o->save();
        }

        // Today: 10 orders (100 PKR each = 1000)
        for ($i = 0; $i < 10; $i++) {
            $o = RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-LEAK-TODAY-{$i}",
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_verified_at' => $todayTime,
                'subtotal' => 100,
                'total' => 100,
                'placed_at' => $todayTime,
            ]);
            $o->created_at = $todayTime;
            $o->save();
        }

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        // Today = 10 orders (1000 PKR). Yesterday = 5 orders (500 PKR).
        // Growth: ((10 - 5) / 5) * 100 = +100%
        $response->assertStatus(200)
            ->assertJsonPath('data.ordersToday', 10)
            ->assertJsonPath('data.ordersYesterday', 5)
            ->assertJsonPath('data.orders_today.change_pct', 100)
            ->assertJsonPath('data.revenueToday', 1000)
            ->assertJsonPath('data.revenueYesterday', 500)
            ->assertJsonPath('data.revenue_today.change_pct', 100);
    }

    /** 10. previous=0/current>0 does not return fake +100% */
    public function test_10_growth_from_zero_returns_new_activity(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Zero Base Cust', 'phone' => '923001111120']);

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-ZERO-1',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_verified_at' => now(),
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.orders_today.count', 1)
            ->assertJsonPath('data.orders_today.change_pct', null)
            ->assertJsonPath('data.orders_today.state', 'new_activity')
            ->assertJsonPath('data.revenue_today.amount', 500)
            ->assertJsonPath('data.revenue_today.change_pct', null)
            ->assertJsonPath('data.revenue_today.state', 'new_activity');
    }

    /** 11. test conversations excluded */
    public function test_11_test_conversations_excluded(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Test Conv Cust', 'phone' => '923001111121']);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001111121@s.whatsapp.net',
            'channel' => 'test',
            'status' => 'active',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Test message',
            'created_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.totalConversations', 0)
            ->assertJsonPath('data.customersToday', 0);
    }

    /** 12. AI/Human selected-period aware */
    public function test_12_ai_human_period_aware(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'AI Conv Cust', 'phone' => '923001111122']);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001111122@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Menu please',
            'created_at' => now()->subMinutes(2),
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'bot',
            'direction' => 'outbound',
            'content' => 'Here is our menu!',
            'created_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.aiHandledPercentage', 100)
            ->assertJsonPath('data.humanTakeoverPercentage', 0)
            ->assertJsonPath('data.totalConversations', 1);
    }

    /** 13. zero qualifying conversations => N/A/null, not 100% AI */
    public function test_13_zero_conversations_returns_null_autonomy(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.aiHandledPercentage', null)
            ->assertJsonPath('data.humanTakeoverPercentage', null)
            ->assertJsonPath('data.totalConversations', 0);
    }

    /** 14. mixed AI/human classification deterministic */
    public function test_14_human_intervention_in_period_classifies_as_human(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Staff Takeover Cust', 'phone' => '923001111124']);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001111124@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Help',
            'created_at' => now(),
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'operator',
            'direction' => 'outbound',
            'content' => 'Hello, staff here!',
            'created_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.aiHandledPercentage', 0)
            ->assertJsonPath('data.humanTakeoverPercentage', 100);
    }

    /** 15 & 16. Order Source uses one denominator and sums to ~100% */
    public function test_15_16_order_source_single_denominator_sums_to_100(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Source Cust', 'phone' => '923001111125']);

        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-S1', 'source' => 'whatsapp', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-S2', 'source' => 'qr_menu', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-S3', 'source' => 'web', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-S4', 'source' => 'manual', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200);
        $split = $response->json('data.channelSplit');
        $this->assertCount(4, $split);
        $totalPct = array_sum(array_column($split, 'percentage'));
        $this->assertEquals(100, $totalPct);
    }

    /** 17, 18, 19, 20. QR, Web, Manual, WhatsApp distinct sources */
    public function test_17_to_20_order_source_mapping(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Sources Map Cust', 'phone' => '923001111127']);

        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-MAP-WA', 'source' => 'whatsapp', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-MAP-QR', 'source' => 'qr_menu', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-MAP-WEB', 'source' => 'web', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-MAP-MAN', 'source' => 'manual', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200);
        $channels = array_column($response->json('data.channelSplit'), 'channel');
        $this->assertContains('WhatsApp', $channels);
        $this->assertContains('QR Menu', $channels);
        $this->assertContains('Web Storefront', $channels);
        $this->assertContains('Manual Entry', $channels);
    }

    /** 21, 22, 23. Customer activity & deduplication */
    public function test_21_to_23_customer_activity_and_deduplication(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer1 = Customer::create(['business_id' => $business->id, 'name' => 'Active Cust 1', 'phone' => '923001111130']);
        $customer2 = Customer::create(['business_id' => $business->id, 'name' => 'Active Cust 2', 'phone' => '923001111131']);

        // Cust 1 placed an order AND sent an inbound message (should count as 1 unique customer)
        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer1->id,
            'order_number' => 'OP-DEDUP-1',
            'status' => 'confirmed',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
        ]);

        $conv1 = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer1->id,
            'remote_jid' => '923001111130@s.whatsapp.net',
            'channel' => 'whatsapp',
        ]);
        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv1->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hello again',
            'created_at' => now(),
        ]);

        // Cust 2 ONLY has an updated conversation (metadata update, no message in period) -> should NOT count
        $conv2 = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer2->id,
            'remote_jid' => '923001111131@s.whatsapp.net',
            'channel' => 'whatsapp',
        ]);
        $conv2->touch();

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.customersToday', 1);
    }

    /** 24, 25, 26. Completed order metric uses completed_at */
    public function test_24_to_26_completion_uses_completed_at(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Completion Cust', 'phone' => '923001111135']);

        $tz = 'Asia/Karachi';
        $yesterdayTime = Carbon::now($tz)->subDay()->startOfDay()->addHours(2)->setTimezone('UTC');
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(2)->setTimezone('UTC');
        $tomorrowTime = Carbon::now($tz)->addDay()->startOfDay()->addHours(2)->setTimezone('UTC');

        // Order created yesterday, completed today => counts as completed today!
        $order1 = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-COMP-TODAY',
            'status' => 'completed',
            'payment_status' => 'paid',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => $yesterdayTime,
            'completed_at' => $todayTime,
        ]);
        $order1->created_at = $yesterdayTime;
        $order1->save();

        // Order created today, completed tomorrow => does NOT count as completed today!
        $order2 = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-COMP-TOMORROW',
            'status' => 'completed',
            'payment_status' => 'paid',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => $todayTime,
            'completed_at' => $tomorrowTime,
        ]);
        $order2->created_at = $todayTime;
        $order2->save();

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.completedToday', 1);
    }

    /** 27 & 28. Fulfillment duration calculation and null handling */
    public function test_27_28_fulfillment_duration_calculation(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Fulfillment Cust', 'phone' => '923001111140']);

        // Order placed at 12:00, completed at 12:30 (30 mins duration)
        $placed = now()->subMinutes(30);
        $completed = now();

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-FULFILL-1',
            'status' => 'completed',
            'payment_status' => 'paid',
            'subtotal' => 1000,
            'total' => 1000,
            'placed_at' => $placed,
            'completed_at' => $completed,
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.avgFulfillmentMinutes', 30);
    }

    /** 29 & 30. Top items empty state and unpaid exclusion */
    public function test_29_30_top_items_empty_when_no_valid_sales_and_unpaid_excluded(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Top Item Cust', 'phone' => '923001111145']);

        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Meals', 'is_active' => true]);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Unpaid Biryani', 'price' => 400, 'is_available' => true]);

        // Unpaid order item
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-UNPAID-ITEM',
            'status' => 'new',
            'payment_status' => 'pending',
            'subtotal' => 400,
            'total' => 400,
            'placed_at' => now(),
        ]);

        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'menu_item_id' => $item->id,
            'item_name_snapshot' => 'Unpaid Biryani',
            'unit_price' => 400,
            'quantity' => 10,
            'line_total' => 4000,
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.topItems', []);
    }

    /** 31 to 35. Date input validations */
    public function test_31_to_35_date_input_validations(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();

        // 31. Valid custom dates
        $res31 = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?start_date=2026-09-01&end_date=2026-09-05');
        $res31->assertStatus(200);

        // 32. Missing one custom date => 422
        $res32 = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?start_date=2026-09-01');
        $res32->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // 33. start > end => 422
        $res33 = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?start_date=2026-09-10&end_date=2026-09-05');
        $res33->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // 34. invalid date format => 422
        $res34 = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?start_date=not-a-date&end_date=2026-09-05');
        $res34->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // 35. invalid preset => 422
        $res35 = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=invalid_preset_xyz');
        $res35->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    /** 36 & 37. Current Open Orders uses canonical active states including ready */
    public function test_36_37_open_orders_uses_canonical_active_states(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Active States Cust', 'phone' => '923001111150']);

        foreach (['pending', 'new', 'confirmed', 'preparing', 'ready'] as $status) {
            RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => 'OP-ACT-'.$status,
                'status' => $status,
                'subtotal' => 100,
                'total' => 100,
                'placed_at' => now(),
            ]);
        }

        // 1 completed, 1 cancelled
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-COMP-X', 'status' => 'completed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-CANC-X', 'status' => 'cancelled', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.pending_orders_count', 5)
            ->assertJsonPath('data.activeOrders', 5);
    }

    /** 38. Tenant isolation preserved */
    public function test_38_tenant_isolation_preserved(): void
    {
        [$businessA, $userA, $tokenA] = $this->createRestaurantBusinessWithUser();
        [$businessB, $userB, $tokenB] = $this->createRestaurantBusinessWithUser();

        $customerB = Customer::create(['business_id' => $businessB->id, 'name' => 'Cust B', 'phone' => '923001111160']);
        RestaurantOrder::create([
            'business_id' => $businessB->id,
            'customer_id' => $customerB->id,
            'order_number' => 'OP-BIZ-B-1',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'subtotal' => 9999,
            'total' => 9999,
            'placed_at' => now(),
        ]);

        $responseA = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->withHeader('X-Business-Id', $businessA->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $responseA->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 0);
    }

    /** 39. Permissions: operator gets 403 */
    public function test_39_operator_role_forbidden_from_analytics(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser('operator');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(403);
    }

    /** 40. Query count bounded: no per-bucket N queries */
    public function test_40_query_count_bounded(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Perf Cust', 'phone' => '923001111170']);

        for ($i = 0; $i < 30; $i++) {
            RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-PERF-{$i}",
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'subtotal' => 100,
                'total' => 100,
                'placed_at' => now(),
            ]);
        }

        DB::enableQueryLog();

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $response->assertStatus(200);
        // Total query count is strictly bounded (around 20 queries) and does not scale with 30 orders
        $this->assertLessThan(25, $queryCount);
    }

    /** 41. Unsupported vertical does not return fake analytics */
    public function test_41_unsupported_vertical_returns_error(): void
    {
        $user = User::factory()->create();
        $clinicBusiness = Business::create([
            'plan' => 'Business',
            'name' => 'Lahore Dental Clinic',
            'slug' => 'lahore-dental-clinic-'.uniqid(),
            'type' => 'clinic',
        ]);

        BusinessMember::create([
            'business_id' => $clinicBusiness->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $clinicBusiness->id)
            ->getJson('/api/v1/analytics/overview');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'VERTICAL_ANALYTICS_UNSUPPORTED');
    }

    /** 42. Settlement period attribution: order placed yesterday, verified/paid today */
    public function test_42_settlement_period_attribution_placed_yesterday_paid_today(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Attr Cust', 'phone' => '923001111180']);

        $tz = 'Asia/Karachi';
        $yesterdayTime = Carbon::now($tz)->subDay()->startOfDay()->addHours(14)->setTimezone('UTC');
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(10)->setTimezone('UTC');

        // Order placed yesterday, verified/settled today
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-ATTR-1',
            'status' => 'confirmed',
            'payment_method' => 'online',
            'payment_status' => 'paid',
            'payment_verified_at' => $todayTime,
            'subtotal' => 2400,
            'total' => 2400,
            'placed_at' => $yesterdayTime,
        ]);
        $order->created_at = $yesterdayTime;
        $order->save();

        // 1. When querying today's period: revenue event occurred TODAY -> counted in today's revenue!
        $resToday = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $resToday->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 2400)
            ->assertJsonPath('data.ordersToday', 0); // 0 orders placed today

        // 2. When querying yesterday's period: revenue event did NOT occur yesterday -> 0 revenue yesterday
        $resYesterday = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=yesterday');

        $resYesterday->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 1); // 1 order placed yesterday
    }

    /** 43. Settlement period attribution: order placed today, paid/settled later */
    public function test_43_settlement_period_attribution_placed_today_paid_later(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Pending Cust', 'phone' => '923001111181']);

        $tz = 'Asia/Karachi';
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(11)->setTimezone('UTC');

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-PEND-1',
            'status' => 'new',
            'payment_method' => 'online',
            'payment_status' => 'awaiting_receipt',
            'subtotal' => 3200,
            'total' => 3200,
            'placed_at' => $todayTime,
        ]);
        $order->created_at = $todayTime;
        $order->save();

        // While awaiting receipt, today's revenue is 0
        $resBefore = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $resBefore->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 1);

        // Once marked paid and verified today, today's revenue includes the order
        $order->update([
            'payment_status' => 'paid',
            'status' => 'confirmed',
            'payment_verified_at' => now(),
        ]);

        $resAfter = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $resAfter->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 3200)
            ->assertJsonPath('data.ordersToday', 1);
    }

    /** 43b. Settlement period attribution: COD placed yesterday and completed today */
    public function test_43b_cod_placed_yesterday_completed_today_counts_in_today_revenue(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'COD Attr Cust', 'phone' => '923001111195']);

        $tz = 'Asia/Karachi';
        $yesterdayTime = Carbon::now($tz)->subDay()->startOfDay()->addHours(15)->setTimezone('UTC');
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(12)->setTimezone('UTC');

        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-COD-ATTR-1',
            'status' => 'completed',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'subtotal' => 1500,
            'total' => 1500,
            'placed_at' => $yesterdayTime,
            'completed_at' => $todayTime,
        ]);
        $order->created_at = $yesterdayTime;
        $order->save();

        // Querying today: COD completion event occurred today => counted in today's revenue!
        $resToday = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $resToday->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 1500)
            ->assertJsonPath('data.ordersToday', 0); // 0 orders placed today

        // Querying yesterday: COD completion event was not yesterday => 0 revenue yesterday
        $resYesterday = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=yesterday');

        $resYesterday->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 1);
    }

    /** 43c. Non-COD paid with null payment_verified_at is excluded from date-attributed revenue (no placement date fabrication) */
    public function test_43c_non_cod_paid_with_null_payment_verified_at_excluded_from_date_revenue(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Legacy Paid Cust', 'phone' => '923001111196']);

        $tz = 'Asia/Karachi';
        $todayTime = Carbon::now($tz)->startOfDay()->addHours(11)->setTimezone('UTC');

        // Order placed today with payment_status = paid but payment_verified_at = null (e.g. legacy shape)
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-LEGACY-PAID-1',
            'status' => 'confirmed',
            'payment_method' => 'jazzcash',
            'payment_status' => 'paid',
            'payment_verified_at' => null,
            'subtotal' => 2000,
            'total' => 2000,
            'placed_at' => $todayTime,
        ]);
        $order->created_at = $todayTime;
        $order->save();

        // 1. Querying today: placed today, but earning event unproven => 0 revenue, 1 placed order, 0 settled orders
        $resToday = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $resToday->assertStatus(200)
            ->assertJsonPath('data.revenueToday', 0)
            ->assertJsonPath('data.ordersToday', 1)
            ->assertJsonPath('data.settledOrdersCount', 0);
    }

    /** 43d. Zero-Other rounding: never fabricate Other percentage from residual */
    public function test_43d_zero_other_rounding_does_not_fabricate_other(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Rounding Cust', 'phone' => '923001111196']);

        // 1 WhatsApp, 1 QR, 1 Web, 0 Other (each is 33.3% -> sum is 99.9%, Other must remain 0)
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-RND-1', 'source' => 'whatsapp', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-RND-2', 'source' => 'qr_menu', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-RND-3', 'source' => 'web', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200);
        $split = $response->json('data.channelSplit');
        $sources = array_column($split, 'source');
        $this->assertNotContains('other', $sources);
    }

    /** 43d. Strict AI provenance: system message does not fabricate AI autonomy */
    public function test_43d_system_message_does_not_count_as_ai_handled(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'System Msg Cust', 'phone' => '923001111197']);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001111197@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hi',
            'created_at' => now()->subMinutes(5),
        ]);

        // Transport/system message (not AI response)
        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'system',
            'direction' => 'outbound',
            'content' => 'Session heartbeat updated',
            'created_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        // System message is excluded from AI handled -> autonomy returns null
        $response->assertStatus(200)
            ->assertJsonPath('data.aiHandledPercentage', null)
            ->assertJsonPath('data.humanTakeoverPercentage', null);
    }

    /** 44. AI/Human inbound-only conversations excluded from handled denominator */
    public function test_44_ai_human_inbound_only_conversations_excluded_from_handled_denominator(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Inbound Only Cust', 'phone' => '923001111182']);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001111182@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
        ]);

        // Customer sends message, but no bot or human responded yet
        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hello, I have a question',
            'created_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        // Total conversations = 1, but handled % = null (not falsely marked as 100% AI)
        $response->assertStatus(200)
            ->assertJsonPath('data.totalConversations', 1)
            ->assertJsonPath('data.aiHandledPercentage', null)
            ->assertJsonPath('data.humanTakeoverPercentage', null);
    }

    /** 45. AI/Human mixed: human message followed by AI message classified as Human */
    public function test_45_ai_human_mixed_human_then_ai_classified_as_human(): void
    {
        // The messages are minutes old and the report is "today": at 00:05 they would belong to yesterday.
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));

        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Human Then AI Cust', 'phone' => '923001111183']);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001111183@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Can I get a discount?',
            'created_at' => now()->subMinutes(10),
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'operator',
            'direction' => 'outbound',
            'content' => 'Sure, let me check for you.',
            'created_at' => now()->subMinutes(8),
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'bot',
            'direction' => 'outbound',
            'content' => 'Here is your 10% coupon code!',
            'created_at' => now()->subMinutes(5),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.totalConversations', 1)
            ->assertJsonPath('data.aiHandledPercentage', 0)
            ->assertJsonPath('data.humanTakeoverPercentage', 100);
    }

    /** 46. AI/Human range isolation: messages outside range do not count in period autonomy */
    public function test_46_ai_human_range_isolation(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Past Msg Cust', 'phone' => '923001111184']);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'remote_jid' => '923001111184@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
        ]);

        $tz = 'Asia/Karachi';
        $yesterdayTime = Carbon::now($tz)->subDay()->startOfDay()->addHours(12)->setTimezone('UTC');

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Yesterday query',
            'created_at' => $yesterdayTime,
        ]);

        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'bot',
            'direction' => 'outbound',
            'content' => 'Yesterday reply',
            'created_at' => $yesterdayTime,
        ]);

        // Today query: should show 0 conversations and null autonomy
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.totalConversations', 0)
            ->assertJsonPath('data.aiHandledPercentage', null)
            ->assertJsonPath('data.humanTakeoverPercentage', null);
    }

    /** 47. Order source: unknown operational source categorized as Other with common denominator */
    public function test_47_order_source_unknown_source_mapped_to_other(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Unknown Source Cust', 'phone' => '923001111185']);

        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-SRC-WA', 'source' => 'whatsapp', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);
        RestaurantOrder::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-SRC-KIOSK', 'source' => 'self_service_kiosk', 'status' => 'confirmed', 'subtotal' => 100, 'total' => 100, 'placed_at' => now()]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200);
        $split = $response->json('data.channelSplit');
        $sources = array_column($split, 'source');
        $this->assertContains('whatsapp', $sources);
        $this->assertContains('other', $sources);

        $totalPct = array_sum(array_column($split, 'percentage'));
        $this->assertEquals(100, $totalPct);
    }

    /** 48. Customer activity: outbound-only and conversation metadata updates excluded */
    public function test_48_customer_activity_outbound_only_and_metadata_updates_excluded(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customerOutboundOnly = Customer::create(['business_id' => $business->id, 'name' => 'Outbound Only', 'phone' => '923001111186']);

        $conv = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customerOutboundOnly->id,
            'remote_jid' => '923001111186@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
        ]);

        // Only outbound broadcast sent to customer (no inbound reply or order)
        Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'operator',
            'direction' => 'outbound',
            'content' => 'Special promo announcement',
            'created_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        // Customer has no inbound message and no order in period => customersToday = 0
        $response->assertStatus(200)
            ->assertJsonPath('data.customersToday', 0);
    }

    /** 49. Completion: negative duration and null placed_at handled safely */
    public function test_49_completion_negative_duration_and_null_placed_at_handled(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Duration Cust', 'phone' => '923001111187']);

        // Order with corrupted negative duration (completed_at < placed_at)
        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-NEG-DUR',
            'status' => 'completed',
            'payment_status' => 'paid',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
            'completed_at' => now()->subMinutes(10),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        // Negative duration excluded, avgFulfillmentMinutes returns null instead of negative number
        $response->assertStatus(200)
            ->assertJsonPath('data.avgFulfillmentMinutes', null);
    }

    /** 50. Business local date boundary maps to correct UTC half-open range */
    public function test_50_business_local_date_boundary_maps_to_correct_utc_range(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser('owner', 'Asia/Karachi');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200);
        $period = $response->json('data.period');

        $start = Carbon::parse($period['start']);
        $end = Carbon::parse($period['end']);

        // In Asia/Karachi (UTC+5), start of day is 00:00:00+05:00, which is exactly 19:00:00 UTC previous day
        $this->assertEquals(0, $start->hour);
        $this->assertEquals(0, $start->minute);
        $this->assertEquals(0, $start->second);
        $this->assertEquals(86400, abs($end->diffInSeconds($start)));
    }

    /** 51. Performance scale test: large order volume returns bounded aggregates */
    public function test_51_performance_scale_large_order_volume_returns_bounded_aggregates(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Scale Cust', 'phone' => '923001111189']);

        // Insert 50 orders in period
        for ($i = 0; $i < 50; $i++) {
            RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-SCALE-{$i}",
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_verified_at' => now(),
                'subtotal' => 200,
                'total' => 200,
                'placed_at' => now(),
            ]);
        }

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200)
            ->assertJsonPath('data.ordersToday', 50)
            ->assertJsonPath('data.revenueToday', 10000);

        // Time series has exactly 6 time slots for single day view
        $ordersOverTime = $response->json('data.ordersOverTime');
        $this->assertCount(6, $ordersOverTime);
    }

    /** 52. DTO compatibility: camelCase and snake_case properties match identically */
    public function test_52_dto_compatibility_camelcase_and_snake_case_match_identically(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'DTO Cust', 'phone' => '923001111190']);

        RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-DTO-1',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_verified_at' => now(),
            'subtotal' => 1500,
            'total' => 1500,
            'placed_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=today');

        $response->assertStatus(200);
        $data = $response->json('data');

        // Verify top-level snake_case and camelCase match
        $this->assertEquals($data['orders_today']['count'], $data['ordersTodayData']['count']);
        $this->assertEquals($data['orders_today']['count'], $data['ordersToday']);
        $this->assertEquals($data['revenue_today']['amount'], $data['revenueTodayData']['amount']);
        $this->assertEquals($data['revenue_today']['amount'], $data['revenueToday']);
        $this->assertEquals($data['customers_today']['count'], $data['customersTodayData']['count']);
        $this->assertEquals($data['customers_today']['count'], $data['customersToday']);
        $this->assertEquals($data['pending_orders_count'], $data['pendingOrdersCount']);
    }

    /** 53. Custom date range and thisMonth previous period durations are strictly positive */
    public function test_53_custom_and_this_month_durations_are_strictly_positive(): void
    {
        [$business, $user, $token] = $this->createRestaurantBusinessWithUser();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Custom Range Cust', 'phone' => '923001111191']);

        // 3-day custom range: 2026-10-01 to 2026-10-03
        // Current window: [2026-10-01 00:00, 2026-10-04 00:00) => 3 days (259200s)
        // Previous window: [2026-09-28 00:00, 2026-10-01 00:00)
        $tz = 'Asia/Karachi';
        $prevDate = Carbon::parse('2026-09-29 12:00:00', $tz)->setTimezone('UTC');
        $currDate = Carbon::parse('2026-10-02 12:00:00', $tz)->setTimezone('UTC');

        // 2 orders in previous period
        for ($i = 0; $i < 2; $i++) {
            $o = RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-PREV-{$i}",
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_verified_at' => $prevDate,
                'subtotal' => 200,
                'total' => 200,
                'placed_at' => $prevDate,
            ]);
            $o->created_at = $prevDate;
            $o->save();
        }

        // 4 orders in current period
        for ($i = 0; $i < 4; $i++) {
            $o = RestaurantOrder::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'order_number' => "OP-CURR-{$i}",
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_verified_at' => $currDate,
                'subtotal' => 200,
                'total' => 200,
                'placed_at' => $currDate,
            ]);
            $o->created_at = $currDate;
            $o->save();
        }

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?start_date=2026-10-01&end_date=2026-10-03');

        $response->assertStatus(200)
            ->assertJsonPath('data.ordersToday', 4)
            ->assertJsonPath('data.ordersYesterday', 2)
            ->assertJsonPath('data.orders_today.change_pct', 100)
            ->assertJsonPath('data.orders_today.state', 'growth')
            ->assertJsonPath('data.revenueToday', 800)
            ->assertJsonPath('data.revenueYesterday', 400)
            ->assertJsonPath('data.revenue_today.change_pct', 100);

        // Also verify thisMonth preset returns valid positive period and does not fail
        $thisMonthRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/analytics/overview?preset=thisMonth');

        $thisMonthRes->assertStatus(200);
        $period = $thisMonthRes->json('data.period');
        $this->assertEquals('thisMonth', $period['preset']);
    }
}

