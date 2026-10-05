<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrderItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderChangeRequest;
use App\Models\RestaurantTableSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantOrderChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private RestaurantTableSession $session;
    private RestaurantOrder $order;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create([
            'name' => 'Order Requests Restaurant',
            'slug' => 'order-requests',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
        ]);
        $this->token = bin2hex(random_bytes(32));
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Ebad',
            'phone' => '+923001234567',
        ]);
        $this->session = RestaurantTableSession::create([
            'business_id' => $this->business->id,
            'table_number' => '07',
            'primary_customer_id' => $customer->id,
            'status' => 'active',
            'active_slot' => 1,
            'session_token_hash' => hash('sha256', $this->token),
            'encrypted_session_token' => encrypt($this->token),
            'opened_at' => now(),
            'last_activity_at' => now(),
        ]);
        $this->order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'table_session_id' => $this->session->id,
            'order_number' => 'OP-1042',
            'status' => 'preparing',
            'fulfillment_type' => 'dine_in',
            'table_number' => '07',
            'subtotal' => 1500,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1500,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => 'qr_menu',
            'placed_at' => now(),
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $this->order->id,
            'item_name_snapshot' => 'Classic Beef Burger',
            'quantity' => 2,
            'unit_price' => 750,
            'line_total' => 1500,
            'special_instructions' => 'Extra spicy',
        ]);
    }

    public function test_valid_change_request_is_created_with_customer_note(): void
    {
        $response = $this->postChangeRequest('Please remove onions from one burger')
            ->assertOk()
            ->assertJsonPath('data.type', 'change_order')
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.customerNote', 'Please remove onions from one burger')
            ->assertJsonPath('data.orderId', $this->order->id);

        $this->assertDatabaseHas('restaurant_order_change_requests', [
            'id' => $response->json('data.id'),
            'type' => 'change_order',
            'status' => 'requested',
            'active_slot' => 1,
            'customer_note' => 'Please remove onions from one burger',
        ]);
    }

    public function test_valid_cancel_request_is_created_with_validated_reason_code(): void
    {
        $response = $this->postCancelRequest('ordered_by_mistake', 'Accidentally placed duplicate')
            ->assertOk()
            ->assertJsonPath('data.type', 'cancel_order')
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.reasonCode', 'ordered_by_mistake')
            ->assertJsonPath('data.customerNote', 'Accidentally placed duplicate');

        $this->assertDatabaseHas('restaurant_order_change_requests', [
            'id' => $response->json('data.id'),
            'type' => 'cancel_order',
            'reason_code' => 'ordered_by_mistake',
            'active_slot' => 1,
        ]);
    }

    public function test_missing_wrong_cross_table_or_closed_session_token_is_blocked(): void
    {
        // Missing token
        $this->withHeaders([])->postJson('/api/v1/storefront/order-requests/table/session/order-requests', [
            'table_number' => '07',
            'order_id' => $this->order->id,
            'type' => 'change_order',
            'customer_note' => 'No sauce',
        ])->assertNotFound();

        // Wrong token
        $this->postChangeRequest('No sauce', str_repeat('x', 64))->assertNotFound();

        // Cross-table token
        $this->postChangeRequest('No sauce', $this->token, '08')->assertNotFound();

        // Closed session
        $this->session->update(['status' => 'closed', 'active_slot' => null]);
        $this->postChangeRequest('No sauce')->assertNotFound();
    }

    public function test_cross_session_or_previous_session_order_is_blocked(): void
    {
        $otherSession = RestaurantTableSession::create([
            'business_id' => $this->business->id,
            'table_number' => '07',
            'primary_customer_id' => $this->session->primary_customer_id,
            'status' => 'closed',
            'active_slot' => null,
            'session_token_hash' => hash('sha256', 'other_token'),
            'encrypted_session_token' => encrypt('other_token'),
            'opened_at' => now()->subHours(2),
            'closed_at' => now()->subHour(),
            'last_activity_at' => now()->subHour(),
        ]);
        $previousOrder = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->session->primary_customer_id,
            'table_session_id' => $otherSession->id,
            'order_number' => 'OP-OLD',
            'status' => 'new',
            'fulfillment_type' => 'dine_in',
            'table_number' => '07',
            'subtotal' => 500,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 500,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => 'qr_menu',
            'placed_at' => now()->subHours(2),
        ]);

        $this->withHeaders(['X-Table-Session-Token' => $this->token])
            ->postJson('/api/v1/storefront/order-requests/table/session/order-requests', [
                'table_number' => '07',
                'order_id' => $previousOrder->id,
                'type' => 'change_order',
                'customer_note' => 'Please alter previous order',
            ])
            ->assertNotFound();
    }

    public function test_completed_and_cancelled_orders_cannot_accept_requests(): void
    {
        $this->order->update(['status' => 'completed']);
        $this->postChangeRequest('Want to change')->assertStatus(422);

        $this->order->update(['status' => 'cancelled']);
        $this->postCancelRequest('ordered_by_mistake')->assertStatus(422);
    }

    public function test_change_note_is_required_and_max_length_enforced(): void
    {
        $this->withHeaders(['X-Table-Session-Token' => $this->token])
            ->postJson('/api/v1/storefront/order-requests/table/session/order-requests', [
                'table_number' => '07',
                'order_id' => $this->order->id,
                'type' => 'change_order',
                'customer_note' => '',
            ])
            ->assertStatus(422);

        $this->withHeaders(['X-Table-Session-Token' => $this->token])
            ->postJson('/api/v1/storefront/order-requests/table/session/order-requests', [
                'table_number' => '07',
                'order_id' => $this->order->id,
                'type' => 'change_order',
                'customer_note' => 'a', // too short (<3)
            ])
            ->assertStatus(422);

        $this->withHeaders(['X-Table-Session-Token' => $this->token])
            ->postJson('/api/v1/storefront/order-requests/table/session/order-requests', [
                'table_number' => '07',
                'order_id' => $this->order->id,
                'type' => 'change_order',
                'customer_note' => str_repeat('a', 301), // > 300 chars
            ])
            ->assertStatus(422);
    }

    public function test_cancel_reason_code_validation(): void
    {
        $validCodes = ['ordered_by_mistake', 'no_longer_needed', 'duplicate_order', 'other'];
        foreach ($validCodes as $code) {
            $this->order->changeRequests()->delete();
            $this->postCancelRequest($code)->assertOk();
        }

        $this->order->changeRequests()->delete();
        $this->withHeaders(['X-Table-Session-Token' => $this->token])
            ->postJson('/api/v1/storefront/order-requests/table/session/order-requests', [
                'table_number' => '07',
                'order_id' => $this->order->id,
                'type' => 'cancel_order',
                'reason_code' => 'invalid_reason_code',
            ])
            ->assertStatus(422);
    }

    public function test_duplicate_active_returns_same_request_and_prevents_simultaneous_change_and_cancel(): void
    {
        $first = $this->postChangeRequest('First change request')->assertOk();
        $this->assertSame(1, RestaurantOrderChangeRequest::count());

        // Duplicate change request returns same active request
        $second = $this->postChangeRequest('Second change attempt')->assertOk();
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, RestaurantOrderChangeRequest::count());

        // Attempting to cancel while change is active returns existing active request
        $cancelAttempt = $this->postCancelRequest('ordered_by_mistake')->assertOk();
        $this->assertSame($first->json('data.id'), $cancelAttempt->json('data.id'));
        $this->assertSame(1, RestaurantOrderChangeRequest::count());
    }

    public function test_rejected_and_resolved_release_active_slot_and_allow_later_new_request(): void
    {
        $owner = $this->staff('owner');

        // 1. Create -> Reject -> New request allowed
        $first = $this->postChangeRequest('Make burger well-done')->json('data');
        $this->actingAs($owner)->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/order-change-requests/' . $first['id'] . '/reject', [
                'rejection_reason' => 'Kitchen is at peak capacity and patties are already seasoned.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejectionReason', 'Kitchen is at peak capacity and patties are already seasoned.');

        $req1 = RestaurantOrderChangeRequest::findOrFail($first['id']);
        $this->assertNull($req1->active_slot);
        $this->assertNotNull($req1->rejected_at);
        $this->assertSame($owner->id, $req1->rejected_by);

        // Later new request allowed
        $second = $this->postCancelRequest('ordered_by_mistake')->assertOk()->json('data');
        $this->assertNotSame($first['id'], $second['id']);

        // 2. Acknowledge -> Resolve -> New request allowed
        $this->actingAs($owner)->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/order-change-requests/' . $second['id'] . '/acknowledge')
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged');

        $this->actingAs($owner)->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/order-change-requests/' . $second['id'] . '/resolve', [
                'resolution_note' => 'Spoke with customer at table.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');

        $req2 = RestaurantOrderChangeRequest::findOrFail($second['id']);
        $this->assertNull($req2->active_slot);
        $this->assertNotNull($req2->acknowledged_at);
        $this->assertNotNull($req2->resolved_at);
        $this->assertSame($owner->id, $req2->resolved_by);

        // Third request allowed
        $third = $this->postChangeRequest('Extra ketchup')->assertOk()->json('data');
        $this->assertNotSame($second['id'], $third['id']);
    }

    public function test_table_hub_exposes_only_current_session_order_requests(): void
    {
        $this->postChangeRequest('Less oil');

        $hub = $this->withHeader('X-Table-Session-Token', $this->token)
            ->getJson('/api/v1/storefront/order-requests/table/session?table_number=07')
            ->assertOk()
            ->assertJsonCount(1, 'data.orderRequests')
            ->assertJsonPath('data.orderRequests.0.customerNote', 'Less oil')
            ->assertJsonPath('data.orderRequests.0.orderId', $this->order->id);
    }

    public function test_owner_manager_and_operator_can_manage_request_lifecycle_and_cross_tenant_is_blocked(): void
    {
        foreach (['owner', 'manager', 'operator'] as $role) {
            $this->order->changeRequests()->delete();
            $created = $this->postChangeRequest('Role test ' . $role)->json('data');
            $staff = $this->staff($role);

            // List active
            $this->actingAs($staff)->withHeader('X-Business-Id', $this->business->id)
                ->getJson('/api/v1/restaurant/order-change-requests')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.tableNumber', '07')
                ->assertJsonPath('data.0.orderNumber', 'OP-1042')
                ->assertJsonPath('data.0.orderStatus', 'preparing');

            // Acknowledge
            $this->actingAs($staff)->withHeader('X-Business-Id', $this->business->id)
                ->postJson('/api/v1/restaurant/order-change-requests/' . $created['id'] . '/acknowledge')
                ->assertOk()
                ->assertJsonPath('data.status', 'acknowledged');

            // Resolve
            $this->actingAs($staff)->withHeader('X-Business-Id', $this->business->id)
                ->postJson('/api/v1/restaurant/order-change-requests/' . $created['id'] . '/resolve')
                ->assertOk()
                ->assertJsonPath('data.status', 'resolved');
        }

        // Cross-tenant blocked
        $otherBusiness = Business::create(['name' => 'Other', 'slug' => 'other', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $outsider = $this->staff('owner', $otherBusiness);

        $this->actingAs($outsider)->withHeader('X-Business-Id', $otherBusiness->id)
            ->getJson('/api/v1/restaurant/order-change-requests')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $activeRequest = $this->postChangeRequest('Cross tenant attempt')->json('data');
        $this->actingAs($outsider)->withHeader('X-Business-Id', $otherBusiness->id)
            ->postJson('/api/v1/restaurant/order-change-requests/' . $activeRequest['id'] . '/resolve')
            ->assertNotFound();
    }

    public function test_resolve_does_not_mutate_order_status_items_total_payment_or_cancel_order(): void
    {
        $created = $this->postCancelRequest('ordered_by_mistake')->json('data');
        $owner = $this->staff('owner');

        $this->actingAs($owner)->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/order-change-requests/' . $created['id'] . '/resolve', [
                'resolution_note' => 'Resolved without cancellation.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');

        $freshOrder = $this->order->fresh(['items']);
        $this->assertSame('preparing', $freshOrder->status);
        $this->assertSame('pending', $freshOrder->payment_status);
        $this->assertSame(1500.0, (float) $freshOrder->total);
        $this->assertSame(1500.0, (float) $freshOrder->subtotal);
        $this->assertCount(1, $freshOrder->items);
        $this->assertSame('Classic Beef Burger', $freshOrder->items->first()->item_name_snapshot);
        $this->assertSame(2, $freshOrder->items->first()->quantity);
        $this->assertNull($freshOrder->cancelled_at);
    }

    private function postChangeRequest(string $note, ?string $token = null, string $table = '07')
    {
        return $this->withHeaders(['X-Table-Session-Token' => $token ?? $this->token])
            ->postJson('/api/v1/storefront/order-requests/table/session/order-requests', [
                'table_number' => $table,
                'order_id' => $this->order->id,
                'type' => 'change_order',
                'customer_note' => $note,
            ]);
    }

    private function postCancelRequest(string $reasonCode, ?string $note = null, ?string $token = null, string $table = '07')
    {
        return $this->withHeaders(['X-Table-Session-Token' => $token ?? $this->token])
            ->postJson('/api/v1/storefront/order-requests/table/session/order-requests', array_filter([
                'table_number' => $table,
                'order_id' => $this->order->id,
                'type' => 'cancel_order',
                'reason_code' => $reasonCode,
                'customer_note' => $note,
            ]));
    }

    private function staff(string $role, ?Business $business = null): User
    {
        $user = User::factory()->create();
        BusinessMember::create([
            'business_id' => ($business ?? $this->business)->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
        ]);
        return $user;
    }
}
