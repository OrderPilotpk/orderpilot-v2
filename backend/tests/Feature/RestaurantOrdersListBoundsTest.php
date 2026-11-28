<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** DB-001 / PERF-001 / PERF-002: the orders list is bounded and does not query per order. */
class RestaurantOrdersListBoundsTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create(['name' => 'Bounds Bistro', 'slug' => 'bounds-bistro', 'type' => 'restaurant', 'is_active' => true]);
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
    }

    private function seedOrders(int $count, string $status, int $startIndex = 0, bool $perOrderCustomer = false): void
    {
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Shared', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $now = now();
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $n = $startIndex + $i;
            $rows[] = [
                'id' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $this->business->id, 'customer_id' => $customer->id,
                'order_number' => 'B-'.$status.'-'.$n, 'status' => $status, 'subtotal' => 100, 'delivery_fee' => 0, 'discount' => 0,
                'total' => 100, 'payment_method' => 'cod', 'placed_at' => $now, 'created_at' => $now->copy()->subSeconds(1000 - $n), 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('restaurant_orders')->insert($chunk);
        }
    }

    private function listOrders(string $qs = '')
    {
        return $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)->getJson('/api/v1/restaurant/orders'.$qs);
    }

    public function test_unfiltered_list_is_capped_and_reports_has_more(): void
    {
        $this->seedOrders(130, 'completed');

        $res = $this->listOrders()->assertOk();
        $this->assertCount(100, $res->json('data'));
        $this->assertTrue($res->json('meta.has_more'));
        $this->assertSame(130, $res->json('meta.total'));
    }

    public function test_small_unfiltered_list_is_complete_and_has_no_more(): void
    {
        $this->seedOrders(5, 'completed');
        $res = $this->listOrders()->assertOk();
        $this->assertCount(5, $res->json('data'));
        $this->assertFalse($res->json('meta.has_more'));
    }

    public function test_the_board_still_gets_every_open_order_beyond_the_cap(): void
    {
        $this->seedOrders(130, 'new');
        $this->seedOrders(130, 'completed', 500);

        $all = $this->listOrders()->assertOk();
        $openInAll = collect($all->json('data'))->where('status', 'new')->count();
        $this->assertSame(130, $openInAll, 'every open order is returned although there are more than 100');
        $this->assertSame(230, count($all->json('data')), 'open orders plus the newest 100 finished ones');
        $this->assertTrue($all->json('meta.has_more'));

        $open = $this->listOrders('?status=active')->assertOk();
        $this->assertCount(130, $open->json('data'));
        $this->assertFalse($open->json('meta.has_more'));
        $this->assertCount(130, $this->listOrders('?status=open')->json('data'));
    }

    public function test_explicit_limit_is_exact_and_clamped(): void
    {
        $this->seedOrders(120, 'completed');
        $this->assertCount(20, $this->listOrders('?limit=20')->json('data'));
        $this->assertCount(100, $this->listOrders('?limit=500')->json('data'));
    }

    public function test_query_count_does_not_grow_with_the_number_of_orders(): void
    {
        $this->seedOrders(3, 'new');
        DB::enableQueryLog();
        $this->listOrders()->assertOk();
        $small = count(DB::getQueryLog());
        DB::flushQueryLog();

        foreach (range(1, 40) as $i) {
            $c = Customer::create(['business_id' => $this->business->id, 'name' => 'C'.$i, 'phone' => '+9233'.str_pad((string) $i, 7, '0', STR_PAD_LEFT)]);
            Conversation::create(['business_id' => $this->business->id, 'customer_id' => $c->id, 'channel' => 'whatsapp', 'status' => 'open', 'handling_mode' => 'ai']);
            DB::table('restaurant_orders')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $this->business->id, 'customer_id' => $c->id,
                'order_number' => 'Q-'.$i, 'status' => 'new', 'subtotal' => 1, 'delivery_fee' => 0, 'discount' => 0, 'total' => 1,
                'payment_method' => 'cod', 'placed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::flushQueryLog();
        $res = $this->listOrders()->assertOk();
        $large = count(DB::getQueryLog());

        $this->assertCount(43, $res->json('data'));
        $this->assertNotEmpty(collect($res->json('data'))->whereNotNull('conversationId')->all());
        $this->assertLessThanOrEqual($small + 1, $large, "queries grew from {$small} to {$large}");
    }
}
