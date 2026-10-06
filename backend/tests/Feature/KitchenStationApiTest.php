<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateKitchenStation;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\KitchenStation;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\RestaurantOrderStatusEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class KitchenStationApiTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private User $manager;
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = $this->business('kds-main');
        $this->owner = User::factory()->create();
        $this->manager = User::factory()->create();
        $this->operator = User::factory()->create();
        foreach ([[$this->owner, 'owner'], [$this->manager, 'manager'], [$this->operator, 'operator']] as [$user, $role]) {
            BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
        }
    }

    public function test_owner_and_manager_can_manage_stations_but_operator_cannot(): void
    {
        $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/kitchen-stations', ['name' => 'Main Kitchen'])->assertCreated();
        $this->actingAs($this->manager)->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/kitchen-stations', ['name' => 'Prep Kitchen'])->assertCreated();
        $this->actingAs($this->operator)->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/kitchen-stations', ['name' => 'Forbidden'])->assertForbidden();
    }

    public function test_pairing_is_one_time_expiring_and_never_stores_raw_secrets(): void
    {
        $station = $this->createStation();
        $pairing = $this->pairingCode($station);
        $this->assertNotSame($pairing, $station->fresh()->pairing_code_digest);

        $response = $this->postJson('/api/v1/kds/pair', ['pairingCode' => $pairing])->assertOk()->assertCookie('orderpilot_kds_token');
        $credential = $this->kdsCookie($response);
        $this->assertSame(['orderpilot_kds_token'], array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies()));
        $fresh = $station->fresh();
        $this->assertNull($fresh->pairing_code_digest);
        $this->assertNotSame($credential, $fresh->credential_hash);
        $this->assertNotNull($fresh->credential_expires_at);

        $this->postJson('/api/v1/kds/pair', ['pairingCode' => $pairing])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PAIRING_CODE');

        $expired = $this->createStation('Expired');
        $this->pairingCode($expired);
        $expired->update(['pairing_expires_at' => now()->subSecond()]);
        $this->postJson('/api/v1/kds/pair', ['pairingCode' => 'INVALID'])
            ->assertStatus(422)->assertJsonPath('error.message', 'Unable to pair this kitchen display.');
        $this->postJson('/api/v1/kds/pair', ['pairingCode' => 'EXPIRED'])
            ->assertStatus(422)->assertJsonPath('error.message', 'Unable to pair this kitchen display.');
        $this->assertArrayNotHasKey('credential', $response->json('data'));
    }

    public function test_kds_session_is_business_bound_safe_and_ignores_client_tenant_overrides(): void
    {
        $other = $this->business('kds-other');
        $station = $this->createStation();
        $credential = $this->pairStation($station);

        $response = $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)
            ->withHeader('X-Business-Id', $other->id)
            ->withHeader('X-Workspace-Id', $other->id)
            ->getJson('/api/v1/kds/session?business_id='.$other->id);
        $response->assertOk()
            ->assertJsonPath('data.business.id', $this->business->id)
            ->assertJsonPath('data.station.id', $station->id);
        $session = $response->json('data');
        $this->assertSame(['station', 'business'], array_keys($session));
        $this->assertSame(['id', 'name', 'active'], array_keys($session['station']));
        $this->assertSame(['id', 'name'], array_keys($session['business']));
        $this->assertArrayNotHasKey('email', $session['business']);
        $this->assertArrayNotHasKey('phone', $session['business']);
        $this->assertArrayNotHasKey('credential', $session['station']);
    }

    public function test_revoke_immediately_invalidates_kds_access(): void
    {
        $station = $this->createStation();
        $credential = $this->pairStation($station);
        $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/kitchen-stations/{$station->id}/revoke")->assertOk();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->getJson('/api/v1/kds/session')->assertUnauthorized();
    }

    public function test_revoked_station_reactivates_only_after_fresh_one_time_pairing(): void
    {
        $station = $this->createStation();
        $oldCredential = $this->pairStation($station);
        $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)->postJson("/api/v1/kitchen-stations/{$station->id}/revoke")->assertOk();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $oldCredential)->getJson('/api/v1/kds/session')->assertUnauthorized();
        $code = $this->pairingCode($station);
        $this->assertNotNull($station->fresh()->revoked_at);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $oldCredential)->getJson('/api/v1/kds/session')->assertUnauthorized();
        $newCredential = $this->kdsCookie($this->postJson('/api/v1/kds/pair', ['pairingCode' => $code])->assertOk());
        $fresh = $station->fresh();
        $this->assertNull($fresh->revoked_at); $this->assertNotSame($oldCredential, $newCredential); $this->assertNull($fresh->pairing_code_digest);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $oldCredential)->getJson('/api/v1/kds/session')->assertUnauthorized();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $newCredential)->getJson('/api/v1/kds/session')->assertOk();
        $this->postJson('/api/v1/kds/pair', ['pairingCode' => $code])->assertStatus(422);
    }

    public function test_invalid_or_expired_repair_code_keeps_station_revoked(): void
    {
        $station = $this->createStation(); $oldCredential = $this->pairStation($station);
        $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)->postJson("/api/v1/kitchen-stations/{$station->id}/revoke")->assertOk();
        $this->postJson('/api/v1/kds/pair', ['pairingCode' => 'INVALID88'])->assertStatus(422);
        $this->assertNotNull($station->fresh()->revoked_at);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $oldCredential)->getJson('/api/v1/kds/session')->assertUnauthorized();
        $code = $this->pairingCode($station); $station->update(['pairing_expires_at' => now()->subSecond()]);
        $this->postJson('/api/v1/kds/pair', ['pairingCode' => $code])->assertStatus(422);
        $this->assertNotNull($station->fresh()->revoked_at);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $oldCredential)->getJson('/api/v1/kds/session')->assertUnauthorized();
    }

    public function test_kds_returns_only_safe_visible_tickets_and_can_advance_canonical_transitions(): void
    {
        $confirmed = $this->order(['status' => 'confirmed', 'order_number' => 'KDS-CONF', 'delivery_address' => 'Private Address', 'payment_receipt_path' => 'secret.jpg']);
        $preparing = $this->order(['status' => 'preparing', 'order_number' => 'KDS-PREP']);
        $ready = $this->order(['status' => 'ready', 'order_number' => 'KDS-READY']);
        $new = $this->order(['status' => 'new', 'order_number' => 'KDS-NEW']);
        $this->order(['status' => 'pending', 'order_number' => 'KDS-PENDING']);
        $this->order(['status' => 'completed', 'order_number' => 'KDS-COMPLETE']);
        $this->order(['status' => 'cancelled', 'order_number' => 'KDS-CANCEL']);
        $this->order(['status' => 'confirmed', 'payment_status' => 'verification_pending', 'order_number' => 'KDS-HELD']);
        $credential = $this->pairStation($this->createStation());

        $response = $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->getJson('/api/v1/kds/orders')->assertOk();
        $numbers = collect($response->json('data'))->pluck('orderNumber')->all();
        sort($numbers);
        $this->assertSame(['KDS-CONF', 'KDS-PREP', 'KDS-READY'], $numbers);
        $ticket = collect($response->json('data'))->firstWhere('orderNumber', 'KDS-CONF');
        foreach (['customerPhone', 'customerEmail', 'deliveryAddress', 'paymentMethod', 'paymentStatus', 'paymentReceiptPath', 'total', 'subtotal', 'deliveryFee', 'discount', 'commercialBilling', 'conversation', 'chat'] as $field) {
            $this->assertArrayNotHasKey($field, $ticket);
        }

        $station = KitchenStation::first();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->postJson("/api/v1/kds/orders/{$confirmed->id}/start-preparing")->assertOk()->assertJsonPath('data.status', 'preparing');
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->postJson("/api/v1/kds/orders/{$confirmed->id}/mark-ready")->assertOk()->assertJsonPath('data.status', 'ready');
        $events = RestaurantOrderStatusEvent::where('order_id', $confirmed->id)->orderBy('created_at')->get();
        $this->assertSame(['start_preparing', 'mark_ready'], $events->pluck('action')->all());
        foreach ($events as $event) {
            $this->assertSame('kitchen_station', $event->actor_type);
            $this->assertNull($event->actor_id);
            $this->assertSame($station->id, $event->metadata['station_id']);
            $this->assertSame($station->name, $event->metadata['station_name']);
        }

        $skipReady = $this->order(['status' => 'confirmed', 'order_number' => 'KDS-SKIP-READY']);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->postJson("/api/v1/kds/orders/{$new->id}/start-preparing")->assertStatus(422);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->postJson("/api/v1/kds/orders/{$skipReady->id}/mark-ready")->assertStatus(422);
    }

    public function test_kds_cannot_use_dashboard_or_disallowed_kds_operations(): void
    {
        $order = $this->order(['status' => 'ready']);
        $credential = $this->pairStation($this->createStation());
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->getJson('/api/v1/orders')->assertUnauthorized();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->postJson("/api/v1/kds/orders/{$order->id}/complete")->assertNotFound();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->postJson("/api/v1/kds/orders/{$order->id}/cancel")->assertNotFound();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->postJson("/api/v1/kds/orders/{$order->id}/verify-payment")->assertNotFound();
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->postJson("/api/v1/kds/orders/{$order->id}/settle-cash")->assertNotFound();
    }

    public function test_station_middleware_accepts_a_synthetic_request_cookie(): void
    {
        $station = $this->createStation();
        $credential = $this->pairStation($station);
        $request = Request::create('/api/v1/kds/session', 'GET', [], ['orderpilot_kds_token' => $credential]);

        $response = app(AuthenticateKitchenStation::class)->handle($request, fn (Request $request) => response()->json([
            'station_present' => $request->attributes->has('kitchen_station'),
            'business_present' => $request->attributes->has('business'),
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['station_present']);
        $this->assertTrue($response->getData(true)['business_present']);
    }

    public function test_invalid_and_expired_kds_credentials_are_rejected(): void
    {
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', 'invalid')
            ->getJson('/api/v1/kds/session')->assertUnauthorized();

        $station = $this->createStation();
        $credential = $this->pairStation($station);
        $station->update(['credential_expires_at' => now()->subSecond()]);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)
            ->getJson('/api/v1/kds/session')->assertUnauthorized();
    }

    public function test_cross_business_station_management_and_order_access_are_blocked(): void
    {
        $other = $this->business('kds-other');
        $foreignStation = KitchenStation::create(['business_id' => $other->id, 'name' => 'Other Kitchen']);
        $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/kitchen-stations/{$foreignStation->id}/revoke")->assertNotFound();

        $foreignOrder = $this->foreignOrder($other);
        $credential = $this->pairStation($this->createStation());
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)
            ->getJson('/api/v1/kds/orders')->assertOk()->assertJsonMissing(['id' => $foreignOrder->id]);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)
            ->postJson("/api/v1/kds/orders/{$foreignOrder->id}/start-preparing")->assertNotFound();
        $this->assertSame('confirmed', $foreignOrder->fresh()->status);
    }

    public function test_pairing_code_rotation_and_pairing_throttle_are_enforced(): void
    {
        $station = $this->createStation();
        $oldCode = $this->pairingCode($station);
        $newCode = $this->pairingCode($station);
        $this->assertNotSame($oldCode, $newCode);
        $this->postJson('/api/v1/kds/pair', ['pairingCode' => $oldCode])->assertStatus(422);
        $this->postJson('/api/v1/kds/pair', ['pairingCode' => $newCode])->assertOk();

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $this->postJson('/api/v1/kds/pair', ['pairingCode' => 'INVALID'])->assertStatus(422);
        }
        $this->postJson('/api/v1/kds/pair', ['pairingCode' => 'INVALID'])->assertStatus(429);
    }

    public function test_last_seen_updates_are_throttled(): void
    {
        $station = $this->createStation();
        $credential = $this->pairStation($station);
        $recent = now()->subSeconds(30)->startOfSecond();
        $station->update(['last_seen_at' => $recent]);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->getJson('/api/v1/kds/session')->assertOk();
        $this->assertSame($recent->toDateTimeString(), $station->fresh()->last_seen_at->toDateTimeString());

        $stale = now()->subSeconds(61)->startOfSecond();
        $station->update(['last_seen_at' => $stale]);
        $this->withCredentials()->withUnencryptedCookie('orderpilot_kds_token', $credential)->getJson('/api/v1/kds/session')->assertOk();
        $this->assertTrue($station->fresh()->last_seen_at->greaterThan($stale));
    }

    private function business(string $slug): Business
    {
        return Business::create(['name' => $slug, 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
    }

    private function createStation(string $name = 'Main Kitchen'): KitchenStation
    {
        return KitchenStation::create(['business_id' => $this->business->id, 'name' => $name, 'created_by' => $this->owner->id]);
    }

    private function pairingCode(KitchenStation $station): string
    {
        return $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/kitchen-stations/{$station->id}/pairing-code")
            ->assertOk()->json('data.pairingCode');
    }

    private function pairStation(KitchenStation $station): string
    {
        $credential = $this->kdsCookie($this->postJson('/api/v1/kds/pair', ['pairingCode' => $this->pairingCode($station)])->assertOk());
        $this->assertSame(app(\App\Services\KitchenStationCredentialService::class)->digest($credential), $station->fresh()->credential_hash);
        return $credential;
    }

    private function kdsCookie($response): string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'orderpilot_kds_token') {
                return $cookie->getValue();
            }
        }
        $this->fail('KDS cookie was not set.');
    }

    private function order(array $attributes = []): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Private Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create(array_merge([
            'business_id' => $this->business->id, 'customer_id' => $customer->id, 'order_number' => 'KDS-'.random_int(1000, 9999),
            'status' => 'confirmed', 'fulfillment_type' => 'dine_in', 'table_number' => '5', 'subtotal' => 500, 'delivery_fee' => 0,
            'discount' => 0, 'total' => 500, 'payment_method' => 'cod', 'payment_status' => 'pending', 'placed_at' => now(),
        ], $attributes));
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Burger', 'unit_price' => 500, 'quantity' => 1, 'line_total' => 500]);
        return $order;
    }

    private function foreignOrder(Business $business): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Other Customer', 'phone' => '+923009999999']);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'KDS-FOREIGN',
            'status' => 'confirmed', 'fulfillment_type' => 'dine_in', 'subtotal' => 500, 'delivery_fee' => 0,
            'discount' => 0, 'total' => 500, 'payment_method' => 'cod', 'payment_status' => 'pending', 'placed_at' => now(),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Foreign Burger', 'unit_price' => 500, 'quantity' => 1, 'line_total' => 500]);
        return $order;
    }
}
