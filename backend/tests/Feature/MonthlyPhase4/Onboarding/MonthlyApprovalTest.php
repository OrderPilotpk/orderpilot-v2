<?php

namespace Tests\Feature\MonthlyPhase4\Onboarding;

use App\Domain\CommercialBilling\BillingModeService;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessMember;
use App\Models\BusinessSignupPricingConsent;
use App\Models\BusinessSubscription;
use App\Models\BusinessWallet;
use App\Models\CommercialAuditRecord;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestMonthlyEnrollment;
use Tests\TestCase;

class MonthlyApprovalTest extends TestCase
{
    use OnboardingFixtures;
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        $this->superAdmin = User::factory()->create(['is_superadmin' => true]);
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->useEnrollmentDouble();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TestMonthlyEnrollment::reset();
        parent::tearDown();
    }

    private function approve(Business $business, array $body = ['commercial_model' => 'monthly_subscription'], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $body);
    }

    /** @return array<string, int> row counts of everything a monthly approval must not have written, plus what it must have */
    private function footprint(Business $business): array
    {
        return [
            'legacy_subscriptions' => Subscription::where('business_id', $business->id)->count(),
            'pricing_versions' => BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count(),
            'billing_modes' => BusinessBillingMode::where('business_id', $business->id)->count(),
            'wallets' => BusinessWallet::withoutGlobalScopes()->where('business_id', $business->id)->count(),
            'model_rows' => BusinessCommercialModel::where('business_id', $business->id)->count(),
            'subscriptions' => BusinessSubscription::where('business_id', $business->id)->count(),
            'audits' => CommercialAuditRecord::where('business_id', $business->id)->where('action', 'business.approved_monthly')->count(),
        ];
    }

    private function assertUntouchedPending(Business $business): void
    {
        $fresh = $business->fresh();
        $this->assertSame(['pending', false, null, null], [$fresh->approval_status, (bool) $fresh->is_active, $fresh->trial_started_at, $fresh->trial_ends_at]);
        $this->assertSame(array_fill_keys(array_keys($this->footprint($business)), 0), $this->footprint($business));
    }

    public function test_with_the_control_off_the_approval_is_the_existing_payg_flow_and_monthly_input_is_ignored(): void
    {
        $business = $this->pendingBusiness('Off Grill');

        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'plan_id' => 'business', 'trial_days' => 14])->assertOk()->assertJsonPath('data.commercial_pricing', 'applied');

        $f = $this->footprint($business);
        $this->assertSame(1, $f['legacy_subscriptions'], 'the existing zero-amount compatibility row');
        $this->assertSame(2, $f['pricing_versions']);
        $this->assertSame(1, $f['billing_modes']);
        $this->assertSame([0, 0, 0], [$f['model_rows'], $f['subscriptions'], $f['audits']]);
        $this->assertTrue(app(BillingModeService::class)->isPrepaid((string) $business->id));
    }

    public function test_with_the_control_on_the_model_must_be_confirmed_and_weekly_is_not_offered(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Confirm Grill');

        $this->approve($business, [])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->approve($business, ['commercial_model' => 'legacy_weekly'])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->approve($business, ['commercial_model' => 'weekly'])->assertStatus(422);
        $this->assertUntouchedPending($business);
    }

    public function test_monthly_approval_defaults_to_the_applicants_version_and_writes_exactly_the_monthly_records(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan(500000);
        $business = $this->pendingBusiness('Monthly Grill', $version);
        Carbon::setTestNow('2026-12-20 10:00:00');

        $response = $this->approve($business)->assertOk();

        $response->assertJsonPath('data.commercial_model', 'monthly_subscription')->assertJsonPath('data.commercial_pricing', 'not_applicable')
            ->assertJsonPath('data.subscription.plan_version_id', $version->id);
        $fresh = $business->fresh();
        $this->assertSame(['approved', true], [$fresh->approval_status, (bool) $fresh->is_active]);
        $this->assertSame('2026-12-20 10:00:00', $fresh->trial_started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-03 10:00:00', $fresh->trial_ends_at->format('Y-m-d H:i:s'));

        $this->assertSame(
            ['legacy_subscriptions' => 0, 'pricing_versions' => 0, 'billing_modes' => 0, 'wallets' => 0, 'model_rows' => 1, 'subscriptions' => 1, 'audits' => 1],
            $this->footprint($business)
        );
        $row = BusinessCommercialModel::where('business_id', $business->id)->firstOrFail();
        $this->assertSame([1, 'monthly_subscription', 'onboarding', (string) $this->superAdmin->id], [$row->sequence, $row->model, $row->source, $row->set_by_id]);
        $subscription = BusinessSubscription::where('business_id', $business->id)->firstOrFail();
        $this->assertSame([$version->id, $version->plan_id], [$subscription->plan_version_id, $subscription->plan_id]);
        $this->assertSame($fresh->trial_ends_at->toIso8601String(), $subscription->trial_ends_at->toIso8601String());
        $this->assertTrue(app(BillingModeService::class)->isMonthly((string) $business->id));
        $this->assertSame('onboarding', TestMonthlyEnrollment::$calls[0]['source']);

        $consent = BusinessSignupPricingConsent::where('business_id', $business->id)->firstOrFail();
        $this->assertSame([$version->id, false], [$consent->confirmed_plan_version_id, $consent->reconsent_required]);
    }

    public function test_a_different_plan_needs_a_reason_and_a_reconsent_decision(): void
    {
        $this->onboardingOn();
        $asked = $this->publicPlan(500000);
        $other = $this->publicPlan(900000, 'private', 'Bespoke');
        $business = $this->pendingBusiness('Changed Grill', $asked);

        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $other->id])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $other->id, 'reason' => 'Agreed a custom plan by phone'])->assertStatus(422);
        $this->assertUntouchedPending($business);

        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $other->id, 'reason' => 'Agreed a custom plan by phone', 'reconsent_required' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED');
        $this->assertUntouchedPending($business);
        // Policy change (fresh consent): a plan the applicant did not accept needs their acceptance before approval, which then follows.
        $this->ownerAcceptsUpdatedTerms($business);
        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $other->id, 'reason' => 'Agreed a custom plan by phone', 'reconsent_required' => true])->assertOk();

        $this->assertSame($other->id, BusinessSubscription::where('business_id', $business->id)->value('plan_version_id'));
        $consent = BusinessSignupPricingConsent::where('business_id', $business->id)->firstOrFail();
        // The consent row now holds the latest acceptance (the owner accepted the new plan); the earlier one lives in the selection history.
        $this->assertSame([$other->id, $other->id, false], [$consent->plan_version_id, $consent->confirmed_plan_version_id, $consent->reconsent_required]);
        $audit = CommercialAuditRecord::where('business_id', $business->id)->where('action', 'business.approved_monthly')->firstOrFail();
        $this->assertSame('Agreed a custom plan by phone', $audit->reason);
    }

    public function test_an_applicant_without_a_consent_needs_an_explicit_plan_and_a_reason(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('No Choice Grill');
        $version = $this->publicPlan();

        $this->approve($business)->assertStatus(422);
        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $version->id])->assertStatus(422);
        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $version->id, 'reason' => 'Chosen on the call', 'reconsent_required' => false])->assertOk();
        $this->assertSame(1, $this->footprint($business)['subscriptions']);
    }

    public function test_the_trial_is_always_fourteen_days(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Trial Grill', $this->publicPlan());

        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'trial_days' => 7])->assertStatus(422);
        $this->assertUntouchedPending($business);
        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'trial_days' => 14])->assertOk();
        $fresh = $business->fresh();
        $this->assertSame(14, (int) round($fresh->trial_started_at->diffInDays($fresh->trial_ends_at)));
    }

    public function test_a_restored_business_keeps_its_original_trial_dates(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Restored Grill', $this->publicPlan());
        $business->forceFill(['trial_started_at' => now()->subDays(40), 'trial_ends_at' => now()->subDays(26)])->save();
        $ends = $business->fresh()->trial_ends_at->toIso8601String();

        $this->approve($business)->assertOk();
        $this->assertSame($ends, $business->fresh()->trial_ends_at->toIso8601String());
    }

    public function test_payg_confirmed_with_the_control_on_is_the_unchanged_payg_approval(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Payg Grill', $this->publicPlan());

        $this->approve($business, ['commercial_model' => 'payg', 'plan_id' => 'business', 'reason' => 'Applicant chose monthly; owner moved them to PAYG', 'reconsent_required' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED');
        // Policy change (fresh consent): moving a monthly applicant to PAYG needs their acceptance first.
        $this->ownerAcceptsUpdatedTerms($business);
        $this->approve($business, ['commercial_model' => 'payg', 'plan_id' => 'business', 'reason' => 'Applicant chose monthly; owner moved them to PAYG', 'reconsent_required' => true])->assertOk()->assertJsonPath('data.commercial_pricing', 'applied');

        $f = $this->footprint($business);
        $this->assertSame([1, 2, 1], [$f['legacy_subscriptions'], $f['pricing_versions'], $f['billing_modes']]);
        $this->assertSame([0, 0, 0], [$f['model_rows'], $f['subscriptions'], $f['audits']]);
        $this->assertTrue(app(BillingModeService::class)->isPrepaid((string) $business->id));
        $this->assertSame(0, TestMonthlyEnrollment::$calls === [] ? 0 : 1);
    }

    public function test_approving_twice_is_a_conflict_that_changes_nothing(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Twice Grill', $this->publicPlan());
        $this->approve($business)->assertOk();
        $before = $this->footprint($business);
        $ends = $business->fresh()->trial_ends_at->toIso8601String();

        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_ALREADY_APPROVED');

        $this->assertSame($before, $this->footprint($business));
        $this->assertSame($ends, $business->fresh()->trial_ends_at->toIso8601String());
        $this->assertCount(1, TestMonthlyEnrollment::$calls);
    }

    public function test_a_rejected_or_existing_commercial_model_is_never_migrated_by_approval(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Existing Grill', $this->publicPlan());
        BusinessBillingMode::create(['business_id' => $business->id, 'mode' => BusinessBillingMode::MODE_PREPAID, 'source' => BusinessBillingMode::SOURCE_NEW, 'effective_from' => now()->subDay(), 'reason' => 'x']);

        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'MONTHLY_ONBOARDING_NOT_NEW');
        $this->assertSame('pending', $business->fresh()->approval_status);
        $this->assertSame(0, $this->footprint($business)['subscriptions']);

        $other = $this->pendingBusiness('Rejected Grill', $this->publicPlan());
        $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$other->id}/reject")->assertOk();
        $this->approve($other)->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_NOT_PENDING');
    }

    public function test_an_archived_or_unpublished_plan_cannot_be_approved_onto(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan();
        $business = $this->pendingBusiness('Archive Grill', $version);
        SubscriptionPlan::find($version->plan_id)->update(['status' => 'archived']);

        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'PLAN_NOT_AVAILABLE');
        $this->assertUntouchedPending($business);

        $this->approve($business, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => (string) \Illuminate\Support\Str::uuid(), 'reason' => 'x y z', 'reconsent_required' => false])->assertStatus(409);
        $this->assertUntouchedPending($business);
    }

    /** @return array<string, array{0: callable(): void}> */
    public static function failurePoints(): array
    {
        return [
            'enrollment' => ['enroll'],
            'business save' => ['business'],
            'model history row' => ['model'],
            'consent confirmation' => ['consent'],
            'audit record' => ['audit'],
        ];
    }

    /** @dataProvider failurePoints */
    public function test_a_failure_at_any_step_rolls_everything_back(string $step): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Atomic Grill '.$step, $this->publicPlan());
        $boom = new \RuntimeException('injected '.$step);
        match ($step) {
            'enroll' => TestMonthlyEnrollment::$failWith = $boom,
            'business' => Business::saving(function (Business $b) use ($boom) {
                if ($b->approval_status === 'approved') {
                    throw $boom;
                }
            }),
            'model' => BusinessCommercialModel::creating(function () use ($boom) {
                throw $boom;
            }),
            'consent' => BusinessSignupPricingConsent::updating(function () use ($boom) {
                throw $boom;
            }),
            'audit' => CommercialAuditRecord::creating(function () use ($boom) {
                throw $boom;
            }),
        };

        try {
            $this->withoutExceptionHandling()->approve($business);
            $this->fail('the injected failure should have surfaced');
        } catch (\RuntimeException $e) {
            $this->assertSame('injected '.$step, $e->getMessage());
        }

        $this->assertUntouchedPending($business);
        $consent = BusinessSignupPricingConsent::where('business_id', $business->id)->firstOrFail();
        $this->assertNull($consent->confirmed_plan_version_id);
    }

    public function test_after_a_failed_attempt_a_retry_succeeds_once(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Retry Grill', $this->publicPlan());
        TestMonthlyEnrollment::$failWith = new \RuntimeException('down');
        try {
            $this->withoutExceptionHandling()->approve($business);
        } catch (\RuntimeException) {
        }
        TestMonthlyEnrollment::$failWith = null;

        $this->approve($business)->assertOk();
        $this->approve($business)->assertStatus(409);
        $this->assertSame(['model_rows' => 1, 'subscriptions' => 1], array_intersect_key($this->footprint($business), ['model_rows' => 1, 'subscriptions' => 1]));
    }

    public function test_only_a_superadmin_may_approve_or_read_the_context(): void
    {
        $this->onboardingOn();
        $business = $this->pendingBusiness('Guarded Grill', $this->publicPlan());
        $owner = BusinessMember::where('business_id', $business->id)->firstOrFail()->user;

        $this->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", ['commercial_model' => 'monthly_subscription'])->assertStatus(401);
        $this->actingAs($owner)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", ['commercial_model' => 'monthly_subscription'])->assertStatus(403);
        $this->actingAs($owner)->getJson("/api/v1/superadmin/businesses/{$business->id}/approval-context")->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/superadmin/businesses/{$business->id}/approval-context")->assertStatus(401);
        $this->assertUntouchedPending($business);
    }

    public function test_one_restaurant_cannot_approve_or_read_another_and_the_owner_cannot_self_approve(): void
    {
        $this->onboardingOn();
        $a = $this->pendingBusiness('Alpha Grill', $this->publicPlan());
        $b = $this->pendingBusiness('Beta Grill', $this->publicPlan());
        $ownerA = BusinessMember::where('business_id', $a->id)->firstOrFail()->user;

        $this->actingAs($ownerA)->withHeader('X-Business-Id', $b->id)->postJson("/api/v1/superadmin/businesses/{$b->id}/approve", ['commercial_model' => 'monthly_subscription'])->assertStatus(403);
        $this->assertUntouchedPending($a);
        $this->assertUntouchedPending($b);
        $this->approve($a)->assertOk();
        $this->assertUntouchedPending($b);
    }

    public function test_the_approval_context_describes_the_request_and_the_assignable_plans(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan(500000, 'public', 'Growth');
        $private = $this->publicPlan(800000, 'private', 'Bespoke');
        $business = $this->pendingBusiness('Context Grill', $version);

        $r = $this->actingAs($this->superAdmin)->getJson("/api/v1/superadmin/businesses/{$business->id}/approval-context")->assertOk();

        $r->assertJsonPath('data.monthly_onboarding_enabled', true)->assertJsonPath('data.requested.plan_version_id', $version->id)->assertJsonPath('data.requested.price_minor', 500000)
            ->assertJsonPath('data.requested.still_available', true)->assertJsonPath('data.models', ['monthly_subscription', 'payg'])->assertJsonPath('data.trial_days', 14);
        $this->assertEqualsCanonicalizing([$version->id, $private->id], array_column($r->json('data.plan_options'), 'plan_version_id'));

        $this->onboardingOn(false);
        $this->actingAs($this->superAdmin)->getJson("/api/v1/superadmin/businesses/{$business->id}/approval-context")->assertOk()->assertJsonPath('data.models', ['payg']);
        $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses/'.\Illuminate\Support\Str::uuid().'/approval-context')->assertStatus(404);
    }

    public function test_the_signup_and_approval_work_with_prepaid_onboarding_off_because_monthly_does_not_need_it(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $this->onboardingOn();
        $business = $this->pendingBusiness('No Prepaid Grill', $this->publicPlan());

        $this->approve($business)->assertOk();
        $this->assertSame(1, DB::table('business_subscriptions')->where('business_id', $business->id)->count());
    }
}
