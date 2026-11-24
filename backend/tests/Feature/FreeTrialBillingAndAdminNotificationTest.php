<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialReadService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 1. A restaurant on its free trial sees "Free Trial, X days remaining" on the billing screen, not a fee rate.
 * 2. When a restaurant pays a weekly bill, the SuperAdmin is told (a list the admin screens poll and badge).
 */
class FreeTrialBillingAndAdminNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function restaurant(string $slug, ?\DateTimeInterface $trialEndsAt, string $approval = 'approved'): array
    {
        $owner = User::factory()->create();
        $business = Business::create(['name' => ucfirst($slug), 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true]);
        $business->forceFill(['approval_status' => $approval, 'trial_ends_at' => $trialEndsAt])->save();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$owner, $business];
    }

    private function overview(User $owner, Business $business)
    {
        return $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/overview')->assertOk();
    }

    public function test_a_restaurant_on_its_free_trial_sees_the_days_remaining_and_no_fee_rate_text(): void
    {
        [$owner, $business] = $this->restaurant('trial-grill', now()->addDays(4)->addHours(6));

        $response = $this->overview($owner, $business);

        $response->assertJsonPath('data.free_trial.active', true)->assertJsonPath('data.free_trial.days_remaining', 5);
        $explanation = $response->json('data.pricing_explanation');
        $this->assertStringContainsString('free trial', strtolower($explanation));
        $this->assertStringNotContainsString('%', $explanation);
    }

    public function test_the_last_partial_day_reads_one_day_not_zero(): void
    {
        [$owner, $business] = $this->restaurant('last-day', now()->addHours(3));

        $this->overview($owner, $business)->assertJsonPath('data.free_trial.days_remaining', 1);
    }

    public function test_after_the_trial_there_is_no_free_trial_banner(): void
    {
        // (A restaurant whose trial ended is locked out of its own billing screen, so the summary is read directly.)
        [, $business] = $this->restaurant('ended-diner', now()->subDay());

        $overview = app(CommercialReadService::class)->overview($business);

        $this->assertFalse($overview['free_trial']['active']);
        $this->assertNull($overview['free_trial']['days_remaining']);
        $this->assertStringNotContainsString('free trial', strtolower($overview['pricing_explanation']));
    }

    public function test_a_restaurant_with_no_trial_is_not_shown_as_on_a_trial(): void
    {
        [$owner, $business] = $this->restaurant('regular-cafe', null);

        $this->overview($owner, $business)->assertJsonPath('data.free_trial.active', false);
    }

    private function pay(Business $business, int $minor, string $method = 'easypaisa', ?string $reference = null): CommercialPayment
    {
        return app(CommercialPaymentService::class)->submit(
            $business->id,
            ['amount_minor' => $minor, 'currency' => 'PKR', 'payment_method' => $method, 'external_reference' => $reference],
            'owner-id'
        );
    }

}
