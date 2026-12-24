<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\TestCase;

/** The owner can stop renewal (and take it back): always at the end of the paid period, never immediately, owner only, servicing gated. */
class OwnerCancelTest extends TestCase
{
    use LifecycleFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.monthly.servicing_enabled' => true]);
    }

    /** @return array{0: \App\Models\Business, 1: User, 2: BusinessSubscription} */
    private function world(string $role = 'owner'): array
    {
        $version = $this->publishedVersion(['ai_bot', 'order_placement'], [], 300000, 'WhatsApp');
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
        $subscription = $this->startSubscription($business, $version);
        app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionService::class)->grantComplimentary($subscription->id, 1, 'fixture coverage', $this->actor(), null, CarbonImmutable::now());

        return [$business, $user, $subscription];
    }

    private function ownerCall(User $u, $b, string $what)
    {
        return $this->actingAs($u)->withHeaders(['X-Business-Id' => $b->id])->postJson('/api/v1/billing/subscription/'.$what);
    }

    public function test_the_owner_cancels_at_period_end_and_can_take_it_back(): void
    {
        [$business, $owner, $subscription] = $this->world();

        $r = $this->ownerCall($owner, $business, 'cancel')->assertOk();
        $this->assertTrue($r->json('data.subscription.cancel_at_period_end'));
        $this->assertNotSame('cancelled', $r->json('data.subscription.state'));   // coverage already paid for continues: nothing ends now
        $this->assertTrue((bool) $subscription->fresh()->cancel_at_period_end);

        $r = $this->ownerCall($owner, $business, 'uncancel')->assertOk();
        $this->assertFalse($r->json('data.subscription.cancel_at_period_end'));
    }

    public function test_only_the_owner_may_cancel_and_servicing_off_refuses_it(): void
    {
        [$business, $manager] = $this->world('manager');
        $this->ownerCall($manager, $business, 'cancel')->assertForbidden();

        [$business2, $owner2] = $this->world();
        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $this->assertGreaterThanOrEqual(400, $this->ownerCall($owner2, $business2, 'cancel')->status());
        $this->assertFalse((bool) BusinessSubscription::query()->where('business_id', $business2->id)->first()->cancel_at_period_end);
    }
}
