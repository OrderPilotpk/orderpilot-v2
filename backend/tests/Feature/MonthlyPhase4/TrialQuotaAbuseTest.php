<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Domain\Agent\Integration\AiDailyRunQuota;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Models\BusinessMember;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Founder decision 4: plan changes and model switches during a free trial never reset a usage counter or a limit and cannot be used to
 * restore quota. The only per-period usage counter is `ai_daily_usage_counters` (AiDailyRunQuota, keyed business + local date); the trial dates
 * (`businesses.trial_started_at/ends_at`) never move. PAYG restaurants never touch the counter by design (they have no plan limit).
 */
class TrialQuotaAbuseTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze();
        $this->enable();
        config(['commercial_billing.monthly.plan_publication_enabled' => true]);
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function plan(int $runs, int $price = 500000): \App\Models\SubscriptionPlanVersion
    {
        $v = $this->publishedVersion(['ai_bot', 'order_placement', 'web_ordering', 'analytics'], ['ai_daily_runs' => $runs], $price);
        SubscriptionPlan::query()->whereKey($v->plan_id)->update(['current_version_id' => $v->id]);

        return $v;
    }

    public function test_repeated_model_and_plan_switches_in_a_trial_never_restore_the_daily_quota_or_move_the_trial(): void
    {
        $quota = app(AiDailyRunQuota::class);
        $svc = app(ModelTransitionService::class);
        $admin = (string) $this->admin()->id;
        $b = $this->paygBusiness($this->t0->addDays(5));
        DB::table('businesses')->where('id', $b->id)->update(['trial_started_at' => $this->t0->subDays(9), 'trial_ends_at' => $this->t0->addDays(5)]);
        $b = $b->fresh();
        $trial = [$b->trial_started_at->toDateTimeString(), $b->trial_ends_at->toDateTimeString()];
        $limits = [3, 10, 3, 5];

        $used = 0;
        foreach ($limits as $i => $limit) {
            $svc->switchNow($b->id, 'monthly_subscription', $admin, 'Trial switch to monthly '.$i, "tq-m-{$i}", $this->plan($limit)->id);
            $biz = $b->fresh();
            $this->assertSame($limit, $quota->planLimit($biz), 'the limit is the one of the plan now in force, never a larger leftover');
            $this->assertSame($used, $quota->usedToday($biz), 'the day counter survives the switch');
            while ($quota->reserve($biz)) {
                $used++;
                $this->assertLessThanOrEqual(10, $used, 'never more than the largest plan limit in total for the day');
            }
            $this->assertSame($used, $quota->usedToday($biz));
            $this->assertFalse($quota->reserve($biz), 'a switch never gives the used-up day back');

            $this->advanceTo($this->t0->addSeconds(5)->toDateTimeString());
            $this->voidOpenInvoices($b->id);
            $svc->switchNow($b->id, 'payg', $admin, 'Trial switch to PAYG '.$i, "tq-p-{$i}", null, 'payg_terms');
            $this->assertNull($quota->planLimit($b->fresh()), 'PAYG has no plan limit');
            $this->assertSame($used, $quota->usedToday($b->fresh()), 'the counter is not touched or reset by PAYG');
            $this->advanceTo($this->t0->addSeconds(5)->toDateTimeString());

            $fresh = $b->fresh();
            $this->assertSame($trial, [$fresh->trial_started_at->toDateTimeString(), $fresh->trial_ends_at->toDateTimeString()], 'the trial never restarts or extends');
        }

        $this->assertSame(10, $used, 'across four switches the restaurant got exactly the largest limit, not the sum');
        $this->assertSame(1, DB::table('ai_daily_usage_counters')->where('business_id', $b->id)->count(), 'one counter row for the day');
        $this->assertSame(10, (int) DB::table('ai_daily_usage_counters')->where('business_id', $b->id)->value('runs'));
        $this->assertTrue($b->fresh()->isTrialActive());
    }

    public function test_owner_plan_change_requests_in_a_trial_change_no_limit_and_reset_no_counter(): void
    {
        $quota = app(AiDailyRunQuota::class);
        $basic = $this->plan(3);
        $pro = $this->plan(50, 900000);
        $b = $this->monthlyBusiness();
        DB::table('businesses')->where('id', $b->id)->update(['trial_started_at' => $this->t0->subDays(3), 'trial_ends_at' => $this->t0->addDays(11)]);
        $b = $b->fresh();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $b->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $sub = $this->startSubscription($b, $basic, $this->t0->subDays(3));
        $this->assertTrue($quota->reserve($b->fresh()));
        $this->assertTrue($quota->reserve($b->fresh()));
        $before = [$b->fresh()->trial_started_at->toDateTimeString(), $b->fresh()->trial_ends_at->toDateTimeString()];

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($owner)->withHeaders(['X-Business-Id' => $b->id])
                ->postJson('/api/v1/billing/subscription/plan-change', ['plan_version_id' => $pro->id, 'accepted_price_minor' => 900000, 'consent' => true]);
            $this->actingAs($owner)->withHeaders(['X-Business-Id' => $b->id])->deleteJson('/api/v1/billing/subscription/plan-change');

            $biz = $b->fresh();
            $this->assertSame($basic->id, $sub->fresh()->plan_version_id, 'the plan in force is not switched during the trial');
            $this->assertSame(3, $quota->planLimit($biz), 'the larger plan is not in force, so its limit is not granted');
            $this->assertSame(2, $quota->usedToday($biz), 'the counter is not reset');
            $this->assertSame($before, [$biz->trial_started_at->toDateTimeString(), $biz->trial_ends_at->toDateTimeString()]);
        }
        $this->assertTrue($quota->reserve($b->fresh()));
        $this->assertFalse($quota->reserve($b->fresh()), 'the day is still capped at the plan in force');
    }
}
