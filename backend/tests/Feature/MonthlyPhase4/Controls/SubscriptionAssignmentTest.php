<?php

namespace Tests\Feature\MonthlyPhase4\Controls;

use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Spec §8: SuperAdmin assignment of the first subscription to a restaurant that is already monthly. Never switches a billing model. */
class SubscriptionAssignmentTest extends TestCase
{
    use AdminControlsFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootControls();
    }

    public function test_assigns_a_subscription_audits_it_and_issues_the_initial_invoice(): void
    {
        $business = $this->monthlyBusiness();
        $version = $this->publishedVersion();
        $admin = $this->superAdmin();

        $response = $this->actingAs($admin)->postJson($this->url($business), ['plan_version_id' => $version->id, 'reason' => 'Onboarded by support call'])->assertCreated();
        $response->assertJsonPath('data.replayed', false)->assertJsonPath('data.detail.subscription.plan_version.id', $version->id)->assertJsonPath('data.detail.can_assign', false);

        $subscription = BusinessSubscription::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('current', $subscription->current_guard);
        $this->assertTrue($subscription->grace_allowed);
        $this->assertSame(1, SubscriptionInvoice::where('subscription_id', $subscription->id)->where('kind', 'initial')->count());
        $this->assertSame($response->json('data.result.invoice_id'), SubscriptionInvoice::where('subscription_id', $subscription->id)->value('id'));
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.started')->where('actor_id', $admin->id)->exists());
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.admin_command')->where('reason', 'Onboarded by support call')->where('actor_id', $admin->id)->exists());
    }

    public function test_a_running_trial_is_kept_and_no_invoice_is_issued_before_the_lead_window(): void
    {
        $now = \Carbon\CarbonImmutable::now();
        $business = $this->monthlyBusiness($now->subDays(2), $now->addDays(12));
        $this->actingAs($this->superAdmin())->postJson($this->url($business), ['plan_version_id' => $this->publishedVersion()->id, 'reason' => 'Trial restaurant'])->assertCreated()
            ->assertJsonPath('data.detail.subscription.state', 'trialing')->assertJsonPath('data.result.invoice_id', null);
        $this->assertSame(0, SubscriptionInvoice::count());
    }

    public function test_a_second_assignment_is_refused_and_the_same_key_replays_without_a_second_subscription(): void
    {
        $business = $this->monthlyBusiness();
        $version = $this->publishedVersion();
        $admin = $this->superAdmin();
        $body = ['plan_version_id' => $version->id, 'reason' => 'Onboarded by support call'];

        $this->actingAs($admin)->postJson($this->url($business), $body, $this->idem('assign-1'))->assertCreated();
        $this->actingAs($admin)->postJson($this->url($business), $body, $this->idem('assign-1'))->assertOk()->assertJsonPath('data.replayed', true);
        $this->actingAs($admin)->postJson($this->url($business), $body)->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_ALREADY_CURRENT');
        $this->actingAs($admin)->postJson($this->url($business), ['plan_version_id' => $this->publishedVersion()->id, 'reason' => 'Other plan'], $this->idem('assign-1'))->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertSame(1, BusinessSubscription::where('business_id', $business->id)->count());
        $this->assertSame(1, SubscriptionInvoice::count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.started')->count());
    }

    public function test_payg_and_legacy_restaurants_are_refused_and_nothing_is_written(): void
    {
        $version = $this->publishedVersion();
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);
        $legacy = $this->makeBusiness();
        $admin = $this->superAdmin();

        foreach ([$payg, $legacy] as $business) {
            $this->actingAs($admin)->postJson($this->url($business), ['plan_version_id' => $version->id, 'reason' => 'Should be refused'])
                ->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_NOT_MONTHLY');
        }
        $this->actingAs($admin)->postJson($this->url($payg), ['plan_version_id' => $version->id, 'reason' => 'Should be refused'])->assertJsonPath('error.details.billing_model', 'payg');
        $this->assertSame(0, BusinessSubscription::count());
        $this->assertSame(0, \DB::table('business_commercial_models')->where('business_id', $payg->id)->count());   // never switches a model
        $this->assertFalse(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.admin_command')->exists());
    }

    public function test_validation_unavailable_versions_and_unapproved_businesses(): void
    {
        $business = $this->monthlyBusiness();
        $admin = $this->superAdmin();
        $version = $this->publishedVersion();

        $this->actingAs($admin)->postJson($this->url($business), ['plan_version_id' => $version->id])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->actingAs($admin)->postJson($this->url($business), ['plan_version_id' => 'nope', 'reason' => 'abcd'])->assertStatus(422);
        $this->actingAs($admin)->postJson($this->url($business), ['plan_version_id' => (string) \Illuminate\Support\Str::uuid(), 'reason' => 'abcd'])->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_AVAILABLE');
        $version->plan()->update(['status' => 'archived']);
        $this->actingAs($admin)->postJson($this->url($business), ['plan_version_id' => $version->id, 'reason' => 'archived plan'])->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_AVAILABLE');

        $pending = $this->monthlyBusiness();
        Business::whereKey($pending->id)->update(['approval_status' => 'pending']);
        $this->actingAs($admin)->postJson($this->url($pending), ['plan_version_id' => $this->publishedVersion()->id, 'reason' => 'not yet approved'])->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_NOT_APPROVED');
        $this->actingAs($admin)->postJson($this->url((string) \Illuminate\Support\Str::uuid()), ['plan_version_id' => $version->id, 'reason' => 'no such business'])->assertNotFound();
        $this->assertSame(0, BusinessSubscription::count());
    }

    public function test_reassignment_after_a_closed_subscription_never_repeats_grace_or_the_trial(): void
    {
        $now = \Carbon\CarbonImmutable::now();
        $business = $this->monthlyBusiness($now->subDays(30), $now->subDays(16));        // trial already used up
        $first = $this->startSubscription($business, $this->publishedVersion(), $now->subDays(20));
        $this->assertTrue($first->grace_allowed);
        app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionService::class)->cancelImmediately($first->id, 'closed on request', $this->actor());
        $this->assertNull($first->fresh()->current_guard);

        $this->actingAs($this->superAdmin())->postJson($this->url($business), ['plan_version_id' => $this->publishedVersion()->id, 'reason' => 'Restarted after cancellation'])->assertCreated();
        $second = BusinessSubscription::where('business_id', $business->id)->where('current_guard', 'current')->firstOrFail();
        $this->assertFalse($second->grace_allowed, 'A-2: grace is granted once per restaurant');
        $this->assertSame('expired', $this->actingAs($this->superAdmin())->getJson($this->url($business))->json('data.subscription.state'));
    }

    public function test_the_detail_read_describes_a_monthly_restaurant_without_a_subscription(): void
    {
        $business = $this->monthlyBusiness();
        $this->actingAs($this->superAdmin())->getJson($this->url($business))->assertOk()
            ->assertJsonPath('data.billing_model', 'monthly_subscription')->assertJsonPath('data.can_assign', true)->assertJsonPath('data.subscription', null);
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);
        $this->actingAs($this->superAdmin())->getJson($this->url($payg))->assertOk()->assertJsonPath('data.billing_model', 'payg')->assertJsonPath('data.can_assign', false);
    }
}
