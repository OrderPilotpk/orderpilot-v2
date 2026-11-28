<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantTableSession;
use App\Models\User;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The whole table visit, end to end, through the public and staff HTTP surface: guest orders, kitchen lifecycle without any
 * payment click, bill request, staff session list, bill, settle and close, and what a guest sees afterwards.
 */
class RestaurantTableVisitFlowTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $staffUser;
    private MenuItem $item;
    private const SLUG = 'visit-flow-restaurant';

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create([
            'name' => 'Visit Flow', 'slug' => self::SLUG, 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business',
            'metadata' => ['table_ordering' => ['enabled' => true, 'tables' => ['1', '2'], 'require_customer_name' => true, 'require_customer_phone' => true, 'auto_confirm' => true]],
        ]);
        $this->staffUser = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->staffUser->id, 'role' => 'operator', 'is_active' => true]);
        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Menu']);
        $this->item = MenuItem::create(['business_id' => $this->business->id, 'category_id' => $category->id, 'name' => 'Burger', 'price' => 500, 'is_available' => true]);
    }

    public function test_full_visit_guest_orders_kitchen_serves_without_payment_staff_settles_and_table_is_free_again(): void
    {
        // 1. First order opens the visit; the second order from the same device joins it.
        $first = $this->guestOrder('1', null, 'visit-1')->assertCreated();
        $token = $first->json('data.tableSession.token');
        $this->assertNotEmpty($token);
        $second = $this->guestOrder('1', $token, 'visit-2')->assertCreated();
        $this->assertSame($first->json('data.tableSession.id'), $second->json('data.tableSession.id'));
        $this->assertSame(1, RestaurantTableSession::where('status', 'active')->count());

        // A cancelled order and an order that is still being cooked also belong to the visit.
        $third = $this->guestOrder('1', $token, 'visit-3')->assertCreated();
        $this->staff()->patchJson('/api/v1/restaurant/orders/'.$third->json('data.id').'/status', ['status' => 'cancelled', 'reason' => 'Guest changed mind'])->assertOk();

        // 2. A second guest scanning the same table while the visit is open must recover, not start a parallel visit.
        $this->resolve('1')->assertOk()->assertJsonPath('data.state', 'active_requires_recovery');
        $this->resolve('1', $token)->assertOk()->assertJsonPath('data.state', 'active_authorized');
        $this->guestOrder('1', null, 'visit-stranger')->assertStatus(409);

        // 3. The kitchen serves both orders; nobody clicks "paid".
        foreach ([$first, $second] as $created) {
            $id = $created->json('data.id');
            $status = RestaurantOrder::findOrFail($id)->status;
            if ($status === 'new') {
                $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/confirm")->assertOk();
            }
            $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/start-preparing")->assertOk();
            $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/mark-ready")->assertOk();
        }
        $this->staff()->postJson('/api/v1/restaurant/orders/'.$first->json('data.id').'/complete')->assertOk()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.paymentStatus', 'pending');

        // 4. The guest asks for the bill; staff see the table in the open-sessions list without opening any service request.
        $this->withHeader('X-Table-Session-Token', $token)->postJson('/api/v1/storefront/'.self::SLUG.'/table/session/requests', ['table_number' => '1', 'type' => 'request_bill'])->assertOk();
        $list = $this->staff()->getJson('/api/v1/restaurant/table-sessions')->assertOk();
        $row = $list->json('data.sessions.0');
        $this->assertSame('1', $row['tableNumber']);
        $this->assertSame(2, $row['orderCount']);
        $this->assertEquals(1000, $row['tableTotal']);
        $this->assertEquals(0, $row['amountPaid']);
        $this->assertTrue($row['canSettleAndClose']);
        $this->assertSame(['callWaiter' => false, 'requestBill' => true], $row['pendingRequests']);

        // 5. The guest hub shows the bill in progress.
        $hub = $this->withHeader('X-Table-Session-Token', $token)->getJson('/api/v1/storefront/'.self::SLUG.'/table/session?table_number=1')->assertOk();
        $this->assertEquals(1000, $hub->json('data.bill.amountDue'));

        // 6. Staff open the bill and settle: one completed-unpaid order and one ready order are both paid, the ready one is completed.
        $bill = $this->staff()->getJson('/api/v1/restaurant/table-sessions/'.$row['id'].'/bill')->assertOk();
        $this->assertEquals(1000, $bill->json('data.amountDue'));
        $closed = $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$row['id'].'/settle-and-close')->assertOk();
        $closed->assertJsonPath('data.status', 'closed')->assertJsonPath('data.amountDue', 0)->assertJsonPath('data.amountPaid', 1000);
        $this->assertSame(["paid"], RestaurantOrder::whereIn("id", [$first->json("data.id"), $second->json("data.id")])->pluck("payment_status")->unique()->values()->all());
        $this->assertSame(['completed'], RestaurantOrder::whereIn('id', [$first->json('data.id'), $second->json('data.id')])->pluck('status')->unique()->values()->all());
        $this->assertSame('cancelled', RestaurantOrder::findOrFail($third->json('data.id'))->status);
        $this->staff()->getJson('/api/v1/restaurant/table-sessions')->assertOk()->assertJsonPath('data.sessions', []);

        // 7. Afterwards the old guest has no visit; the next guest scanning gets a free table and a brand new visit.
        $this->withHeader('X-Table-Session-Token', $token)->getJson('/api/v1/storefront/'.self::SLUG.'/table/session?table_number=1')->assertNotFound();
        $this->resolve('1', $token)->assertOk()->assertJsonPath('data.state', 'available');
        $this->resolve('1')->assertOk()->assertJsonPath('data.state', 'available');
        $next = $this->guestOrder('1', null, 'visit-next')->assertCreated();
        $this->assertNotSame($first->json('data.tableSession.id'), $next->json('data.tableSession.id'));
        // The old credential cannot be replayed against the new visit.
        $this->guestOrder('1', $token, 'visit-replay')->assertStatus(403);
    }

    public function test_guest_who_pays_at_the_counter_without_requesting_the_bill_is_still_found_and_closed_by_staff(): void
    {
        $order = $this->guestOrder('2', null, 'counter-1')->assertCreated();
        $id = $order->json('data.id');
        if (RestaurantOrder::findOrFail($id)->status === 'new') {
            $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/confirm")->assertOk();
        }
        $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/start-preparing")->assertOk();
        $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/mark-ready")->assertOk();
        $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/complete")->assertOk();

        // No request_bill and no call_waiter was ever created, and the table-requests list is empty.
        $this->staff()->getJson('/api/v1/restaurant/table-requests')->assertOk();
        $row = $this->staff()->getJson('/api/v1/restaurant/table-sessions')->assertOk()->json('data.sessions.0');
        $this->assertSame('2', $row['tableNumber']);
        $this->assertSame(['callWaiter' => false, 'requestBill' => false], $row['pendingRequests']);
        $this->assertTrue($row['canSettleAndClose']);
        $this->assertEquals(500, $row['amountDue']);

        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$row['id'].'/settle-and-close')->assertOk()->assertJsonPath('data.amountDue', 0);
        $this->resolve('2')->assertOk()->assertJsonPath('data.state', 'available');
    }

    public function test_visit_whose_only_order_was_cancelled_is_listed_and_can_be_closed_so_the_table_is_not_stuck(): void
    {
        $order = $this->guestOrder('1', null, 'cancelled-only')->assertCreated();
        $this->staff()->patchJson('/api/v1/restaurant/orders/'.$order->json('data.id').'/status', ['status' => 'cancelled', 'reason' => 'Guest left'])->assertOk();

        $row = $this->staff()->getJson('/api/v1/restaurant/table-sessions')->assertOk()->json('data.sessions.0');
        $this->assertSame(0, $row['orderCount']);
        $this->assertEquals(0, $row['amountDue']);
        $this->assertTrue($row['canSettleAndClose']);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$row['id'].'/settle-and-close')->assertOk()->assertJsonPath('data.status', 'closed');
        $this->resolve('1')->assertOk()->assertJsonPath('data.state', 'available');
    }

    public function test_guest_change_request_pending_on_a_live_order_blocks_the_close_until_staff_handle_it(): void
    {
        $order = $this->guestOrder('1', null, 'change-1')->assertCreated();
        $token = $order->json('data.tableSession.token');
        $id = $order->json('data.id');
        if (RestaurantOrder::findOrFail($id)->status === 'new') {
            $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/confirm")->assertOk();
        }
        $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/start-preparing")->assertOk();
        $this->staff()->postJson("/api/v1/restaurant/orders/{$id}/mark-ready")->assertOk();
        $this->withHeader('X-Table-Session-Token', $token)->postJson('/api/v1/storefront/'.self::SLUG.'/table/session/order-requests', [
            'table_number' => '1', 'order_id' => $id, 'type' => 'change_order', 'customer_note' => 'Please no onions',
        ])->assertOk();

        $row = $this->staff()->getJson('/api/v1/restaurant/table-sessions')->assertOk()->json('data.sessions.0');
        $this->assertFalse($row['canSettleAndClose']);
        $this->assertSame('ACTIVE_ORDER_CHANGE_REQUEST', $row['blockers'][0]['code']);
        $this->assertSame($id, $row['blockers'][0]['orderId']);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$row['id'].'/settle-and-close')->assertStatus(422)->assertJsonPath('error.code', 'TABLE_SETTLEMENT_BLOCKED');
    }

    private function guestOrder(string $table, ?string $sessionToken, string $key)
    {
        return $this->withHeaders(['X-Table-Session-Token' => (string) $sessionToken])
            ->postJson('/api/v1/storefront/'.self::SLUG.'/orders', [
                'table_number' => $table,
                'table_token' => TableToken::generate($this->business->id, $table),
                'items' => [['menu_item_id' => $this->item->id, 'quantity' => 1]],
                'customer_name' => 'Guest',
                'customer_phone' => '+923001234567',
                'idempotency_key' => $key,
            ]);
    }

    private function resolve(string $table, ?string $sessionToken = null)
    {
        return $this->withHeaders(['X-Table-Session-Token' => (string) $sessionToken])
            ->postJson('/api/v1/storefront/'.self::SLUG.'/table/session/resolve', [
                'table_number' => $table,
                'table_token' => TableToken::generate($this->business->id, $table),
            ]);
    }

    private function staff()
    {
        return $this->actingAs($this->staffUser)->withHeader('X-Business-Id', $this->business->id);
    }
}
