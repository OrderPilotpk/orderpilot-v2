<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\TestCase;

/** The owner changes plan without any SuperAdmin approval: scheduled at the renewal boundary, price consent recorded, nothing charged or switched now. */
class SelfServicePlanChangeTest extends TestCase
{
    use LifecycleFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.monthly.servicing_enabled' => true]);
    }

    private function published(array $features, int $price, string $name): SubscriptionPlanVersion
    {
        $v = $this->publishedVersion($features, [], $price, $name);
        SubscriptionPlan::query()->whereKey($v->plan_id)->update(['current_version_id' => $v->id]);

        return $v;
    }

    private function asUser(User $u, $b, string $method, array $body = [], array $headers = [])
    {
        return $this->actingAs($u)->withHeaders(['X-Business-Id' => $b->id] + $headers)->json($method, '/api/v1/billing/subscription/plan-change', $body);
    }

    /** @return array{0: \App\Models\Business, 1: User, 2: array<string, SubscriptionPlanVersion>} */
    private function world(): array
    {
        $plans = ['basic' => $this->published(['ai_bot', 'order_placement'], 300000, 'WhatsApp'), 'pro' => $this->published(['ai_bot', 'order_placement', 'analytics'], 900000, 'Premium')];
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $sub = $this->startSubscription($business, $plans['basic']);
        app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionService::class)->grantComplimentary($sub->id, 1, 'fixture coverage', $this->actor(), null, CarbonImmutable::now());

        return [$business, $owner, $plans];
    }

    public function test_the_owner_schedules_a_change_at_the_renewal_boundary_without_approval_and_can_withdraw_it(): void
    {
        [$business, $owner, $plans] = $this->world();
        $body = ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true];

        $this->asUser($owner, $business, 'POST', $body)->assertOk()->assertJsonPath('data.subscription.scheduled_change.plan.name', 'Premium');
        $sub = BusinessSubscription::query()->where('business_id', $business->id)->first();
        $covered = app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodAppender::class)->coveredUntil($sub);
        $this->assertTrue($sub->scheduled_effective_period_start->equalTo($covered), 'starts at the renewal boundary, never mid-period');
        $this->assertSame($plans['basic']->id, $sub->plan_version_id, 'the current plan is untouched until then');
        $this->assertDatabaseHas('commercial_audit_records', ['business_id' => $business->id, 'action' => 'subscription.plan_change_scheduled']);

        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['basic']->id, 'accepted_price_minor' => 300000, 'consent' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'PLAN_CHANGE_ALREADY_SCHEDULED');

        $this->asUser($owner, $business, 'DELETE')->assertOk()->assertJsonPath('data.subscription.scheduled_change', null);
        $this->assertNull(BusinessSubscription::query()->where('business_id', $business->id)->value('scheduled_plan_version_id'));
    }

    public function test_consent_and_the_accepted_price_are_required_and_must_match(): void
    {
        [$business, $owner, $plans] = $this->world();

        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000])->assertStatus(422);
        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => false])->assertStatus(422);
        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 100, 'consent' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_TERMS_CHANGED');
        $this->assertNull(BusinessSubscription::query()->where('business_id', $business->id)->value('scheduled_plan_version_id'));
    }

    public function test_unpublished_or_current_versions_and_non_owners_are_refused(): void
    {
        [$business, $owner, $plans] = $this->world();
        $manager = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $body = ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true];

        $this->asUser($manager, $business, 'POST', $body)->assertStatus(403);
        $this->asUser($manager, $business, 'DELETE')->assertStatus(403);
        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['basic']->id, 'accepted_price_minor' => 300000, 'consent' => true])
            ->assertStatus(422)->assertJsonPath('error.code', 'PLAN_CHANGE_SAME_VERSION');
        $this->asUser($owner, $business, 'POST', ['plan_version_id' => (string) \Illuminate\Support\Str::uuid(), 'accepted_price_minor' => 1, 'consent' => true])
            ->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_AVAILABLE');
        SubscriptionPlanVersion::query()->whereKey($plans['pro']->id)->update(['status' => SubscriptionPlanVersion::STATUS_SUPERSEDED]);
        $this->asUser($owner, $business, 'POST', $body)->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_AVAILABLE');
    }

    public function test_a_cancelling_subscription_cannot_be_moved_and_a_second_restaurant_is_untouched(): void
    {
        [$business, $owner, $plans] = $this->world();
        [$other, $otherOwner] = $this->world();
        $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->postJson('/api/v1/billing/subscription/cancel', [])->assertOk();

        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_CANCELLING');
        $this->assertNull(BusinessSubscription::query()->where('business_id', $other->id)->value('scheduled_plan_version_id'));
        // another restaurant's owner cannot act on this business by header
        $this->asUser($otherOwner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true])->assertStatus(403);
    }

    public function test_a_private_plan_is_not_self_service_and_a_legacy_pending_request_is_superseded(): void
    {
        [$business, $owner, $plans] = $this->world();
        $private = $this->published(['ai_bot', 'order_placement', 'analytics'], 500000, 'Bespoke');
        SubscriptionPlan::query()->whereKey($private->plan_id)->update(['visibility' => SubscriptionPlan::VISIBILITY_PRIVATE]);
        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $private->id, 'accepted_price_minor' => 500000, 'consent' => true])
            ->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_AVAILABLE');
        $this->assertNull(BusinessSubscription::query()->where('business_id', $business->id)->value('scheduled_plan_version_id'));

        config(['commercial_billing.subscription.upgrade_requests_enabled' => true]);   // a request created before retirement
        $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->postJson('/api/v1/billing/subscription/upgrade-requests', ['feature' => 'plan_change', 'plan_version_id' => $plans['pro']->id])->assertStatus(201);
        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true])->assertOk();
        $this->assertSame('withdrawn', \App\Models\SubscriptionUpgradeRequest::query()->where('business_id', $business->id)->value('status'));
        $this->assertDatabaseHas('commercial_audit_records', ['business_id' => $business->id, 'action' => 'subscription.plan_change_scheduled']);
    }

    public function test_a_payg_restaurant_has_no_self_service_plan_change(): void
    {
        [, , $plans] = $this->world();
        $business = \App\Models\Business::create(['name' => 'Payg '.uniqid(), 'slug' => 'payg-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);
        $this->asUser($user, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true])->assertStatus(404);
    }

    public function test_when_the_next_invoice_is_already_issued_the_change_starts_at_the_following_renewal_and_the_invoice_is_untouched(): void
    {
        [$business, $owner, $plans] = $this->world();
        $sub = BusinessSubscription::query()->where('business_id', $business->id)->first();
        $covered = app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodAppender::class)->coveredUntil($sub);
        $invoice = app(\App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService::class)->issueDue($sub->id, $covered->subDays(3));
        $this->assertNotNull($invoice, 'the renewal invoice is issued inside the lead window');

        $r = $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->getJson('/api/v1/billing/subscription/plan-change/preview?plan_version_id='.$plans['pro']->id)->assertOk();
        $effective = CarbonImmutable::parse($r->json('data.effective_start'));
        $this->assertTrue($effective->greaterThan($covered), 'after the issued renewal invoice, not at it');
        $this->assertSame('upgrade', $r->json('data.direction'));

        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true])->assertOk();
        $fresh = BusinessSubscription::query()->where('business_id', $business->id)->first();
        $this->assertTrue($fresh->scheduled_effective_period_start->equalTo($effective));
        $this->assertSame($plans['basic']->id, \App\Models\SubscriptionInvoice::query()->whereKey($invoice->id)->value('plan_version_id'), 'the issued invoice keeps the plan it was issued on');
    }

    public function test_a_downgrade_is_scheduled_the_same_way_and_a_pending_payment_is_left_untouched(): void
    {
        [$business, $owner, $plans] = $this->world();
        $sub = BusinessSubscription::query()->where('business_id', $business->id)->first();
        $payment = $this->verifiedPayment($sub, $plans['basic'], CarbonImmutable::now()->addMonth());
        $before = $payment->fresh()->only(['status', 'amount_minor', 'accepted_plan_version_id', 'subscription_invoice_id']);
        $cheaper = $this->published(['ai_bot'], 100000, 'Lite');

        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $cheaper->id, 'accepted_price_minor' => 100000, 'consent' => true])->assertOk();
        $fresh = BusinessSubscription::query()->where('business_id', $business->id)->first();
        $this->assertSame($cheaper->id, $fresh->scheduled_plan_version_id);
        $this->assertSame($plans['basic']->id, $fresh->plan_version_id, 'still on the paid plan until the renewal');
        $this->assertSame($before, $payment->fresh()->only(['status', 'amount_minor', 'accepted_plan_version_id', 'subscription_invoice_id']), 'the payment and its invoice are untouched');
    }

    public function test_old_and_new_workflows_cannot_create_conflicting_scheduled_changes(): void
    {
        [$business, $owner, $plans] = $this->world();
        config(['commercial_billing.subscription.upgrade_requests_enabled' => true]);
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $req = fn () => $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->postJson('/api/v1/billing/subscription/upgrade-requests', ['feature' => 'plan_change', 'plan_version_id' => $plans['pro']->id]);

        // a legacy request pending, then the owner's own change wins, and approving the old one afterwards cannot schedule a second change
        $id = $req()->assertStatus(201)->json('data.id');
        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true])->assertOk();
        $this->actingAs($admin)->postJson("/api/v1/superadmin/subscription-billing/upgrade-requests/$id/approve", ['note' => 'late approval'])->assertStatus(409);
        $this->assertSame(1, \App\Models\SubscriptionUpgradeRequest::query()->where('business_id', $business->id)->count());
        $this->assertSame('withdrawn', \App\Models\SubscriptionUpgradeRequest::find($id)->status);

        // while a change is scheduled no new legacy request can be created, and a second self-service change is refused
        $req()->assertStatus(409)->assertJsonPath('error.code', 'PLAN_CHANGE_ALREADY_SCHEDULED');
        $this->asUser($owner, $business, 'POST', ['plan_version_id' => $plans['pro']->id, 'accepted_price_minor' => 900000, 'consent' => true])->assertStatus(409)->assertJsonPath('error.code', 'PLAN_CHANGE_ALREADY_SCHEDULED');
        $this->assertSame($plans['pro']->id, BusinessSubscription::query()->where('business_id', $business->id)->value('scheduled_plan_version_id'));
    }

    public function test_legacy_upgrade_requests_can_be_retired_without_losing_history(): void
    {
        [$business, $owner, $plans] = $this->world();
        $this->assertFalse(config('commercial_billing.subscription.upgrade_requests_enabled'), 'retired by default');

        $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->postJson('/api/v1/billing/subscription/upgrade-requests', ['feature' => 'plan_change', 'plan_version_id' => $plans['pro']->id])
            ->assertStatus(410)->assertJsonPath('error.code', 'UPGRADE_REQUESTS_RETIRED');
        $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->getJson('/api/v1/billing/subscription/upgrade-requests')->assertOk();
    }
}
