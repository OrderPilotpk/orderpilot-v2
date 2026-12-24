<?php

namespace Tests\Feature\MonthlyPhase1;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Models\Business;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The degraded-but-safe behaviour of THIS build for a restaurant that is on the monthly model (the rollback floor): its access is
 * not locked out by a weekly or PAYG rule it was never under, but nothing else is relaxed. It is not a customer access policy.
 */
class MonthlyCompatibilityModeTest extends TestCase
{
    use MonthlyFixtures, RefreshDatabase;

    private BusinessAccessPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));
        $this->policy = app(BusinessAccessPolicy::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function monthly(array $attributes = []): Business
    {
        $b = $this->makeBusiness();
        $b->forceFill(array_merge(['trial_started_at' => now()->subDays(40), 'trial_ends_at' => now()->subDays(26)], $attributes))->save();
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDays(10));

        return $b->fresh();
    }

    public function test_after_the_trial_a_monthly_restaurant_keeps_its_dashboard_and_storefront_but_a_weekly_one_does_not(): void
    {
        $monthly = $this->monthly();
        $weekly = $this->makeBusiness();
        $weekly->forceFill(['trial_started_at' => now()->subDays(40), 'trial_ends_at' => now()->subDays(26)])->save();

        $this->assertTrue($monthly->isTrialExpired());
        $this->assertTrue($this->policy->canUseDashboard($monthly));
        $this->assertTrue($this->policy->canUseStorefront($monthly));
        $this->assertFalse($this->policy->canUseDashboard($weekly->fresh()), 'the weekly rule is unchanged');
        $this->assertFalse($this->policy->canUseStorefront($weekly->fresh()), 'the weekly rule is unchanged');
    }

    public function test_suspension_and_approval_always_win(): void
    {
        $suspended = $this->monthly(['is_active' => false]);
        $pending = $this->monthly(['approval_status' => 'pending']);

        $this->assertFalse($this->policy->canUseDashboard($suspended));
        $this->assertFalse($this->policy->canUseStorefront($suspended));
        $this->assertFalse($this->policy->canUseDashboard($pending));
        $this->assertFalse($this->policy->monthlyCompatibilityOpen($suspended));
        $this->assertFalse(app(EntitlementResolver::class)->allows($suspended, 'ai_bot'));
        $this->assertSame(Entitlement::ADMINISTRATIVELY_DENIED, app(EntitlementResolver::class)->resolve($suspended, 'ai_bot')->state);
    }

    public function test_entitlements_open_ordinary_features_without_a_plan_but_never_what_is_off_or_unavailable(): void
    {
        $resolver = app(EntitlementResolver::class);
        $b = $this->monthly();

        $ai = $resolver->resolve($b, 'ai_bot');
        $this->assertTrue($ai->allowed());
        $this->assertSame(Entitlement::SOURCE_MONTHLY_COMPATIBILITY, $ai->source, 'the source is marked so it can never be mistaken for a plan');

        $b->setFeatureOverride('ai_bot', false, 'support request');
        $b->save();
        $this->assertFalse($resolver->allows($b->fresh(), 'ai_bot'), 'an explicit SuperAdmin switch-off still applies');

        config(['services.baileys.requires_opt_in' => true]);
        $this->assertFalse($resolver->allows($b->fresh(), 'baileys_gateway'), 'an opt-in feature stays off until switched on');
        $this->assertFalse($resolver->allows($b->fresh(), 'no_such_feature'));
        $this->assertSame(Entitlement::UNAVAILABLE, $resolver->resolve($b->fresh(), 'no_such_feature')->state);
    }

    public function test_the_status_says_monthly_and_never_a_legacy_trial_expiry(): void
    {
        $status = $this->policy->status($this->monthly());

        $this->assertSame('monthly', $status['billing_mode']);
        $this->assertSame(BusinessAccessPolicy::REASON_MONTHLY_COMPATIBILITY, $status['reason_code']);
        $this->assertSame('not_applicable', $status['wallet_state']);
    }

    public function test_a_monthly_restaurant_is_never_treated_as_prepaid_or_weekly_by_the_money_rules(): void
    {
        $b = $this->monthly();

        $this->assertFalse($this->policy->isPrepaid($b));
        $this->assertFalse($this->policy->premiumPaused($b));
        $this->assertFalse($this->policy->expiredPrepaidMayTakeAiOrders($b));
        $this->assertFalse($this->policy->isPrepaidCoreFeature($b, 'ai_bot'));
    }
}
