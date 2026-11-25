<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Jobs\CommercialOrderBillingJob;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderChangeRequest;
use App\Models\RestaurantTableServiceRequest;
use App\Models\RestaurantTableSession;
use App\Models\User;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RestaurantTableSettlementTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private RestaurantTableSession $session;
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create(['name' => 'Settlement', 'slug' => 'settlement', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Guest', 'phone' => '+923001234567']);
        $this->session = RestaurantTableSession::create(['business_id' => $this->business->id, 'table_number' => '07', 'primary_customer_id' => $customer->id, 'status' => 'active', 'active_slot' => 1, 'session_token_hash' => hash('sha256', 'token'), 'encrypted_session_token' => encrypt('token'), 'opened_at' => now(), 'last_activity_at' => now()]);
        $this->operator = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->operator->id, 'role' => 'operator', 'is_active' => true]);
    }

    public function test_bill_is_exact_session_non_cancelled_server_calculated_summary(): void
    {
        $this->order('ready', 'pending', 1500, true);
        $this->order('completed', 'paid', 500, true);
        $this->order('cancelled', 'pending', 999, false);
        $other = RestaurantTableSession::create(array_merge($this->session->only(['business_id', 'primary_customer_id']), ['table_number' => '08', 'status' => 'active', 'active_slot' => 1, 'session_token_hash' => hash('sha256', 'other'), 'encrypted_session_token' => encrypt('other'), 'opened_at' => now(), 'last_activity_at' => now()]));
        RestaurantOrder::create(array_merge($this->orderAttributes('ready', 'pending', 333, true), ['table_session_id' => $other->id, 'table_number' => '08']));

        $this->staff()->getJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/bill')
            ->assertOk()->assertJsonPath('data.tableTotal', 2000)->assertJsonPath('data.amountPaid', 500)->assertJsonPath('data.amountDue', 1500)->assertJsonCount(2, 'data.orders');
    }

    public function test_new_orders_block_settlement_but_ready_orders_do_not_require_a_kitchen_handoff(): void
    {
        $this->order('new', 'pending', 500, false);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertStatus(422);
        $this->assertSame('active', $this->session->fresh()->status);

        $this->session->orders()->delete();
        $this->order('ready', 'pending', 500, false);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk();
    }

    public function test_ready_served_orders_are_paid_completed_and_close_the_visit_idempotently(): void
    {
        $order = $this->order('ready', 'pending', 500, true);
        RestaurantTableServiceRequest::create(['business_id' => $this->business->id, 'table_session_id' => $this->session->id, 'type' => 'request_bill', 'status' => 'requested', 'active_slot' => 1, 'requested_at' => now()]);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertNull($this->session->fresh()->active_slot);
        $this->assertSame('resolved', RestaurantTableServiceRequest::firstOrFail()->status);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk()->assertJsonPath('data.status', 'closed');
    }

    public function test_qr_dine_in_order_can_follow_the_canonical_kitchen_lifecycle_then_settle_without_handoff(): void
    {
        $order = $this->order('new', 'pending', 500, false);
        $actions = app(RestaurantOrderActionService::class);
        $actions->confirm($order, $this->operator);
        $actions->startPreparing($order->fresh(), $this->operator);
        $actions->markReady($order->fresh(), $this->operator);

        RestaurantTableServiceRequest::create(['business_id' => $this->business->id, 'table_session_id' => $this->session->id, 'type' => 'request_bill', 'status' => 'requested', 'active_slot' => 1, 'requested_at' => now()]);

        $this->assertNull($order->fresh()->kitchen_handed_off_at);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk()->assertJsonPath('data.status', 'closed');

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('closed', $this->session->fresh()->status);
        $this->assertNotNull($this->session->fresh()->settled_at);
        $this->assertNotNull($this->session->fresh()->closed_at);

        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk()->assertJsonPath('data.status', 'closed');
    }

    public function test_completed_but_unpaid_dine_in_order_is_not_a_blocker_and_is_marked_paid_exactly_once_at_settlement(): void
    {
        Queue::fake();
        $served = $this->order('completed', 'pending', 700, true);
        $served->update(['completed_at' => now()->subHour()]);
        $completedAt = $served->fresh()->completed_at->toISOString();
        $paid = $this->order('completed', 'paid', 300, true);

        $bill = $this->staff()->getJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/bill')->assertOk();
        $bill->assertJsonPath('data.canSettleAndClose', true)->assertJsonPath('data.blockers', [])
            ->assertJsonPath('data.tableTotal', 1000)->assertJsonPath('data.amountPaid', 300)->assertJsonPath('data.amountDue', 700);

        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk()
            ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.amountPaid', 1000)->assertJsonPath('data.amountDue', 0);

        $served = $served->fresh();
        $this->assertSame('paid', $served->payment_status);
        $this->assertSame('completed', $served->status);
        $this->assertSame($completedAt, $served->completed_at->toISOString());
        $this->assertNotNull($served->payment_verified_at);
        $this->assertSame($this->operator->id, $served->payment_verified_by);
        $this->assertSame(1, $served->statusEvents()->where('action', 'settle_cash')->count());
        $this->assertSame(0, $served->statusEvents()->where('action', 'complete')->count());
        $this->assertSame(0, $paid->fresh()->statusEvents()->count());
        // The orders were already served: closing the table must not trigger a second commission run.
        Queue::assertNothingPushed();

        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk()
            ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.amountDue', 0);
        $this->assertSame(1, $served->statusEvents()->where('action', 'settle_cash')->count());
    }

    public function test_ready_order_is_paid_and_completed_with_its_commission_job_queued_once(): void
    {
        Queue::fake([CommercialOrderBillingJob::class]);
        $order = $this->order('ready', 'pending', 500, false);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk();
        Queue::assertPushed(CommercialOrderBillingJob::class, 1);
        $this->assertSame(1, $order->fresh()->statusEvents()->where('action', 'complete')->count());
        $this->assertSame(1, $order->fresh()->statusEvents()->where('action', 'settle_cash')->count());
    }

    public function test_every_unfinished_order_status_is_a_blocker_with_its_own_code(): void
    {
        foreach (['new' => 'ORDER_STILL_NEW', 'pending' => 'ORDER_STILL_PENDING', 'confirmed' => 'ORDER_STILL_CONFIRMED', 'preparing' => 'ORDER_STILL_PREPARING'] as $status => $code) {
            $this->session->orders()->delete();
            $order = $this->order($status, 'pending', 500, false);
            $response = $this->staff()->getJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/bill')->assertOk();
            $response->assertJsonPath('data.canSettleAndClose', false)
                ->assertJsonPath('data.blockers.0.code', $code)->assertJsonPath('data.blockers.0.orderId', $order->id);
            $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')
                ->assertStatus(422)->assertJsonPath('error.code', 'TABLE_SETTLEMENT_BLOCKED');
            $this->assertSame('active', $this->session->fresh()->status);
        }
    }

    public function test_pending_change_request_blocks_but_one_on_a_cancelled_order_does_not(): void
    {
        $live = $this->order('ready', 'pending', 500, false);
        $cancelled = $this->order('cancelled', 'pending', 400, false);
        $liveRequest = $this->changeRequest($live);

        $this->staff()->getJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/bill')->assertOk()
            ->assertJsonPath('data.canSettleAndClose', false)
            ->assertJsonPath('data.blockers.0.code', 'ACTIVE_ORDER_CHANGE_REQUEST')
            ->assertJsonPath('data.blockers.0.orderId', $live->id);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertStatus(422);

        $liveRequest->update(['status' => 'resolved', 'active_slot' => null]);
        $orphan = $this->changeRequest($cancelled);
        $this->staff()->getJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/bill')->assertOk()
            ->assertJsonPath('data.canSettleAndClose', true);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk();
        $this->assertSame('resolved', $orphan->fresh()->status);
        $this->assertNull($orphan->fresh()->active_slot);
    }

    public function test_a_session_with_no_billable_orders_can_be_closed_with_nothing_due(): void
    {
        // Guest scanned, ordered once and the only order was cancelled: the table must not stay stuck.
        $this->order('cancelled', 'pending', 999, false);
        $this->staff()->getJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/bill')->assertOk()
            ->assertJsonPath('data.canSettleAndClose', true)->assertJsonPath('data.amountDue', 0)->assertJsonPath('data.tableTotal', 0);
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk()
            ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.amountDue', 0)->assertJsonCount(0, 'data.orders');
        $this->assertNull($this->session->fresh()->active_slot);

        // And a session that never received any order at all.
        $empty = $this->extraSession('09');
        $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$empty->id.'/settle-and-close')->assertOk()
            ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.amountDue', 0);
    }

    public function test_settle_and_close_is_idempotent_and_a_second_call_sees_the_closed_visit(): void
    {
        $order = $this->order('ready', 'pending', 500, false);
        $first = $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk();
        $second = $this->staff()->postJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/settle-and-close')->assertOk();
        $this->assertSame($first->json('data.amountPaid'), $second->json('data.amountPaid'));
        $this->assertSame(1, $order->fresh()->statusEvents()->where('action', 'settle_cash')->count());
        $this->assertSame(1, $order->fresh()->statusEvents()->where('action', 'complete')->count());
    }

    public function test_list_returns_only_active_sessions_of_the_business_with_the_bill_shape(): void
    {
        $this->order('ready', 'pending', 1500, false);
        $this->order('completed', 'paid', 500, true);
        $this->order('cancelled', 'pending', 999, false);
        $this->order('preparing', 'pending', 250, false);
        RestaurantTableServiceRequest::create(['business_id' => $this->business->id, 'table_session_id' => $this->session->id, 'type' => 'request_bill', 'status' => 'requested', 'active_slot' => 1, 'requested_at' => now()]);
        $calm = $this->extraSession('2');
        $closed = $this->extraSession('3');
        $closed->update(['status' => 'closed', 'active_slot' => null, 'closed_at' => now()]);
        $ten = $this->extraSession('10');
        RestaurantTableServiceRequest::create(['business_id' => $this->business->id, 'table_session_id' => $ten->id, 'type' => 'call_waiter', 'status' => 'acknowledged', 'active_slot' => 1, 'reason' => 'general_assistance', 'requested_at' => now()]);
        RestaurantTableServiceRequest::create(['business_id' => $this->business->id, 'table_session_id' => $calm->id, 'type' => 'request_bill', 'status' => 'resolved', 'active_slot' => null, 'requested_at' => now()]);

        $response = $this->staff()->getJson('/api/v1/restaurant/table-sessions')->assertOk();
        $sessions = $response->json('data.sessions');

        // Natural order by table number (2 before 07 before 10), closed table 3 absent.
        $this->assertSame(['2', '07', '10'], array_column($sessions, 'tableNumber'));
        $this->assertSame(['id', 'tableNumber', 'status', 'openedAt', 'lastActivityAt', 'orderCount', 'tableTotal', 'amountPaid', 'amountDue', 'canSettleAndClose', 'blockers', 'pendingRequests'], array_keys($sessions[1]));
        $this->assertSame($this->session->id, $sessions[1]['id']);
        $this->assertSame('active', $sessions[1]['status']);
        $this->assertSame(3, $sessions[1]['orderCount']);
        $this->assertEquals(2250, $sessions[1]['tableTotal']);
        $this->assertEquals(500, $sessions[1]['amountPaid']);
        $this->assertEquals(1750, $sessions[1]['amountDue']);
        $this->assertFalse($sessions[1]['canSettleAndClose']);
        $this->assertSame('ORDER_STILL_PREPARING', $sessions[1]['blockers'][0]['code']);
        $this->assertSame(['callWaiter' => false, 'requestBill' => true], $sessions[1]['pendingRequests']);
        $this->assertNotNull($sessions[1]['openedAt']);
        $this->assertNotNull($sessions[1]['lastActivityAt']);

        // A visit with no order yet still shows, and a resolved request is not pending.
        $this->assertSame(0, $sessions[0]['orderCount']);
        $this->assertEquals(0, $sessions[0]['amountDue']);
        $this->assertTrue($sessions[0]['canSettleAndClose']);
        $this->assertSame(['callWaiter' => false, 'requestBill' => false], $sessions[0]['pendingRequests']);
        $this->assertSame(['callWaiter' => true, 'requestBill' => false], $sessions[2]['pendingRequests']);

        // The bill of the same table agrees with its list row (same maths).
        $bill = $this->staff()->getJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/bill')->json('data');
        foreach (['tableTotal', 'amountPaid', 'amountDue', 'canSettleAndClose', 'blockers'] as $key) {
            $this->assertEquals($bill[$key], $sessions[1][$key], $key);
        }
        // The top-level alias answers the same.
        $this->assertSame($sessions, $this->staff()->getJson('/api/v1/table-sessions')->assertOk()->json('data.sessions'));
    }

    public function test_list_never_leaks_another_business(): void
    {
        $otherBusiness = Business::create(['name' => 'Other', 'slug' => 'other-biz', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $otherSession = RestaurantTableSession::create(['business_id' => $otherBusiness->id, 'table_number' => '99', 'status' => 'active', 'active_slot' => 1, 'session_token_hash' => hash('sha256', 'x'), 'encrypted_session_token' => encrypt('x'), 'opened_at' => now(), 'last_activity_at' => now()]);
        $otherCustomer = Customer::create(['business_id' => $otherBusiness->id, 'name' => 'Other Guest', 'phone' => '+923009999999']);
        RestaurantOrder::create(['business_id' => $otherBusiness->id, 'customer_id' => $otherCustomer->id, 'table_session_id' => $otherSession->id, 'order_number' => 'OP-OTHER', 'status' => 'ready', 'fulfillment_type' => 'dine_in', 'table_number' => '99', 'subtotal' => 777, 'delivery_fee' => 0, 'discount' => 0, 'total' => 777, 'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'qr_menu', 'placed_at' => now()]);
        $otherOwner = User::factory()->create();
        BusinessMember::create(['business_id' => $otherBusiness->id, 'user_id' => $otherOwner->id, 'role' => 'owner', 'is_active' => true]);

        $mine = $this->staff()->getJson('/api/v1/restaurant/table-sessions')->assertOk()->json('data.sessions');
        $this->assertSame(['07'], array_column($mine, 'tableNumber'));
        $this->assertStringNotContainsString('OP-OTHER', json_encode($mine));

        $theirs = $this->actingAs($otherOwner)->withHeader('X-Business-Id', $otherBusiness->id)->getJson('/api/v1/restaurant/table-sessions')->assertOk()->json('data.sessions');
        $this->assertSame(['99'], array_column($theirs, 'tableNumber'));
        $this->assertEquals(777, $theirs[0]['tableTotal']);

        // Asking for the other business with my credentials is refused.
        $this->actingAs($this->operator)->withHeader('X-Business-Id', $otherBusiness->id)->getJson('/api/v1/restaurant/table-sessions')->assertForbidden();
        // Another business's session id is not reachable through the bill or the close either.
        $this->actingAs($otherOwner)->withHeader('X-Business-Id', $otherBusiness->id)->getJson('/api/v1/restaurant/table-sessions/'.$this->session->id.'/bill')->assertNotFound();
    }

    public function test_list_requires_authentication_and_staff_membership(): void
    {
        $this->getJson('/api/v1/restaurant/table-sessions')->assertUnauthorized();
        $this->getJson('/api/v1/table-sessions')->assertUnauthorized();

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->withHeader('X-Business-Id', $this->business->id)->getJson('/api/v1/restaurant/table-sessions')->assertForbidden();
        $deactivated = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $deactivated->id, 'role' => 'operator', 'is_active' => false]);
        $this->actingAs($deactivated)->withHeader('X-Business-Id', $this->business->id)->getJson('/api/v1/restaurant/table-sessions')->assertForbidden();

        foreach (['owner', 'manager'] as $role) {
            $user = User::factory()->create();
            BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
            $this->actingAs($user)->withHeader('X-Business-Id', $this->business->id)->getJson('/api/v1/restaurant/table-sessions')->assertOk();
        }
    }

    public function test_list_uses_a_fixed_number_of_queries_for_five_sessions(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $count = function () use (&$queries): int {
            $queries = 0;
            $this->staff()->getJson('/api/v1/restaurant/table-sessions')->assertOk();

            return $queries;
        };

        $this->order('ready', 'pending', 500, false);
        $count(); // warm-up (resolves the business and membership once)
        $one = $count();

        foreach (['1', '2', '3', '4'] as $number) {
            $session = $this->extraSession($number);
            foreach ([1, 2, 3] as $i) {
                RestaurantOrder::create(array_merge($this->orderAttributes('ready', 'pending', 100 * $i, false), ['table_session_id' => $session->id, 'table_number' => $number]));
            }
            RestaurantTableServiceRequest::create(['business_id' => $this->business->id, 'table_session_id' => $session->id, 'type' => 'request_bill', 'status' => 'requested', 'active_slot' => 1, 'requested_at' => now()]);
            $this->changeRequest(RestaurantOrder::where('table_session_id', $session->id)->firstOrFail());
        }
        $this->assertCount(5, $this->staff()->getJson('/api/v1/restaurant/table-sessions')->json('data.sessions'));

        $five = $count();
        $this->assertSame($one, $five, 'Query count must not grow with the number of open tables');
        $this->assertLessThanOrEqual(16, $five);
    }

    private function extraSession(string $tableNumber): RestaurantTableSession
    {
        return RestaurantTableSession::create(['business_id' => $this->business->id, 'table_number' => $tableNumber, 'status' => 'active', 'active_slot' => 1, 'session_token_hash' => hash('sha256', 't'.$tableNumber), 'encrypted_session_token' => encrypt('t'.$tableNumber), 'opened_at' => now(), 'last_activity_at' => now()]);
    }

    private function changeRequest(RestaurantOrder $order): RestaurantOrderChangeRequest
    {
        return RestaurantOrderChangeRequest::create(['business_id' => $order->business_id, 'table_session_id' => $order->table_session_id, 'restaurant_order_id' => $order->id, 'type' => 'change_order', 'status' => 'requested', 'active_slot' => 1, 'customer_note' => 'No onions', 'requested_at' => now()]);
    }

    private function order(string $status, string $paymentStatus, int $total, bool $handedOff): RestaurantOrder
    {
        return RestaurantOrder::create($this->orderAttributes($status, $paymentStatus, $total, $handedOff));
    }

    private function orderAttributes(string $status, string $paymentStatus, int $total, bool $handedOff): array
    {
        return ['business_id' => $this->business->id, 'customer_id' => $this->session->primary_customer_id, 'table_session_id' => $this->session->id, 'order_number' => 'OP-'.str()->upper(str()->random(8)), 'status' => $status, 'fulfillment_type' => 'dine_in', 'table_number' => '07', 'subtotal' => $total, 'delivery_fee' => 0, 'discount' => 0, 'total' => $total, 'payment_method' => 'cod', 'payment_status' => $paymentStatus, 'source' => 'qr_menu', 'placed_at' => now(), 'kitchen_handed_off_at' => $handedOff ? now() : null];
    }

    private function staff()
    {
        return $this->actingAs($this->operator)->withHeader('X-Business-Id', $this->business->id);
    }
}
