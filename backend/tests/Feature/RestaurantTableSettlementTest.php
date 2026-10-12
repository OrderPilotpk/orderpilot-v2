<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantTableServiceRequest;
use App\Models\RestaurantTableSession;
use App\Models\User;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
