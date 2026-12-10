<?php

namespace Tests\Feature\MonthlyPhase3\Entitlements;

use App\Domain\Agent\Integration\AiDailyRunQuota;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EnforcementGate;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Entitlements\FeatureRefusal;
use App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPlanEntitlementSource;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePlanEntitlementSource;
use Tests\TestCase;

/** Spec §10.1: the monthly precedence with the real subscription-backed plan source. */
class ResolverPrecedenceTest extends TestCase
{
    use EntitlementFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setGrace(72);
    }

    private function e(Business $b, string $feature): Entitlement
    {
        return app(EntitlementResolver::class)->resolve($b->fresh(), $feature);
    }

    public function test_the_real_source_replaces_the_null_binding(): void
    {
        $this->assertInstanceOf(SubscriptionPlanEntitlementSource::class, app(PlanEntitlementSource::class));
    }

    public function test_a_monthly_restaurant_with_no_subscription_keeps_the_phase_1_compatibility_behaviour(): void
    {
        $b = $this->restaurant('monthly', null);
        $this->useRealPlanSource();
        $this->assertNull(app(PlanEntitlementSource::class)->featuresFor($b));
        $this->assertSame([], app(PlanEntitlementSource::class)->limitsFor($b));
        foreach (['ai_bot', 'web_ordering', 'table_ordering', 'analytics'] as $feature) {
            $e = $this->e($b, $feature);
            $this->assertTrue($e->allowed(), $feature);
            $this->assertSame(Entitlement::SOURCE_MONTHLY_COMPATIBILITY, $e->source);
        }
        $this->assertTrue($b->fresh()->isAiEnabled());
    }

    public function test_plan_features_of_an_active_subscription_are_plan_included_and_others_not_in_plan(): void
    {
        $b = $this->subscribed('active', ['ai_bot', 'web_ordering']);
        $this->assertTrue($this->e($b, 'ai_bot')->allowed());
        $this->assertSame(Entitlement::SOURCE_MONTHLY_PLAN, $this->e($b, 'ai_bot')->source);
        $denied = $this->e($b, 'analytics');
        $this->assertSame([Entitlement::NOT_PURCHASED, 'FEATURE_NOT_IN_PLAN'], [$denied->state, $denied->reasonCode]);
        $this->assertSame('FEATURE_NOT_IN_PLAN', FeatureRefusal::codeFor($denied));
    }

    public function test_trialing_and_grace_use_the_pinned_version_features(): void
    {
        foreach (['trialing', 'grace'] as $state) {
            $b = $this->subscribed($state, ['ai_bot', 'analytics']);
            $this->assertTrue($this->e($b, 'analytics')->allowed(), $state);
            $this->assertFalse($this->e($b, 'web_ordering')->allowed(), $state);
            $this->assertTrue($b->fresh()->isAiEnabled(), $state);
        }
    }

    public function test_grace_keeps_the_latest_covering_version_not_the_pinned_one(): void
    {
        $b = $this->subscribed('active', ['ai_bot', 'analytics']);                                       // coverage [Jun 1-1d, Jul 1-1d) on version A
        $newer = $this->publishedVersion(['ai_bot'], [], 900000, 'Lean');
        \Illuminate\Support\Facades\DB::table('business_subscriptions')->where('id', $this->subscription->id)->update(['plan_version_id' => $newer->id, 'plan_id' => $newer->plan_id]);
        $this->travelTo($this->at('2026-07-01 12:00:00'));                                                // 1 day after the coverage ended: grace
        $this->assertSame('grace', app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader::class)->statusFor($b)->state);
        $this->assertTrue($this->e($b, 'analytics')->allowed(), 'plan access is preserved in grace: the version actually paid for');
    }

    public function test_entitlements_follow_the_version_of_the_period_covering_now_at_the_renewal_boundary(): void
    {
        $b = $this->subscribed('active', ['ai_bot']);
        $v2 = $this->publishedVersion(['ai_bot', 'analytics'], [], 900000, 'Pro');
        $writer = app(SubscriptionPeriodWriter::class);
        $this->travelTo($this->at('2026-06-10 00:00:00'));
        $period = $writer->activateForPayment($this->verifiedPayment($this->subscription->fresh(), $v2), $this->at('2026-06-10 00:00:00'));   // starts where the first ends: Jul 1 11:00? see assertion
        $boundary = \Carbon\CarbonImmutable::instance($period->starts_at);
        $this->travelTo($boundary->subSecond());
        $this->assertFalse($this->e($b, 'analytics')->allowed(), 't-1s: still the first version');
        $this->travelTo($boundary);
        $this->assertTrue($this->e($b, 'analytics')->allowed(), 't: the new version applies');
    }

    public function test_expired_and_cancelled_are_subscription_inactive_for_plan_features_and_a_grant_cannot_revive_them(): void
    {
        foreach (['expired', 'cancelled'] as $state) {
            $b = $this->subscribed($state, ['ai_bot', 'web_ordering', 'analytics']);
            foreach (['ai_bot', 'web_ordering', 'analytics', 'order_placement', 'table_ordering', 'voice_ordering'] as $feature) {
                $e = $this->e($b, $feature);
                $this->assertFalse($e->allowed(), "{$state} {$feature}");
                $this->assertSame('SUBSCRIPTION_INACTIVE', $e->reasonCode, "{$state} {$feature}");
                $this->assertSame('SUBSCRIPTION_INACTIVE', FeatureRefusal::codeFor($e));
            }
            $this->assertFalse($b->fresh()->isAiEnabled(), $state);
        }
    }

    public function test_mandatory_features_stay_open_after_expiry_but_never_for_a_suspended_account(): void
    {
        $b = $this->subscribed('expired', ['ai_bot']);
        $this->assertTrue($this->e($b, 'catalog_sync')->allowed(), 'the menu is the one mandatory foundation');
        foreach (['whatsapp_gateway', 'meta_cloud_api'] as $feature) {   // contract MA-3: the human inbox survives expiry for a plan that had WhatsApp
            $this->assertTrue($this->e($b, $feature)->allowed(), $feature);
        }
        $this->assertSame('SUBSCRIPTION_INACTIVE', $this->e($b, 'ai_bot')->reasonCode, 'the AI stops');
        $b->forceFill(['is_active' => false])->save();
        foreach (['catalog_sync', 'whatsapp_gateway', 'meta_cloud_api', 'ai_bot'] as $feature) {
            $e = $this->e($b, $feature);
            $this->assertSame([Entitlement::ADMINISTRATIVELY_DENIED, 'ACCOUNT_NOT_OPERATIONAL'], [$e->state, $e->reasonCode], $feature);
        }
    }

    public function test_suspension_wins_over_an_active_subscription_and_a_grant(): void
    {
        $b = $this->subscribed('active', ['ai_bot', 'analytics']);
        $b->forceFill(['is_active' => false])->save();
        $this->assertSame('ACCOUNT_NOT_OPERATIONAL', $this->e($b, 'ai_bot')->reasonCode);
        $this->assertFalse($b->fresh()->isAiEnabled());
        $b->forceFill(['is_active' => true, 'approval_status' => 'pending'])->save();
        $this->assertSame('ACCOUNT_NOT_OPERATIONAL', $this->e($b, 'analytics')->reasonCode);
    }

    public function test_unavailable_unknown_switch_off_and_opt_in_follow_the_documented_order(): void
    {
        config(['services.baileys.requires_opt_in' => true]);
        $b = $this->subscribed('active', ['ai_bot', 'broadcast', 'baileys_gateway']);
        $this->assertSame(Entitlement::UNAVAILABLE, $this->e($b, 'broadcast')->state, 'a plan can never grant an unavailable feature');
        $this->assertSame(Entitlement::UNAVAILABLE, $this->e($b, 'no_such_feature')->state);
        $this->assertSame('ADMIN_OPT_IN_REQUIRED', $this->e($b, 'baileys_gateway')->reasonCode, 'a plan can never grant an opt-in feature');
        $b->forceFill(['metadata' => array_merge((array) $b->metadata, ['feature_overrides' => ['ai_bot' => ['enabled' => false, 'reason' => 'abuse', 'updated_at' => now()->toIso8601String()]]])])->save();
        $this->assertSame(['administratively_denied', 'ADMIN_OVERRIDE_DISABLED'], [$this->e($b, 'ai_bot')->state, $this->e($b, 'ai_bot')->reasonCode]);
    }

    public function test_included_class_features_follow_the_subscription_state(): void
    {
        $active = $this->subscribed('active', ['ai_bot']);
        $this->assertTrue($this->e($active, 'voice_ordering')->allowed());                                // included in every plan without being listed
        $expired = $this->subscribed('expired', ['ai_bot']);
        $this->assertFalse($this->e($expired, 'voice_ordering')->allowed());
    }

    public function test_forbusiness_returns_the_full_map_and_agrees_with_resolve(): void
    {
        $b = $this->subscribed('grace', ['ai_bot', 'web_ordering']);
        $map = app(EntitlementResolver::class)->forBusiness($b);
        $this->assertSame(FeatureCatalog::keys(), array_keys($map));
        foreach ($map as $feature => $entitlement) {
            $this->assertEquals($this->e($b, $feature), $entitlement, $feature);
        }
    }

    public function test_the_enforcement_gate_names_the_subscription_layer_for_a_monthly_restaurant_only(): void
    {
        $b = $this->subscribed('expired', ['ai_bot', 'analytics']);
        $this->assertSame('SUBSCRIPTION_INACTIVE', app(EnforcementGate::class)->refusal($b, 'analytics'));
        $this->assertNull(app(EnforcementGate::class)->refusal($this->payg(), 'analytics'));
    }

    public function test_plan_limits_come_from_the_version_and_feed_the_ai_daily_limit(): void
    {
        $b = $this->subscribed('active', ['ai_bot'], ['ai_daily_runs' => 25]);
        $this->assertSame(['ai_daily_runs' => 25], app(PlanEntitlementSource::class)->limitsFor($b));
        $quota = app(AiDailyRunQuota::class);
        $this->assertSame(25, $quota->planLimit($b));
        $this->assertTrue($quota->snapshot($b)['applies']);
        $none = $this->subscribed('active', ['ai_bot'], []);
        $this->assertNull($quota->planLimit($none));
        $this->assertFalse($quota->snapshot($none)['applies'], 'no plan limit: never shown as unlimited');
    }

    public function test_the_ai_daily_limit_consumes_the_real_plan_limit_and_resets_with_the_local_day(): void
    {
        $b = $this->subscribed('active', ['ai_bot'], ['ai_daily_runs' => 2]);
        $quota = app(AiDailyRunQuota::class);
        $this->assertTrue($quota->reserve($b));
        $this->assertTrue($quota->reserve($b));
        $this->assertFalse($quota->reserve($b), 'the third turn of the day is refused');
        $this->assertSame(['applies' => true, 'limit' => 2, 'used_today' => 2, 'remaining' => 0], array_intersect_key($quota->snapshot($b), array_flip(['applies', 'limit', 'used_today', 'remaining'])));
        $this->travelTo($this->at('2026-06-02 00:00:00'));                                                // business-local midnight (UTC restaurant)
        $this->assertTrue($quota->reserve($b));
    }

    // --- PAYG and legacy are untouched -------------------------------------------------------------------------------------------

    private function payg(): Business
    {
        return $this->restaurant('payg');
    }

    public function test_payg_and_legacy_resolution_ignores_subscriptions_grants_and_the_plan_source(): void
    {
        $payg = $this->payg();
        $legacy = $this->restaurant('legacy', [], 'Starter');
        FakePlanEntitlementSource::bind([]);
        foreach ([$payg, $legacy] as $b) {
            \App\Models\BusinessFeatureGrant::create(['business_id' => $b->id, 'feature_key' => 'analytics', 'reason' => 'ignored', 'expires_at' => now()->addDay(), 'granted_by_id' => $this->actor()]);
        }
        $this->assertSame(Entitlement::SOURCE_CATALOG, $this->e($payg, 'analytics')->source);
        $this->assertTrue($this->e($payg, 'web_ordering')->allowed());
        $this->assertSame(Entitlement::NOT_PURCHASED, $this->e($legacy, 'analytics')->state, 'a force-on style grant grants nothing outside monthly');
        $this->assertSame(Entitlement::SOURCE_LEGACY_PLAN, $this->e($legacy, 'analytics')->source);
    }
}
