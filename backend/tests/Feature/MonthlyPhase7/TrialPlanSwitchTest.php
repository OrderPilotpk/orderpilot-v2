<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\TestCase;

/** Choosing another plan during the free trial never restarts or extends the trial and never resets the plan the restaurant is on. */
class TrialPlanSwitchTest extends TestCase
{
    use LifecycleFixtures;
    use RefreshDatabase;

    public function test_a_plan_change_in_the_trial_keeps_the_trial_dates_and_the_current_plan(): void
    {
        config(['commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.monthly.servicing_enabled' => true]);
        $basic = $this->publishedVersion(['ai_bot', 'order_placement'], [], 300000, 'WhatsApp');
        $pro = $this->publishedVersion(['ai_bot', 'order_placement', 'analytics'], [], 900000, 'Premium');
        SubscriptionPlan::query()->whereKey($basic->plan_id)->update(['current_version_id' => $basic->id]);
        SubscriptionPlan::query()->whereKey($pro->plan_id)->update(['current_version_id' => $pro->id]);
        $start = CarbonImmutable::now()->subDays(3)->startOfSecond();
        $end = $start->addDays(14);
        $business = $this->monthlyBusiness(null, null, 'UTC');
        \Illuminate\Support\Facades\DB::table('businesses')->where('id', $business->id)->update(['trial_started_at' => $start, 'trial_ends_at' => $end]);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $sub = $this->startSubscription($business, $basic);
        $before = $sub->fresh();

        $response = $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])
            ->postJson('/api/v1/billing/subscription/plan-change', ['plan_version_id' => $pro->id, 'accepted_price_minor' => 900000, 'consent' => true]);

        $this->assertContains($response->status(), [200, 409], 'scheduled for the boundary, or refused until one exists; never applied now');
        $fresh = $business->fresh();
        $this->assertTrue($fresh->trial_started_at->equalTo($start) && $fresh->trial_ends_at->equalTo($end), 'the business trial dates are untouched');
        $after = BusinessSubscription::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame($before->plan_version_id, $after->plan_version_id, 'the current plan is not switched in the trial');
        $this->assertEquals($before->trial_ends_at?->toIso8601String(), $after->trial_ends_at?->toIso8601String(), 'no new trial on the subscription');
        $this->assertEquals($before->current_period_start ?? null, $after->current_period_start ?? null);
    }
}
