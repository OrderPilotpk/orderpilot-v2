<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantTableServiceRequest;
use App\Models\RestaurantTableSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantTableServiceRequestTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private RestaurantTableSession $session;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create(['name' => 'Requests', 'slug' => 'requests', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $this->token = bin2hex(random_bytes(32));
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Guest', 'phone' => '+923001234567']);
        $this->session = RestaurantTableSession::create(['business_id' => $this->business->id, 'table_number' => '07', 'primary_customer_id' => $customer->id, 'status' => 'active', 'active_slot' => 1, 'session_token_hash' => hash('sha256', $this->token), 'encrypted_session_token' => encrypt($this->token), 'opened_at' => now(), 'last_activity_at' => now()]);
    }

    public function test_session_authorized_requests_are_deduplicated_and_visible_only_to_the_same_session(): void
    {
        $first = $this->request('call_waiter', 'water_cutlery')->assertOk()->assertJsonPath('data.status', 'requested');
        $this->request('call_waiter', 'water_cutlery')->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->request('request_bill')->assertOk();
        $this->assertSame(2, RestaurantTableServiceRequest::count());
        $this->hub()->assertOk()->assertJsonCount(2, 'data.requests')->assertJsonPath('data.requests.0.reason', 'water_cutlery');

        $this->request('call_waiter', 'other', str_repeat('x', 64))->assertNotFound();
        $this->request('call_waiter', 'other', $this->token, '08')->assertNotFound();
        $this->session->update(['status' => 'closed', 'active_slot' => null]);
        $this->request('request_bill')->assertNotFound();
    }

    public function test_resolving_releases_active_slot_without_affecting_session_or_orders(): void
    {
        $created = $this->request('request_bill')->json('data');
        $order = RestaurantOrder::create(['business_id' => $this->business->id, 'customer_id' => $this->session->primary_customer_id, 'table_session_id' => $this->session->id, 'order_number' => 'OP-REQUEST', 'status' => 'new', 'fulfillment_type' => 'dine_in', 'table_number' => '07', 'subtotal' => 500, 'delivery_fee' => 0, 'discount' => 0, 'total' => 500, 'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'qr_menu', 'placed_at' => now()]);
        $owner = $this->staff('owner');
        $this->actingAs($owner)->withHeader('X-Business-Id', $this->business->id)->postJson('/api/v1/restaurant/table-requests/'.$created['id'].'/acknowledge')->assertOk()->assertJsonPath('data.status', 'acknowledged');
        $this->actingAs($owner)->withHeader('X-Business-Id', $this->business->id)->postJson('/api/v1/restaurant/table-requests/'.$created['id'].'/resolve')->assertOk()->assertJsonPath('data.status', 'resolved');
        $record = RestaurantTableServiceRequest::findOrFail($created['id']);
        $this->assertNull($record->active_slot); $this->assertNotNull($record->acknowledged_at); $this->assertNotNull($record->resolved_at);
        $this->assertSame('active', $this->session->fresh()->status); $this->assertSame('new', $order->fresh()->status); $this->assertSame('pending', $order->fresh()->payment_status);
        $this->request('request_bill')->assertOk();
    }

    public function test_owner_manager_and_operator_can_manage_only_their_tenant_requests(): void
    {
        foreach (['owner', 'manager', 'operator'] as $role) {
            $request = $this->request('call_waiter', 'general_assistance')->assertOk()->json('data');
            $staff = $this->staff($role);
            $this->actingAs($staff)->withHeader('X-Business-Id', $this->business->id)->getJson('/api/v1/restaurant/table-requests')->assertOk()->assertJsonCount(1, 'data');
            $this->actingAs($staff)->withHeader('X-Business-Id', $this->business->id)->postJson('/api/v1/restaurant/table-requests/'.$request['id'].'/acknowledge')->assertOk();
            $this->actingAs($staff)->withHeader('X-Business-Id', $this->business->id)->postJson('/api/v1/restaurant/table-requests/'.$request['id'].'/resolve')->assertOk()->assertJsonPath('data.status', 'resolved');
        }
        $other = Business::create(['name' => 'Other', 'slug' => 'other', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $outsider = $this->staff('owner', $other);
        $this->actingAs($outsider)->withHeader('X-Business-Id', $other->id)->getJson('/api/v1/restaurant/table-requests')->assertOk()->assertJsonCount(0, 'data');
        $foreignRequest = RestaurantTableServiceRequest::withoutGlobalScopes()->where('business_id', $this->business->id)->latest()->firstOrFail();
        $this->actingAs($outsider)->withHeader('X-Business-Id', $other->id)->postJson('/api/v1/restaurant/table-requests/'.$foreignRequest->id.'/resolve')->assertNotFound();
    }

    private function request(string $type, ?string $reason = null, ?string $token = null, string $table = '07') { return $this->withHeaders(['X-Table-Session-Token' => $token ?? $this->token])->postJson('/api/v1/storefront/requests/table/session/requests', array_filter(['table_number' => $table, 'type' => $type, 'reason' => $reason])); }
    private function hub() { return $this->withHeader('X-Table-Session-Token', $this->token)->getJson('/api/v1/storefront/requests/table/session?table_number=07'); }
    private function staff(string $role, ?Business $business = null): User { $user = User::factory()->create(); BusinessMember::create(['business_id' => ($business ?? $this->business)->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]); return $user; }
}
