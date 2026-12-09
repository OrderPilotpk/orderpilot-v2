<?php

namespace Tests\Feature\MonthlyPhase4\Onboarding;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevSeedMonthlyOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_outside_local_and_testing(): void
    {
        config(['app.env' => 'production']);
        $this->artisan('dev:seed-monthly-onboarding')->assertFailed();
        $this->assertSame(0, SubscriptionPlan::count());
    }

    public function test_it_publishes_one_public_plan_once_and_can_verify_an_email(): void
    {
        $this->artisan('dev:seed-monthly-onboarding')->assertSuccessful();
        $this->artisan('dev:seed-monthly-onboarding')->assertSuccessful();
        $plan = SubscriptionPlan::firstOrFail();
        $this->assertSame([1, 'published', 'public'], [SubscriptionPlan::count(), $plan->status, $plan->visibility]);
        $this->assertNotNull($plan->current_version_id);

        $user = User::factory()->create(['email' => 'v@example.test', 'email_verified_at' => null, 'email_verification_required' => true]);
        $this->artisan('dev:seed-monthly-onboarding', ['--verify-email' => 'v@example.test'])->assertSuccessful();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }
}
