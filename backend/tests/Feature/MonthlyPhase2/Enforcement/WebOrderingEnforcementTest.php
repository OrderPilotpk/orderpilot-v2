<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** web_ordering: gates NEW web orders only (spec §7.3); tracking, retries and every existing order stay open. */
class WebOrderingEnforcementTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    public function test_monthly_plan_without_web_ordering_refuses_new_web_orders(): void
    {
        $b = $this->restaurant('monthly', ['table_ordering']);

        $this->webOrder($b)->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED');
        $this->assertSame(0, RestaurantOrder::count());
    }

    public function test_monthly_plan_with_web_ordering_takes_web_orders(): void
    {
        $b = $this->restaurant('monthly', ['web_ordering']);

        $this->webOrder($b)->assertStatus(201);
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_menu_reports_web_ordering_unavailable_with_a_safe_message(): void
    {
        $denied = $this->restaurant('monthly', ['public_storefront']);
        $this->getJson("/api/v1/storefront/{$denied->slug}/menu")->assertOk()
            ->assertJsonPath('data.restaurant.onlineOrdering.web', false)
            ->assertJsonPath('data.restaurant.onlineOrdering.pausedMessage', fn ($m) => is_string($m) && $m !== '' && ! str_contains(strtolower($m), 'plan'));

        $allowed = $this->restaurant('monthly', ['web_ordering']);
        $this->getJson("/api/v1/storefront/{$allowed->slug}/menu")->assertOk()->assertJsonPath('data.restaurant.onlineOrdering.web', true);
    }

    public function test_an_accepted_order_stays_trackable_and_its_retry_is_idempotent_after_the_plan_loses_the_feature(): void
    {
        $b = $this->restaurant('monthly', ['web_ordering']);
        $created = $this->webOrder($b, 'keep-1')->assertStatus(201);
        $orderId = $created->json('data.id');
        $token = $created->json('data.trackingToken') ?? $created->json('data.tracking_token');
        $this->assertNotEmpty($token);

        $this->restaurant('monthly', []);   // rebinds the plan source: from now on no monthly plan includes web_ordering

        $this->getJson("/api/v1/storefront/orders/{$orderId}/status", ['X-Order-Tracking-Token' => $token])->assertOk();
        $this->webOrder($b, 'keep-1')->assertStatus(200);                 // the same key returns the existing order
        $this->webOrder($b, 'brand-new')->assertStatus(403);             // a new order is refused
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_payg_is_unchanged_whatever_a_plan_source_says(): void
    {
        $b = $this->restaurant('payg');
        \Tests\Support\FakePlanEntitlementSource::bind([]);

        $this->assertTrue($b->hasFeature('web_ordering'));
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertOk()->assertJsonPath('data.restaurant.onlineOrdering.web', true);
        $this->webOrder($b)->assertStatus(201);
    }

    public function test_legacy_weekly_is_unchanged_even_on_the_smallest_plan(): void
    {
        $b = $this->restaurant('legacy', [], 'Starter');
        \Tests\Support\FakePlanEntitlementSource::bind([]);

        $this->assertTrue($b->hasFeature('web_ordering'));
        $this->getJson("/api/v1/storefront/{$b->slug}/menu")->assertOk()->assertJsonPath('data.restaurant.onlineOrdering.web', true);
        $this->webOrder($b)->assertStatus(201);
    }

    public function test_an_explicit_admin_switch_off_still_denies_a_payg_restaurant(): void
    {
        $b = $this->restaurant('payg', [], 'Business', ['feature_overrides' => ['web_ordering' => ['enabled' => false]]]);

        $this->webOrder($b)->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED');
    }

    public function test_monthly_compatibility_without_a_plan_source_is_open(): void
    {
        $b = $this->restaurant('monthly', null);

        $this->webOrder($b)->assertStatus(201);
    }
}
