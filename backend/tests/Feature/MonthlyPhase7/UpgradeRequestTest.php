<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Models\BusinessMember;
use App\Models\SubscriptionUpgradeRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\TestCase;

/**
 * A locked feature recommends the published plans that unlock it (computed from the published plan data), and the owner may ask for one.
 * The request is decided by a SuperAdmin and changes neither money nor access: the plan change itself stays the existing scheduled one.
 */
class UpgradeRequestTest extends TestCase
{
    use LifecycleFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.subscription.upgrade_requests_enabled' => true]);
    }

    /** A published plan as the public API sees it: its current version is the published one. */
    private function published(array $features, int $price, string $name): \App\Models\SubscriptionPlanVersion
    {
        $v = $this->publishedVersion($features, [], $price, $name);
        \App\Models\SubscriptionPlan::query()->whereKey($v->plan_id)->update(['current_version_id' => $v->id]);

        return $v;
    }

    private function asOwner(User $u, $b, string $method, string $uri, array $body = [])
    {
        return $this->actingAs($u)->withHeaders(['X-Business-Id' => $b->id])->json($method, '/api/v1/billing/subscription/'.$uri, $body);
    }

    /** @return array{0: \App\Models\Business, 1: User, 2: array<string, \App\Models\SubscriptionPlanVersion>} */
    private function world(): array
    {
        $plans = [
            'whatsapp' => $this->published(['ai_bot', 'order_placement'], 300000, 'WhatsApp'),
            'qrweb' => $this->published(['public_storefront', 'web_ordering', 'table_ordering', 'website_customization'], 400000, 'QR and Web'),
            'premium' => $this->published(['ai_bot', 'order_placement', 'public_storefront', 'web_ordering', 'table_ordering', 'website_customization', 'analytics'], 900000, 'Premium'),
        ];
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $subscription = $this->startSubscription($business, $plans['whatsapp']);
        app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionService::class)->grantComplimentary($subscription->id, 1, 'fixture coverage', $this->actor(), null, CarbonImmutable::now());   // a covered period: a plan change needs a renewal boundary

        return [$business, $owner, $plans];
    }

    public function test_the_change_plan_window_lists_every_published_plan_and_a_request_for_any_of_them_is_accepted(): void
    {
        [$business, $owner, $plans] = $this->world();

        $r = $this->asOwner($owner, $business, 'GET', 'recommendations?feature=plan_change')->assertOk();
        $this->assertEqualsCanonicalizing(array_map(fn ($p) => $p->id, array_values($plans)), array_column($r->json('data.plans'), 'plan_version_id'));
        $this->assertTrue(collect($r->json('data.plans'))->firstWhere('plan_version_id', $plans['whatsapp']->id)['is_current']);

        $this->asOwner($owner, $business, 'POST', 'upgrade-requests', ['feature' => 'plan_change', 'plan_version_id' => $plans['qrweb']->id, 'note' => 'Asked from Website'])
            ->assertStatus(201)->assertJsonPath('data.feature', 'plan_change');
    }

    public function test_a_locked_feature_recommends_exactly_the_published_plans_that_unlock_it_cheapest_first(): void
    {
        [$business, $owner, $plans] = $this->world();

        $r = $this->asOwner($owner, $business, 'GET', 'recommendations?feature=website_customization')->assertOk();
        $this->assertSame([$plans['qrweb']->id, $plans['premium']->id], array_column($r->json('data.plans'), 'plan_version_id'));
        $this->assertSame('Website customization', $r->json('data.label'));
        $this->assertNotEmpty($r->json('data.description'));

        // the current WhatsApp-only plan never recommends itself; a feature it already has recommends the other plans that include it
        $ai = $this->asOwner($owner, $business, 'GET', 'recommendations?feature=ai_bot')->assertOk();
        $this->assertTrue(collect($ai->json('data.plans'))->firstWhere('plan_version_id', $plans['whatsapp']->id)['is_current']);
    }

    public function test_a_newly_published_package_is_recommended_without_any_code_change_and_unpublished_ones_never_are(): void
    {
        [$business, $owner] = $this->world();
        $custom = $this->published(['public_storefront', 'website_customization'], 150000, 'Branded page');

        $ids = array_column($this->asOwner($owner, $business, 'GET', 'recommendations?feature=website_customization')->json('data.plans'), 'plan_version_id');
        $this->assertSame($custom->id, $ids[0]);

        config(['commercial_billing.monthly.plan_publication_enabled' => false]);
        $this->assertSame([], $this->asOwner($owner, $business, 'GET', 'recommendations?feature=website_customization')->json('data.plans'));
    }

    public function test_the_owner_asks_once_an_admin_decides_and_nothing_financial_changes(): void
    {
        [$business, $owner, $plans] = $this->world();
        $before = [\DB::table('subscription_invoices')->count(), \DB::table('subscription_payments')->count(), \DB::table('subscription_periods')->count(), \DB::table('business_subscriptions')->value('plan_version_id')];

        $this->asOwner($owner, $business, 'POST', 'upgrade-requests', ['feature' => 'website_customization', 'plan_version_id' => $plans['whatsapp']->id])->assertStatus(422);   // not an unlocking plan
        $first = $this->asOwner($owner, $business, 'POST', 'upgrade-requests', ['feature' => 'website_customization', 'plan_version_id' => $plans['qrweb']->id, 'note' => 'We want our colours'])->assertStatus(201);
        $again = $this->asOwner($owner, $business, 'POST', 'upgrade-requests', ['feature' => 'website_customization', 'plan_version_id' => $plans['premium']->id])->assertOk();
        $this->assertSame($first->json('data.id'), $again->json('data.id'), 'one pending request per feature');
        $this->assertSame(1, SubscriptionUpgradeRequest::count());

        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $id = $first->json('data.id');
        $base = '/api/v1/superadmin/subscription-billing/upgrade-requests';
        $list = $this->actingAs($admin)->getJson($base)->assertOk();
        $this->assertSame('QR and Web', $list->json('data.0.requested_plan.name'));
        $this->assertSame('WhatsApp', $list->json('data.0.current_plan.name'));
        $this->assertSame(100000, $list->json('data.0.price_delta_minor'));
        $this->assertSame($business->name, $list->json('data.0.restaurant.name'));
        $this->assertFalse($list->json('data.0.activated'));

        $this->actingAs($admin)->postJson("$base/$id/approve", [])->assertStatus(422);   // a note is required
        $this->assertSame($before, $this->money($plans), 'a request, and a refused decision, change nothing');
        $this->actingAs($admin)->postJson("$base/$id/approve", ['note' => 'Agreed with the owner'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($admin)->postJson("$base/$id/reject", ['note' => 'again'])->assertStatus(409);

        // approving SCHEDULED the existing plan change; the plan itself has not switched, and no invoice, payment or period was touched
        $sub = \App\Models\BusinessSubscription::query()->where('business_id', $business->id)->first();
        $this->assertSame($plans['qrweb']->id, $sub->scheduled_plan_version_id);
        $this->assertSame($plans['whatsapp']->id, $sub->plan_version_id);
        $after = $this->actingAs($admin)->getJson("$base?status=approved")->assertOk();
        $this->assertNotNull($after->json('data.0.scheduled_effective_start'));
        $this->assertNotNull($after->json('data.0.subscription_scheduled_for'));
        $this->assertFalse($after->json('data.0.activated'));
        $this->assertSame([\DB::table('subscription_invoices')->count(), \DB::table('subscription_payments')->count(), \DB::table('subscription_periods')->count()], array_slice($before, 0, 3));
    }

    public function test_rejecting_records_why_and_schedules_nothing(): void
    {
        [$business, $owner, $plans] = $this->world();
        $id = $this->asOwner($owner, $business, 'POST', 'upgrade-requests', ['feature' => 'website_customization', 'plan_version_id' => $plans['premium']->id])->json('data.id');
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $this->actingAs($admin)->postJson("/api/v1/superadmin/subscription-billing/upgrade-requests/$id/reject", ['note' => 'Not this plan'])->assertOk()->assertJsonPath('data.status', 'declined');
        $this->assertNull(\App\Models\BusinessSubscription::query()->where('business_id', $business->id)->value('scheduled_plan_version_id'));
        $this->assertSame('Not this plan', $this->asOwner($owner, $business, 'GET', 'upgrade-requests')->json('data.0.resolution_note'));
    }

    public function test_approval_follows_the_consent_and_renewal_policy(): void
    {
        [$business, $owner, $plans] = $this->world();
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $base = '/api/v1/superadmin/subscription-billing/upgrade-requests';

        // the price the owner saw is recorded as the consent
        $id = $this->asOwner($owner, $business, 'POST', 'upgrade-requests', ['feature' => 'website_customization', 'plan_version_id' => $plans['qrweb']->id])->json('data.id');
        $this->assertSame(400000, (int) SubscriptionUpgradeRequest::find($id)->accepted_price_minor);

        // (a published version's price is immutable, so this guard is defence in depth) a price other than the accepted one is NOT covered by that consent
        SubscriptionUpgradeRequest::query()->whereKey($id)->update(['accepted_price_minor' => 350000]);
        $this->actingAs($admin)->postJson("$base/$id/approve", ['note' => 'Agreed'])->assertStatus(409)->assertJsonPath('error.code', 'UPGRADE_PRICE_CHANGED');
        $this->assertNull(\App\Models\BusinessSubscription::query()->where('business_id', $business->id)->value('scheduled_plan_version_id'));
        $this->assertSame('pending', SubscriptionUpgradeRequest::find($id)->status);
        SubscriptionUpgradeRequest::query()->whereKey($id)->update(['accepted_price_minor' => 400000]);

        // approved at the accepted price: the plan change starts at the first RENEWAL BOUNDARY (the end of the covered period), never mid-period, no proration
        $this->actingAs($admin)->postJson("$base/$id/approve", ['note' => 'Agreed'])->assertOk();
        $sub = \App\Models\BusinessSubscription::query()->where('business_id', $business->id)->first();
        $covered = app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodAppender::class)->coveredUntil($sub);
        $this->assertTrue($sub->scheduled_effective_period_start->equalTo($covered), 'effective at the renewal boundary');
        $this->assertSame($plans['whatsapp']->id, $sub->plan_version_id, 'the plan itself is unchanged until that boundary');
    }

    public function test_a_decided_request_stays_decided_and_a_second_ask_replays_the_pending_one(): void
    {
        [$business, $owner, $plans] = $this->world();
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $base = '/api/v1/superadmin/subscription-billing/upgrade-requests';
        $ask = fn () => $this->asOwner($owner, $business, 'POST', 'upgrade-requests', ['feature' => 'website_customization', 'plan_version_id' => $plans['qrweb']->id]);

        $first = $ask()->assertCreated()->json('data.id');
        $this->assertSame($first, $ask()->assertOk()->json('data.id'), 'a second ask returns the pending request, it never creates another');
        $this->assertSame(1, SubscriptionUpgradeRequest::query()->where('business_id', $business->id)->count());

        // approved: a later rejection or withdrawal cannot undo the decision (the plan change stays scheduled and consistent with it)
        $this->actingAs($admin)->postJson("$base/$first/approve", ['note' => 'Agreed'])->assertOk();
        $this->actingAs($admin)->postJson("$base/$first/reject", ['note' => 'changed my mind'])->assertStatus(409)->assertJsonPath('error.code', 'UPGRADE_REQUEST_CLOSED');
        $this->actingAs($admin)->postJson("$base/$first/approve", ['note' => 'again'])->assertStatus(409)->assertJsonPath('error.code', 'UPGRADE_REQUEST_CLOSED');
        $this->asOwner($owner, $business, 'DELETE', "upgrade-requests/$first")->assertOk();
        $this->assertSame('approved', SubscriptionUpgradeRequest::find($first)->status);
        $this->assertNotNull(\App\Models\BusinessSubscription::query()->where('business_id', $business->id)->value('scheduled_plan_version_id'));
    }

    private function money($plans): array
    {
        return [\DB::table('subscription_invoices')->count(), \DB::table('subscription_payments')->count(), \DB::table('subscription_periods')->count(), \DB::table('business_subscriptions')->value('plan_version_id')];
    }

    public function test_it_is_owner_only_tenant_scoped_servicing_gated_and_not_for_payg(): void
    {
        [$business, $owner, $plans] = $this->world();
        $manager = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $body = ['feature' => 'website_customization', 'plan_version_id' => $plans['qrweb']->id];

        $this->asOwner($manager, $business, 'GET', 'recommendations?feature=website_customization')->assertOk();   // managers may read
        $this->asOwner($manager, $business, 'POST', 'upgrade-requests', $body)->assertStatus(403);                // but only the owner asks
        $id = $this->asOwner($owner, $business, 'POST', 'upgrade-requests', $body)->json('data.id');

        [$other, $otherOwner] = array_slice($this->world(), 0, 2);
        $this->asOwner($otherOwner, $other, 'DELETE', 'upgrade-requests/'.$id)->assertStatus(404);                // another restaurant cannot touch it
        $this->assertSame('pending', SubscriptionUpgradeRequest::find($id)->status);

        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $this->asOwner($owner, $business, 'DELETE', 'upgrade-requests/'.$id)->assertStatus(409);
        config(['commercial_billing.monthly.servicing_enabled' => true]);
        $this->asOwner($owner, $business, 'DELETE', 'upgrade-requests/'.$id)->assertOk()->assertJsonPath('data.status', 'withdrawn');

        $payg = \App\Models\Business::create(['name' => 'P', 'slug' => 'p-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
        $this->markPrepaid($payg);
        $po = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $payg->id, 'user_id' => $po->id, 'role' => 'owner', 'is_active' => true]);
        $this->asOwner($po, $payg, 'POST', 'upgrade-requests', $body)->assertStatus(409)->assertJsonPath('error.code', 'UPGRADE_NOT_APPLICABLE');
    }
}
