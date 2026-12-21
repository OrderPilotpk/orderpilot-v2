<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\RestaurantTableSessionService;
use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantTableSession;
use App\Support\TableToken;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantTableSessionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private MenuItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Session Restaurant', 'slug' => 'session-restaurant', 'type' => 'restaurant',
            'is_active' => true, 'plan' => 'Business',
            'metadata' => ['table_ordering' => [
                'enabled' => true, 'tables' => ['07', '08'],
                'require_customer_name' => true, 'require_customer_phone' => true,
            ]],
        ]);
        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Menu']);
        $this->item = MenuItem::create([
            'business_id' => $this->business->id, 'category_id' => $category->id,
            'name' => 'Burger', 'price' => 500, 'is_available' => true,
        ]);
    }

    public function test_first_table_qr_order_creates_linked_new_session_with_secure_credential(): void
    {
        $response = $this->placeOrder()->assertCreated()
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.tableSession.tableNumber', '07')
            ->assertJsonPath('data.tableSession.status', 'active');

        $token = $response->json('data.tableSession.token');
        $order = RestaurantOrder::findOrFail($response->json('data.id'));
        $session = RestaurantTableSession::findOrFail($order->table_session_id);
        $this->assertSame('new', $order->status);
        $this->assertSame(1, RestaurantTableSession::where('business_id', $this->business->id)->where('table_number', '07')->count());
        $this->assertSame($session->id, $response->json('data.tableSession.id'));
        $this->assertSame(hash('sha256', $token), $session->getRawOriginal('session_token_hash'));
        $this->assertNotSame($token, $session->getRawOriginal('encrypted_session_token'));
        $this->assertStringNotContainsString($token, $session->getRawOriginal('encrypted_session_token'));
    }

    public function test_idempotent_retry_returns_same_order_session_and_credential(): void
    {
        $first = $this->placeOrder(['idempotency_key' => 'session-first-order'])->assertCreated();
        $retry = $this->placeOrder(['idempotency_key' => 'session-first-order'])->assertOk();

        $this->assertSame($first->json('data.id'), $retry->json('data.id'));
        $this->assertSame($first->json('data.tableSession.id'), $retry->json('data.tableSession.id'));
        $this->assertSame($first->json('data.tableSession.token'), $retry->json('data.tableSession.token'));
        $this->assertSame(1, RestaurantOrder::count());
        $this->assertSame(1, RestaurantTableSession::count());
    }

    public function test_active_session_requires_its_credential_and_allows_second_new_order(): void
    {
        $first = $this->placeOrder()->assertCreated();
        $token = $first->json('data.tableSession.token');

        $this->placeOrder(['idempotency_key' => 'blocked'])->assertStatus(409)
            ->assertJsonPath('error.code', 'TABLE_SESSION_ACTIVE_REQUIRES_RESUME');
        $this->placeOrder(['idempotency_key' => 'wrong'], ['X-Table-Session-Token' => str_repeat('a', 64)])
            ->assertStatus(403)->assertJsonPath('error.code', 'TABLE_SESSION_INVALID');

        $second = $this->placeOrder(['idempotency_key' => 'second'], ['X-Table-Session-Token' => $token])->assertCreated();
        $this->assertSame($first->json('data.tableSession.id'), $second->json('data.tableSession.id'));
        $this->assertSame('new', RestaurantOrder::findOrFail($second->json('data.id'))->status);

        $this->placeOrder(['table_number' => '08', 'idempotency_key' => 'table-eight'])->assertCreated();
        $this->placeOrder(['table_number' => '08', 'idempotency_key' => 'wrong-table'], ['X-Table-Session-Token' => $token])
            ->assertStatus(403)->assertJsonPath('error.code', 'TABLE_SESSION_INVALID');

        $session = RestaurantTableSession::findOrFail($first->json('data.tableSession.id'));
        $this->assertFalse(app(RestaurantTableSessionService::class)->validateCredential($session, $token, 'other-business', '07'));
    }

    public function test_session_resolution_reveals_no_private_data_without_valid_credential_and_rejects_closed_sessions(): void
    {
        $this->resolve('08')->assertOk()->assertJsonPath('data.state', 'available');

        $first = $this->placeOrder()->assertCreated();
        $token = $first->json('data.tableSession.token');
        $this->resolve('07')->assertOk()
            ->assertJsonPath('data.state', 'active_requires_recovery')
            ->assertJsonMissingPath('data.session');
        $this->resolve('07', ['X-Table-Session-Token' => $token])->assertOk()
            ->assertJsonPath('data.state', 'active_authorized')
            ->assertJsonPath('data.session.id', $first->json('data.tableSession.id'));

        $session = RestaurantTableSession::findOrFail($first->json('data.tableSession.id'));
        $session->update(['status' => 'closed', 'active_slot' => null, 'closed_at' => now()]);
        $this->assertFalse(app(RestaurantTableSessionService::class)->validateCredential($session->fresh(), $token, $this->business->id, '07'));
    }

    public function test_database_allows_only_one_active_session_per_table(): void
    {
        RestaurantTableSession::create($this->sessionAttributes('07'));
        $this->expectException(QueryException::class);
        RestaurantTableSession::create($this->sessionAttributes('07'));
    }

    public function test_table_hub_requires_authorized_active_session_and_returns_only_safe_session_orders(): void
    {
        $first = $this->placeOrder()->assertCreated();
        $token = $first->json('data.tableSession.token');
        $session = RestaurantTableSession::findOrFail($first->json('data.tableSession.id'));
        $customerId = RestaurantOrder::findOrFail($first->json('data.id'))->customer_id;

        $historical = RestaurantTableSession::create(array_merge($this->sessionAttributes('07'), [
            'status' => 'closed', 'active_slot' => null, 'closed_at' => now(),
        ]));
        RestaurantOrder::create([
            'business_id' => $this->business->id, 'table_session_id' => $historical->id,
            'customer_id' => $customerId,
            'order_number' => 'OP-HISTORICAL', 'status' => 'completed', 'fulfillment_type' => 'dine_in',
            'table_number' => '07', 'subtotal' => 100, 'delivery_fee' => 0, 'discount' => 0, 'total' => 100,
            'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'qr_menu', 'placed_at' => now(),
        ]);
        RestaurantOrder::create([
            'business_id' => $this->business->id, 'customer_id' => $customerId, 'order_number' => 'OP-LEGACY', 'status' => 'completed',
            'fulfillment_type' => 'dine_in', 'table_number' => '07', 'subtotal' => 100, 'delivery_fee' => 0,
            'discount' => 0, 'total' => 100, 'payment_method' => 'cod', 'payment_status' => 'paid',
            'source' => 'qr_menu', 'placed_at' => now(),
        ]);

        $this->hub('07')->assertNotFound();
        $this->hub('07', ['X-Table-Session-Token' => str_repeat('b', 64)])->assertNotFound();
        $this->hub('07', ['X-Table-Session-Token' => $token])->assertOk()
            ->assertJsonPath('data.session.id', $session->id)
            ->assertJsonCount(1, 'data.orders')
            ->assertJsonPath('data.orders.0.id', $first->json('data.id'))
            ->assertJsonPath('data.orders.0.paymentMethod', 'pay_at_table')
            ->assertJsonMissingPath('data.session.token')
            ->assertJsonMissingPath('data.session.session_token_hash')
            ->assertJsonMissingPath('data.orders.0.customerId')
            ->assertJsonMissingPath('data.orders.0.paymentReceiptPath');

        $session->update(['status' => 'closed', 'active_slot' => null, 'closed_at' => now()]);
        $this->hub('07', ['X-Table-Session-Token' => $token])->assertNotFound();
    }

    public function test_first_and_supplemental_order_authorization_modes_remain_separate_and_secure(): void
    {
        $this->placeOrder(['table_token' => null])->assertStatus(403)->assertJsonPath('error.code', 'INVALID_TOKEN');
        $this->placeOrder(['customer_name' => null])->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_NAME_REQUIRED');
        $this->placeOrder(['customer_phone' => null])->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_PHONE_REQUIRED');

        $first = $this->placeOrder(['idempotency_key' => 'first-mode'])->assertCreated()->assertJsonPath('data.status', 'new');
        $token = $first->json('data.tableSession.token');
        $firstOrder = RestaurantOrder::findOrFail($first->json('data.id'));
        $supplementalPayload = [
            'table_token' => null, 'customer_name' => null, 'customer_phone' => null,
            'payment_method' => 'bank_transfer', 'idempotency_key' => 'supplemental-order',
        ];

        $additional = $this->placeOrder($supplementalPayload, ['X-Table-Session-Token' => $token])
            ->assertCreated()->assertJsonPath('data.status', 'new');
        $additionalOrder = RestaurantOrder::findOrFail($additional->json('data.id'));
        $this->assertSame($firstOrder->table_session_id, $additionalOrder->table_session_id);
        $this->assertSame($firstOrder->customer_id, $additionalOrder->customer_id);
        $this->assertSame('dine_in', $additionalOrder->fulfillment_type);
        $this->assertSame('cod', $additionalOrder->payment_method);
        $this->assertSame('pending', $additionalOrder->payment_status);

        $retry = $this->placeOrder($supplementalPayload, ['X-Table-Session-Token' => $token])->assertOk();
        $this->assertSame($additional->json('data.id'), $retry->json('data.id'));
        $this->assertSame(2, RestaurantOrder::where('table_session_id', $firstOrder->table_session_id)->count());

        $this->placeOrder(array_merge($supplementalPayload, [
            'idempotency_key' => 'wrong-price',
            'items' => [['menu_item_id' => $this->item->id, 'quantity' => 1, 'expected_unit_price' => 999]],
        ]), ['X-Table-Session-Token' => $token])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->placeOrder(array_merge($supplementalPayload, ['idempotency_key' => 'wrong-token']), ['X-Table-Session-Token' => str_repeat('c', 64)])
            ->assertStatus(403)->assertJsonPath('error.code', 'TABLE_SESSION_INVALID');

        $tableEight = $this->placeOrder(['table_number' => '08', 'idempotency_key' => 'table-eight-first'])->assertCreated();
        $this->placeOrder(array_merge($supplementalPayload, ['idempotency_key' => 'cross-table']), ['X-Table-Session-Token' => $tableEight->json('data.tableSession.token')])
            ->assertStatus(403)->assertJsonPath('error.code', 'TABLE_SESSION_INVALID');

        RestaurantTableSession::findOrFail($firstOrder->table_session_id)->update(['status' => 'closed', 'active_slot' => null, 'closed_at' => now()]);
        $this->placeOrder(array_merge($supplementalPayload, ['idempotency_key' => 'closed']), ['X-Table-Session-Token' => $token])
            ->assertStatus(403)->assertJsonPath('error.code', 'TABLE_SESSION_INVALID');
    }

    public function test_a_visit_whose_only_order_was_rejected_no_longer_blocks_the_table(): void
    {
        $first = $this->placeOrder(['idempotency_key' => 'party-a'])->assertCreated();
        $oldSessionId = $first->json('data.tableSession.id');
        $oldToken = $first->json('data.tableSession.token');
        app(\App\Domain\Restaurant\Services\RestaurantOrderActionService::class)
            ->cancel(RestaurantOrder::findOrFail($first->json('data.id')), 'Item not available');

        // The next party sees a free table and orders; the empty visit is closed and its old credential stops working.
        $this->resolve('07')->assertOk()->assertJsonPath('data.state', 'available');
        $second = $this->placeOrder(['idempotency_key' => 'party-b'])->assertCreated();
        $this->assertNotSame($oldSessionId, $second->json('data.tableSession.id'));

        $old = RestaurantTableSession::findOrFail($oldSessionId);
        $this->assertSame('closed', $old->status);
        $this->assertNull($old->active_slot);
        $this->assertNotNull($old->closed_at);
        $this->assertFalse(app(RestaurantTableSessionService::class)->validateCredential($old, $oldToken, $this->business->id, '07'));
        $this->assertSame('cancelled', RestaurantOrder::findOrFail($first->json('data.id'))->status);
    }

    public function test_a_visit_with_any_live_order_still_blocks_the_table(): void
    {
        $first = $this->placeOrder(['idempotency_key' => 'live-a'])->assertCreated();
        $token = $first->json('data.tableSession.token');
        $this->placeOrder(['idempotency_key' => 'live-a2'], ['X-Table-Session-Token' => $token])->assertCreated();
        app(\App\Domain\Restaurant\Services\RestaurantOrderActionService::class)
            ->cancel(RestaurantOrder::findOrFail($first->json('data.id')), 'Item not available');

        $this->resolve('07', ['X-Table-Session-Token' => ''])->assertOk()->assertJsonPath('data.state', 'active_requires_recovery');
        $this->placeOrder(['idempotency_key' => 'live-b'])->assertStatus(409)
            ->assertJsonPath('error.code', 'TABLE_SESSION_ACTIVE_REQUIRES_RESUME');
        $this->assertSame('active', RestaurantTableSession::findOrFail($first->json('data.tableSession.id'))->status);
    }

    public function test_the_guest_sees_the_preset_reject_reason_but_never_a_free_text_staff_note(): void
    {
        $actions = app(\App\Domain\Restaurant\Services\RestaurantOrderActionService::class);
        $first = $this->placeOrder(['idempotency_key' => 'reason-a'])->assertCreated();
        $token = $first->json('data.tableSession.token');
        $second = $this->placeOrder(['idempotency_key' => 'reason-b'], ['X-Table-Session-Token' => $token])->assertCreated();
        $actions->cancel(RestaurantOrder::findOrFail($first->json('data.id')), 'too busy right now');
        $actions->cancel(RestaurantOrder::findOrFail($second->json('data.id')), 'Guest 0300-1234567 was rude');

        $status = fn ($order) => $this->withHeaders(['X-Order-Tracking-Token' => $order->json('data.trackingToken')])
            ->getJson('/api/v1/storefront/orders/'.$order->json('data.id').'/status')->assertOk();
        $status($first)->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancellationReason', 'Too busy right now');
        $status($second)->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancellationReason', null);

        $hub = collect($this->hub('07', ['X-Table-Session-Token' => $token])->assertOk()->json('data.orders'))->keyBy('id');
        $this->assertSame('Too busy right now', $hub[$first->json('data.id')]['cancellationReason']);
        $this->assertNull($hub[$second->json('data.id')]['cancellationReason']);
    }

    private function placeOrder(array $overrides = [], array $headers = [])
    {
        $payload = array_merge([
            'table_number' => '07',
            'table_token' => TableToken::generate($this->business->id, '07'),
            'customer_name' => 'Table Guest', 'customer_phone' => '+923001234567',
            'payment_method' => 'cod',
            'items' => [['menu_item_id' => $this->item->id, 'quantity' => 1]],
        ], $overrides);
        if (! array_key_exists('table_token', $overrides)) {
            $payload['table_token'] = TableToken::generate($this->business->id, $payload['table_number']);
        }

        return $this->withHeaders(array_merge(['X-Table-Session-Token' => ''], $headers))
            ->postJson('/api/v1/storefront/'.$this->business->slug.'/orders', $payload);
    }

    private function resolve(string $table, array $headers = [])
    {
        return $this->withHeaders($headers)->postJson('/api/v1/storefront/'.$this->business->slug.'/table/session/resolve', [
            'table_number' => $table,
            'table_token' => TableToken::generate($this->business->id, $table),
        ]);
    }

    private function hub(string $table, array $headers = [])
    {
        return $this->withHeaders($headers)->getJson('/api/v1/storefront/'.$this->business->slug.'/table/session?table_number='.$table);
    }

    private function sessionAttributes(string $table): array
    {
        $token = bin2hex(random_bytes(32));
        return [
            'business_id' => $this->business->id, 'table_number' => $table, 'status' => 'active', 'active_slot' => 1,
            'session_token_hash' => hash('sha256', $token), 'encrypted_session_token' => encrypt($token),
            'opened_at' => now(), 'last_activity_at' => now(),
        ];
    }
}
