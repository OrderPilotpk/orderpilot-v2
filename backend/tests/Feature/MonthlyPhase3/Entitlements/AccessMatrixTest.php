<?php

namespace Tests\Feature\MonthlyPhase3\Entitlements;

use App\Models\RestaurantOrder;
use App\Models\RestaurantTableSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Spec §10.3 access matrix with the real subscription states: what stops after expiry (new orders on every channel, AI automation) and what never does
 * (login, dashboard, billing, human inbox, existing-order fulfilment and settlement, public menus). Suspension always wins.
 */
class AccessMatrixTest extends TestCase
{
    use EntitlementFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setGrace(72);
    }

    private function manualOrder($api, $b)
    {
        return $api->postJson('/api/v1/restaurant/orders', [
            'customer_name' => 'Walk-in', 'customer_phone' => '+923001112233', 'fulfillment_type' => 'pickup', 'payment_method' => 'cod',
            'items' => [['menu_item_id' => $this->menuItemId($b), 'name' => 'House Karahi', 'price' => 1500, 'quantity' => 1]],
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function entitledStates(): array
    {
        return ['trialing' => ['trialing'], 'active' => ['active'], 'grace' => ['grace']];
    }

    /** @return array<string, array{0: string}> */
    public static function inactiveStates(): array
    {
        return ['expired' => ['expired'], 'cancelled' => ['cancelled']];
    }

    /** @dataProvider entitledStates */
    public function test_new_orders_and_ai_work_in_trialing_active_and_grace(string $state): void
    {
        $b = $this->subscribed($state);
        $owner = $this->ownerOf($b);
        $api = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id);

        $this->webOrder($b)->assertStatus(201);
        $this->qrOrder($b)->assertStatus(201);
        $this->manualOrder($api, $b)->assertSuccessful();
        $this->assertTrue($b->fresh()->isAiEnabled());
        $this->assertTrue($b->fresh()->hasFeature('order_placement'));
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertOk()->assertJsonPath('data.restaurant.onlineOrdering.web', true)->assertJsonPath('data.restaurant.onlineOrdering.tableQr', true);
    }

    /** @dataProvider inactiveStates */
    public function test_after_expiry_every_new_order_channel_and_the_ai_stop(string $state): void
    {
        $b = $this->subscribed($state);
        $owner = $this->ownerOf($b);
        $api = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id);

        $this->webOrder($b)->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED');
        $this->qrOrder($b)->assertStatus(403);
        $this->manualOrder($api, $b)->assertStatus(403)->assertJsonPath('error.code', 'SUBSCRIPTION_INACTIVE');
        $this->postJson("/api/v1/storefront/{$b->slug}/table/session/resolve", ['table_number' => '1', 'table_token' => \App\Support\TableToken::generate($b->id, '1')])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_TABLE_QR');
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertFalse($b->fresh()->isAiEnabled());
        $this->assertFalse($b->fresh()->hasFeature('order_placement'));
    }

    /** @dataProvider inactiveStates */
    public function test_after_expiry_login_billing_dashboard_inbox_and_the_public_menu_stay_open(string $state): void
    {
        $b = $this->subscribed($state);
        $owner = $this->ownerOf($b);
        $api = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id);

        $me = $api->getJson('/api/v1/auth/me')->assertOk();                                                                                // never a login trap
        $me->assertJsonPath('data.businesses.0.access.reason_code', 'SUBSCRIPTION_INACTIVE')->assertJsonPath('data.businesses.0.access.paid_features_restricted', true);
        $api->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.subscription.state', $state);
        $api->getJson('/api/v1/billing/access')->assertOk();
        $api->getJson('/api/v1/conversations')->assertOk();                                                                                 // the human inbox
        $api->getJson('/api/v1/restaurant/orders')->assertOk();                                                                             // existing orders stay visible
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertOk()                                                                  // the menu is public and readable
            ->assertJsonPath('data.restaurant.onlineOrdering.web', false)->assertJsonPath('data.restaurant.onlineOrdering.tableQr', false)
            ->assertJsonPath('data.restaurant.onlineOrdering.pausedMessage', fn ($m) => is_string($m) && $m !== '');
        $this->assertTrue(app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class)->canUseDashboard($b->fresh()));
        $this->assertTrue(app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class)->canUseStorefront($b->fresh()));
    }

    public function test_accepted_orders_are_fulfilled_and_settled_after_the_subscription_expires(): void
    {
        $b = $this->subscribed('active');
        $owner = $this->ownerOf($b);
        $web = $this->webOrder($b)->assertStatus(201)->json('data.id');
        $placed = $this->qrOrder($b)->assertStatus(201);
        $table = $placed->json('data.id');
        $headers = ['X-Table-Session-Token' => $placed->json('data.tableSession.token') ?? $placed->json('data.tableSession.sessionToken') ?? ''];

        $this->travelTo(CarbonImmutable::now()->addMonths(3));                                                                             // long expired
        $this->assertFalse($b->fresh()->hasFeature('web_ordering'));
        $api = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id);

        foreach (['confirm', 'start-preparing', 'mark-ready', 'complete'] as $step) {
            $api->postJson("/api/v1/restaurant/orders/{$web}/{$step}")->assertSuccessful();
        }
        $this->assertSame('completed', RestaurantOrder::findOrFail($web)->status);

        // The open table session keeps its hub and requests, so the guests can still settle, but cannot order again.
        $this->getJson("/api/v1/storefront/{$b->slug}/table/session?table_number=1", $headers)->assertOk();
        $this->postJson("/api/v1/storefront/{$b->slug}/table/session/requests", ['table_number' => '1', 'type' => 'request_bill'], $headers)->assertOk();
        $this->qrOrder($b, '1', 'again', $headers)->assertStatus(403);
        $session = RestaurantTableSession::firstOrFail();
        foreach (['confirm', 'start-preparing', 'mark-ready'] as $step) {
            $api->postJson("/api/v1/restaurant/orders/{$table}/{$step}")->assertSuccessful();
        }
        $api->postJson("/api/v1/restaurant/table-sessions/{$session->id}/settle-and-close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame('completed', RestaurantOrder::findOrFail($table)->status);
    }

    public function test_a_retry_of_an_accepted_web_order_is_idempotent_after_expiry(): void
    {
        $b = $this->subscribed('active');
        $this->webOrder($b, 'same-key')->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addMonths(3));
        $this->webOrder($b, 'same-key')->assertStatus(200);
        $this->webOrder($b, 'new-key')->assertStatus(403);
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_historical_analytics_stay_readable_read_only_after_expiry_but_live_use_does_not(): void
    {
        $b = $this->subscribed('active', ['ai_bot', 'analytics', 'knowledge_faqs']);
        $owner = $this->ownerOf($b);
        $api = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id);
        $api->getJson('/api/v1/restaurant/analytics')->assertOk();

        $this->travelTo(CarbonImmutable::now()->addMonths(3));
        $api->getJson('/api/v1/restaurant/analytics')->assertOk();                                                                          // history: read-only
        $api->getJson('/api/v1/knowledge/sources')->assertOk();                                                                             // sources stay readable
        $api->postJson('/api/v1/knowledge/faqs', ['question' => 'Open?', 'answer' => 'Yes'])->assertStatus(403)->assertJsonPath('error.code', 'FEATURE_NOT_ENTITLED');   // not writable
        $this->assertFalse($b->fresh()->hasFeature('knowledge_faqs'), 'AI use of the data stops');
    }

    public function test_a_plan_without_analytics_never_gets_the_history_exception(): void
    {
        $b = $this->subscribed('expired', ['ai_bot']);
        $owner = $this->ownerOf($b);
        $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/restaurant/analytics')->assertStatus(403);
    }

    public function test_suspension_wins_at_every_stage(): void
    {
        foreach (['active', 'grace', 'expired'] as $state) {
            $b = $this->subscribed($state);
            $b->forceFill(['is_active' => false])->save();
            $policy = app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class);
            $this->assertFalse($policy->canUseDashboard($b->fresh()), $state);
            $this->assertFalse($b->fresh()->isAiEnabled(), $state);
            $this->assertFalse($b->fresh()->hasFeature('catalog_sync'), $state);
            $this->assertNotSame(201, $this->webOrder($b)->getStatusCode(), $state);
        }
    }

    public function test_the_access_status_names_grace_and_expiry_for_the_banner(): void
    {
        $policy = app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class);
        $this->assertSame('SUBSCRIPTION_GRACE', $policy->status($this->subscribed('grace'))['reason_code']);
        $this->assertSame('SUBSCRIPTION_INACTIVE', $policy->status($this->subscribed('expired'))['reason_code']);
        $this->assertFalse($policy->status($this->subscribed('grace'))['paid_features_restricted']);
        $this->assertSame('ACTIVE', $policy->status($this->subscribed('active'))['reason_code']);
    }

    public function test_ai_explanation_names_the_subscription_not_a_plan_problem(): void
    {
        $b = $this->subscribed('expired');
        $this->assertSame('SUBSCRIPTION_INACTIVE', app(\App\Domain\CommercialBilling\Access\AiOrderStatusResolver::class)->resolve($b)['reason_code']);
        $this->assertTrue(app(\App\Domain\CommercialBilling\Access\AiOrderStatusResolver::class)->resolve($this->subscribed('active'))['enabled']);
    }
}
