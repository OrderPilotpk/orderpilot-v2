<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Models\BusinessMember;
use App\Models\RestaurantOrder;
use App\Models\RestaurantTableSession;
use App\Models\User;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePlanEntitlementSource;
use Tests\TestCase;

/**
 * table_ordering: new orders and new sessions are refused; an already-open session keeps its hub, waiter/bill requests and
 * order-change requests, and every accepted order can still be completed, cancelled and settled.
 */
class TableOrderingEnforcementTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    private function sessionHeaders(array $order): array
    {
        return ['X-Table-Session-Token' => $order['data']['tableSession']['token'] ?? $order['data']['tableSession']['sessionToken'] ?? ''];
    }

    public function test_monthly_plan_without_table_ordering_refuses_new_orders_and_new_sessions(): void
    {
        $b = $this->restaurant('monthly', ['web_ordering']);

        $this->qrOrder($b)->assertStatus(403)->assertJsonPath('error.code', 'TABLE_ORDERING_UNAVAILABLE');
        $this->postJson("/api/v1/storefront/{$b->slug}/table/session/resolve", ['table_number' => '1', 'table_token' => TableToken::generate($b->id, '1')])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_TABLE_QR');
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertSame(0, RestaurantTableSession::count());
    }

    public function test_monthly_plan_with_table_ordering_takes_table_orders(): void
    {
        $b = $this->restaurant('monthly', ['table_ordering']);

        $this->qrOrder($b)->assertStatus(201);
    }

    public function test_menu_flag_combines_the_entitlement_and_the_owner_setting(): void
    {
        $in = $this->restaurant('monthly', ['table_ordering']);
        $this->getJson("/api/v1/storefront/{$in->slug}/menu")->assertJsonPath('data.restaurant.tableOrderingEnabled', true);

        $off = $this->restaurant('monthly', ['table_ordering'], 'Business', ['table_ordering' => ['enabled' => false, 'tables' => ['1']]]);
        $this->getJson("/api/v1/storefront/{$off->slug}/menu")->assertJsonPath('data.restaurant.tableOrderingEnabled', false);

        $out = $this->restaurant('monthly', ['public_storefront']);
        $this->getJson("/api/v1/storefront/{$out->slug}/menu")->assertJsonPath('data.restaurant.tableOrderingEnabled', false);
    }

    public function test_owner_settings_name_which_layer_refuses(): void
    {
        $owner = fn ($b) => tap(User::factory()->create(), fn ($u) => BusinessMember::create(['business_id' => $b->id, 'user_id' => $u->id, 'role' => 'owner', 'is_active' => true]));

        $notInPlan = $this->restaurant('monthly', []);
        $this->actingAs($owner($notInPlan))->withHeader('X-Business-Id', $notInPlan->id)->getJson('/api/v1/table-ordering/settings')
            ->assertOk()->assertJsonPath('data.unavailable_reason', 'FEATURE_NOT_IN_PLAN');

        $ownerOff = $this->restaurant('monthly', ['table_ordering'], 'Business', ['table_ordering' => ['enabled' => false, 'tables' => ['1']]]);
        $this->actingAs($owner($ownerOff))->withHeader('X-Business-Id', $ownerOff->id)->getJson('/api/v1/table-ordering/settings')
            ->assertOk()->assertJsonPath('data.unavailable_reason', 'OWNER_SETTING_OFF');

        $open = $this->restaurant('monthly', ['table_ordering']);
        $this->actingAs($owner($open))->withHeader('X-Business-Id', $open->id)->getJson('/api/v1/table-ordering/settings')
            ->assertOk()->assertJsonPath('data.unavailable_reason', null);
    }

    public function test_an_open_session_keeps_hub_requests_and_order_changes_but_cannot_order_again(): void
    {
        $b = $this->restaurant('monthly', ['table_ordering']);
        $placed = $this->qrOrder($b)->assertStatus(201)->json();
        $headers = $this->sessionHeaders($placed);
        $this->assertNotSame('', $headers['X-Table-Session-Token'], 'the order response carries the table session credential');
        $orderId = $placed['data']['id'];

        FakePlanEntitlementSource::bind([]);   // the plan no longer includes table_ordering (or anything else)

        $this->getJson("/api/v1/storefront/{$b->slug}/table/session?table_number=1", $headers)->assertOk();
        $this->postJson("/api/v1/storefront/{$b->slug}/table/session/requests", ['table_number' => '1', 'type' => 'request_bill'], $headers)->assertOk();
        $this->postJson("/api/v1/storefront/{$b->slug}/table/session/requests", ['table_number' => '1', 'type' => 'call_waiter', 'reason' => 'general_assistance'], $headers)->assertOk();
        $this->postJson("/api/v1/storefront/{$b->slug}/table/session/order-requests", ['table_number' => '1', 'order_id' => $orderId, 'type' => 'cancel_order', 'reason_code' => 'other'], $headers)->assertOk();

        $this->qrOrder($b, '1', null, $headers)->assertStatus(403)->assertJsonPath('error.code', 'TABLE_ORDERING_UNAVAILABLE');
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_payg_is_unchanged(): void
    {
        $b = $this->restaurant('payg');
        FakePlanEntitlementSource::bind([]);

        $this->assertTrue($b->hasFeature('table_ordering'));
        $this->qrOrder($b)->assertStatus(201);
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertJsonPath('data.restaurant.tableOrderingEnabled', true);
    }

    public function test_legacy_weekly_is_unchanged(): void
    {
        $b = $this->restaurant('legacy', [], 'Business');
        FakePlanEntitlementSource::bind([]);

        $this->assertTrue($b->hasFeature('table_ordering'));
        $this->qrOrder($b)->assertStatus(201);
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertJsonPath('data.restaurant.tableOrderingEnabled', true);
    }
}
