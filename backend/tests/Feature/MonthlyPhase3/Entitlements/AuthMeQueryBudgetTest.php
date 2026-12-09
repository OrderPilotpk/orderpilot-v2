<?php

namespace Tests\Feature\MonthlyPhase3\Entitlements;

use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\EntitlementSnapshot;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/v1/auth/me is called by the dashboard on every page load and carries the entitlement of every feature of every restaurant the
 * user belongs to. Its SQL cost must not grow with the number of features: each cohort has an explicit statement budget (measured after
 * the per-response snapshot, with headroom of two), the answer must equal the un-memoised resolver, and nothing may be remembered after
 * the response (docs/billing/AUTH_ME_ENTITLEMENT_COST.md).
 */
class AuthMeQueryBudgetTest extends TestCase
{
    use AuthMeCostScenarios, RefreshDatabase;

    /** Statements allowed per cohort for one restaurant (measured: payg 10, legacy weekly 6, monthly active 7, monthly expired 7; before: 59, 73, 71, 71). */
    public const BUDGET = ['payg' => 12, 'legacy_weekly' => 8, 'monthly_active' => 9, 'monthly_expired' => 9];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setGrace(72);
    }

    public function test_every_cohort_stays_within_its_statement_budget(): void
    {
        foreach ($this->authMeCohorts() as $cohort => $business) {
            $m = $this->measureAuthMe($business);
            $this->assertGreaterThan(0, $m['entitlements'], $cohort);
            $this->assertLessThanOrEqual(self::BUDGET[$cohort], $m['queries'], "{$cohort}: {$m['queries']} statements, by table ".json_encode($m['by_table']));
        }
    }

    public function test_the_cost_does_not_depend_on_the_number_of_features(): void
    {
        // Every catalog feature is resolved from the same snapshot: a per-feature lookup would make the count a multiple of the feature count.
        $features = count(\App\Domain\CommercialBilling\Entitlements\FeatureCatalog::keys());
        $this->assertGreaterThanOrEqual(10, $features);
        foreach ($this->authMeCohorts() as $cohort => $business) {
            $m = $this->measureAuthMe($business, 2);
            $this->assertLessThan($features, $m['queries'] - 4, "{$cohort}: statements must stay below the feature count (no per-feature lookup)");
        }
    }

    public function test_the_snapshot_answer_equals_the_unmemoised_resolver_for_every_cohort(): void
    {
        foreach ($this->authMeCohorts() as $cohort => $business) {
            $user = $this->ownerOf($business);
            $json = $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/auth/me')->assertOk()->json('data.businesses.0.entitlements');
            $expected = array_map(fn ($e) => $e->toArray(), app(EntitlementResolver::class)->visibleTo($business->fresh()));
            $this->assertEquals($expected, $json, $cohort);
        }
    }

    public function test_nothing_is_remembered_after_the_response_so_later_changes_are_seen(): void
    {
        $business = $this->subscribed('active', ['ai_bot', 'analytics']);
        $user = $this->ownerOf($business);
        $call = fn () => $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/auth/me')->assertOk();

        $this->assertSame('core', $call()->json('data.businesses.0.entitlements.analytics.state'));
        $this->assertFalse(EntitlementSnapshot::active(), 'the snapshot is closed after the response');

        app(SubscriptionService::class)->cancelImmediately($this->subscription->id, 'test cancellation', $this->actor());
        $this->assertSame('not_purchased', $call()->json('data.businesses.0.entitlements.analytics.state'), 'a later request reads live data');
        $this->assertFalse(EntitlementSnapshot::active());
    }

    public function test_outside_a_snapshot_every_read_is_live(): void
    {
        $business = $this->subscribed('active', ['ai_bot']);
        $this->assertTrue($business->hasFeature('ai_bot'));
        app(SubscriptionService::class)->cancelImmediately($this->subscription->id, 'test cancellation', $this->actor());
        $this->assertFalse($business->fresh()->hasFeature('ai_bot'), 'no hidden cache outside the snapshot');
    }
}
