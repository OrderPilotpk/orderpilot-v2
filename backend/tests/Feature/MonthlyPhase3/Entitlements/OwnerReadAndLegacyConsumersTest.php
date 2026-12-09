<?php

namespace Tests\Feature\MonthlyPhase3\Entitlements;

use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** GET /billing/subscription, the full /auth/me map and every legacy consumer of subscription or trial state (spec §8.8). */
class OwnerReadAndLegacyConsumersTest extends TestCase
{
    use EntitlementFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setGrace(72);
    }

    private function as(Business $b, string $role = 'owner')
    {
        return $this->actingAs($this->ownerOf($b, $role))->withHeader('X-Business-Id', $b->id);
    }

    // --- owner read -----------------------------------------------------------------------------------------------------------

    public function test_the_owner_sees_state_plan_snapshot_covering_period_flags_and_hooks(): void
    {
        $b = $this->subscribed('active', ['ai_bot', 'web_ordering'], ['ai_daily_runs' => 40]);
        $res = $this->as($b)->getJson('/api/v1/billing/subscription')->assertOk();

        $res->assertJsonPath('data.billing_model', 'monthly_subscription')
            ->assertJsonPath('data.subscription.state', 'active')
            ->assertJsonPath('data.subscription.plan.name', 'Growth')
            ->assertJsonPath('data.subscription.plan.version', 1)
            ->assertJsonPath('data.subscription.plan.price_minor', 500000)
            ->assertJsonPath('data.subscription.covering_period.source', 'complimentary')
            ->assertJsonPath('data.subscription.cancel_at_period_end', false)
            ->assertJsonPath('data.subscription.scheduled_change', null)
            ->assertJsonPath('data.subscription.next_invoice', null)
            ->assertJsonPath('data.subscription.flags.invoice_open', false)
            ->assertJsonPath('data.subscription.flags.payment_pending', false)
            ->assertJsonPath('data.subscription.grace_ends_at', null);
        $this->assertNotNull($res->json('data.subscription.covered_until'));
        $this->assertSame(['applies', 'limit', 'used_today', 'remaining', 'resets_at', 'timezone'], array_keys($res->json('data.ai_usage')));
    }

    public function test_grace_cancelling_and_scheduled_change_are_reported(): void
    {
        $service = app(SubscriptionService::class);
        $grace = $this->subscribed('grace');
        $res = $this->as($grace)->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.subscription.state', 'grace')->assertJsonPath('data.subscription.flags.in_grace', true);
        $this->assertSame('2026-06-04T12:00:00+00:00', $res->json('data.subscription.grace_ends_at'));

        $active = $this->subscribed('active');
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        $service->schedulePlanChange($this->subscription->id, $target->id, CarbonImmutable::now()->addDays(45), 'upgrade', $this->actor());
        $this->as($active)->getJson('/api/v1/billing/subscription')->assertOk()
            ->assertJsonPath('data.subscription.scheduled_change.plan.name', 'Pro')->assertJsonPath('data.subscription.scheduled_change.plan.price_minor', 900000);

        $cancelling = $this->subscribed('active');
        $service->cancelAtPeriodEnd($this->subscription->id, 'leaving', $this->actor());
        $this->as($cancelling)->getJson('/api/v1/billing/subscription')->assertOk()
            ->assertJsonPath('data.subscription.cancel_at_period_end', true)->assertJsonPath('data.subscription.state', 'active');
    }

    public function test_the_ai_usage_indicator_uses_the_plan_limit_and_never_shows_unlimited(): void
    {
        $limited = $this->subscribed('active', ['ai_bot'], ['ai_daily_runs' => 40]);
        $res = $this->as($limited)->getJson('/api/v1/billing/subscription')->assertOk();
        $res->assertJsonPath('data.ai_usage.applies', true)->assertJsonPath('data.ai_usage.limit', 40)->assertJsonPath('data.ai_usage.used_today', 0)->assertJsonPath('data.ai_usage.remaining', 40);
        $this->assertSame('2026-06-02T00:00:00+00:00', $res->json('data.ai_usage.resets_at'));

        $unlimited = $this->subscribed('active', ['ai_bot'], []);
        $none = $this->as($unlimited)->getJson('/api/v1/billing/subscription')->assertOk()->json('data.ai_usage');
        $this->assertSame(['applies' => false, 'limit' => null, 'used_today' => null, 'remaining' => null, 'resets_at' => null, 'timezone' => null], $none);
    }

    public function test_open_invoice_and_pending_payment_flags(): void
    {
        $b = $this->subscribed('active');
        $payment = $this->verifiedPayment($this->subscription);                                                                     // fixture invoice is paid
        DB::table('subscription_payments')->where('id', $payment->id)->update(['status' => 'pending_verification']);
        $this->as($b)->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.subscription.flags.payment_pending', true);
    }

    public function test_roles_and_tenant_isolation(): void
    {
        $this->getJson('/api/v1/billing/subscription')->assertUnauthorized();
        $a = $this->subscribed('active');
        $other = $this->subscribed('active');
        $this->as($a, 'manager')->getJson('/api/v1/billing/subscription')->assertOk();
        $this->as($a, 'staff')->getJson('/api/v1/billing/subscription')->assertForbidden();
        // An owner of another restaurant addressing this one is refused, and never sees its data.
        $stranger = $this->ownerOf($other);
        $this->actingAs($stranger)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/subscription')->assertStatus(403);
    }

    public function test_a_payg_or_legacy_restaurant_gets_no_subscription_and_no_limit(): void
    {
        $payg = $this->restaurant('payg');
        $legacy = $this->restaurant('legacy', [], 'Starter');
        $this->as($payg)->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.billing_model', 'payg')->assertJsonPath('data.subscription', null)->assertJsonPath('data.ai_usage.applies', false);
        $this->as($legacy)->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.billing_model', 'legacy_weekly')->assertJsonPath('data.subscription', null);
    }

    public function test_a_monthly_restaurant_without_a_subscription_gets_null_and_no_endpoint_creates_one(): void
    {
        $b = $this->restaurant('monthly', null);
        $this->useRealPlanSource();
        $this->as($b)->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.billing_model', 'monthly_subscription')->assertJsonPath('data.subscription', null);
        foreach (['post', 'put', 'patch'] as $verb) {
            $this->as($b)->{$verb.'Json'}('/api/v1/billing/subscription', [])->assertStatus(405);
        }
        $this->assertSame(0, \App\Models\BusinessSubscription::count());
    }

    // --- /auth/me ----------------------------------------------------------------------------------------------------------------

    public function test_auth_me_carries_the_full_entitlement_map_for_every_cohort(): void
    {
        $monthly = $this->subscribed('active', ['ai_bot', 'web_ordering']);
        $payg = $this->restaurant('payg');
        $legacy = $this->restaurant('legacy', [], 'Business');
        foreach ([$monthly, $payg, $legacy] as $b) {
            $map = $this->as($b)->getJson('/api/v1/auth/me')->assertOk()->json('data.businesses.0.entitlements');
            $expected = array_keys(app(EntitlementResolver::class)->visibleTo($b->fresh()));
            $this->assertSame($expected, array_keys($map));
            $this->assertGreaterThanOrEqual(count(FeatureCatalog::keys()) - 1, count($map), 'no catalog key is omitted (only an unswitched opt-in feature may be hidden)');
            foreach ($map as $feature => $entitlement) {
                $this->assertSame($feature, $entitlement['feature']);
                $this->assertIsBool($entitlement['allowed']);
            }
        }
        $map = $this->as($monthly)->getJson('/api/v1/auth/me')->json('data.businesses.0.entitlements');
        $this->assertTrue($map['web_ordering']['allowed']);
        $this->assertFalse($map['analytics']['allowed']);
        $this->assertSame('FEATURE_NOT_IN_PLAN', $map['analytics']['reason_code']);
        $this->assertArrayHasKey('table_ordering', $map);
        $this->assertArrayHasKey('menu_flyer_processing', $map);
    }

    public function test_auth_me_names_the_subscription_layer_after_expiry(): void
    {
        $b = $this->subscribed('expired');
        $map = $this->as($b)->getJson('/api/v1/auth/me')->assertOk()->json('data.businesses.0.entitlements');
        $this->assertFalse($map['ai_bot']['allowed']);
        $this->assertSame('SUBSCRIPTION_INACTIVE', $map['ai_bot']['reason_code']);
        $this->assertTrue($map['catalog_sync']['allowed']);
    }

    // --- legacy consumers (§8.8): monthly handled, PAYG and legacy unchanged ----------------------------------------------------

    public function test_the_subscription_controller_reports_real_monthly_data(): void
    {
        $b = $this->subscribed('active', ['ai_bot'], []);
        $res = $this->as($b)->getJson('/api/v1/subscription')->assertOk();
        $res->assertJsonPath('data.subscription.billing_model', 'monthly_subscription')->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.billing_cycle', 'monthly')->assertJsonPath('data.subscription.amount_minor', 500000)->assertJsonPath('data.subscription.plan.name', 'Growth');
        $this->assertNotNull($res->json('data.subscription.current_period_ends_at'));
        $this->as($b)->getJson('/api/v1/subscription/plans')->assertOk()->assertJsonPath('data.billing_model', 'monthly_subscription')->assertJsonPath('data.plans', []);

        $grace = $this->subscribed('grace');
        $this->as($grace)->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.subscription.status', 'grace_period')->assertJsonPath('data.subscription.derived_state', 'grace');
        $none = $this->restaurant('monthly', null);
        $this->as($none)->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.subscription.status', 'none')->assertJsonPath('data.subscription.billing_model', 'monthly_subscription');
    }

    public function test_the_subscription_controller_is_unchanged_for_payg_and_legacy(): void
    {
        $payg = $this->restaurant('payg');
        $this->as($payg)->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.subscription.billing_model', 'payg')->assertJsonPath('data.subscription.amount', 0);
        $this->as($payg)->getJson('/api/v1/subscription/plans')->assertOk()->assertJsonPath('data.billing_model', 'payg');
        $legacy = $this->restaurant('legacy', [], 'Starter');
        $this->as($legacy)->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.subscription.billing_model', 'legacy_weekly')->assertJsonPath('data.subscription.status', 'none');
        $this->as($legacy)->getJson('/api/v1/subscription/plans')->assertOk()->assertJsonPath('data.billing_model', 'legacy_weekly');
    }

    public function test_the_legacy_expiry_job_skips_a_monthly_restaurant_that_has_a_real_subscription(): void
    {
        $monthly = $this->subscribed('active');
        $weekly = $this->restaurant('legacy', [], 'Starter');
        DB::table('plans')->insertOrIgnore(['id' => 'plan-test', 'name' => 'T', 'slug' => 'plan-test', 'price_monthly' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $ids = [];
        foreach (['monthly' => $monthly, 'weekly' => $weekly] as $name => $b) {
            $ids[$name] = Subscription::query()->create(['business_id' => $b->id, 'plan_id' => 'plan-test', 'status' => 'active', 'billing_cycle' => 'monthly', 'amount' => 0,
                'current_period_starts_at' => now()->subDays(40), 'current_period_ends_at' => now()->subDays(20)])->id;
        }
        Artisan::call('app:check-subscription-expirations');
        $this->assertSame('active', Subscription::find($ids['monthly'])->status);
        $this->assertSame('expired', Subscription::find($ids['weekly'])->status, 'weekly behaviour is unchanged');
        $this->assertSame('active', app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader::class)->statusFor($monthly)->state, 'the real monthly state is untouched');
    }

    public function test_a_stale_legacy_expired_row_never_pauses_a_monthly_restaurants_ai(): void
    {
        $b = $this->subscribed('active');
        DB::table('plans')->insertOrIgnore(['id' => 'plan-test', 'name' => 'T', 'slug' => 'plan-test', 'price_monthly' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Subscription::query()->create(['business_id' => $b->id, 'plan_id' => 'plan-test', 'status' => 'expired', 'billing_cycle' => 'monthly', 'amount' => 0,
            'current_period_starts_at' => now()->subDays(40), 'current_period_ends_at' => now()->subDays(20)]);
        $this->assertTrue($b->fresh()->isAiEnabled());
    }

    public function test_workspace_reports_the_monthly_billing_model(): void
    {
        $b = $this->subscribed('active');
        $this->as($b)->getJson('/api/v1/workspace')->assertOk()->assertJsonPath('data.billing_model', 'monthly_subscription');
        $this->as($this->restaurant('payg'))->getJson('/api/v1/workspace')->assertOk()->assertJsonPath('data.billing_model', 'payg');
        $this->as($this->restaurant('legacy', [], 'Starter'))->getJson('/api/v1/workspace')->assertOk()->assertJsonPath('data.billing_model', 'legacy_weekly');
    }

    public function test_super_admin_business_360_uses_the_derived_state_for_a_monthly_restaurant(): void
    {
        $b = $this->subscribed('expired');
        $res = $this->actingAs($this->superAdmin())->getJson("/api/v1/superadmin/businesses/{$b->id}")->assertOk();
        $this->assertSame('subscription_expired', $res->json('data.status') ?? $res->json('data.computed_status') ?? $res->json('data.business.status'));
        $this->assertSame('expired', $res->json('data.plan_access.monthly_subscription.state') ?? $res->json('data.planAccess.monthly_subscription.state'));
        $payg = $this->restaurant('payg');
        $this->actingAs($this->superAdmin())->getJson("/api/v1/superadmin/businesses/{$payg->id}")->assertOk();
    }

    public function test_payg_and_legacy_ai_gating_is_untouched_by_the_monthly_branch(): void
    {
        $payg = $this->restaurant('payg');
        $legacy = $this->restaurant('legacy', [], 'Business');
        $this->assertTrue($payg->isAiEnabled());
        $this->assertTrue($legacy->isAiEnabled());
        $payg->forceFill(['trial_started_at' => now()->subDays(30), 'trial_ends_at' => now()->subDays(10)])->save();
        $this->assertFalse($payg->fresh()->isAiEnabled(), 'an expired-trial PAYG restaurant still needs wallet funds for the bot');
    }
}
