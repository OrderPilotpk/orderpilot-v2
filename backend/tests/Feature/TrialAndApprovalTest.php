<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ConfiguresCommercialPricingTemplate;
use Tests\TestCase;

class TrialAndApprovalTest extends TestCase
{
    use ConfiguresCommercialPricingTemplate;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        // New restaurants are onboarded on wallet-funded PAYG only: PAYG onboarding must be on for any approval to succeed.
        config(['commercial_billing.prepaid_enabled' => true]);
    }

    public function test_self_signup_creates_pending_business_and_blocks_direct_login(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'New Tenant Owner',
            'email' => 'newowner@test.com',
            'password' => 'Password123!',
            'phone' => '+923001112233',
            'business_name' => 'Pending Cafe',
            'business_type' => 'restaurant',
            'address' => 'Plot 20, Main Autobhan, Latifabad, Hyderabad',
            'requested_plan' => 'trial',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.approval_pending', true);
        $this->assertArrayNotHasKey('token', $response->json('data'));

        $business = Business::where('name', 'Pending Cafe')->first();
        $this->assertNotNull($business);
        $this->assertEquals('pending', $business->approval_status);
        $this->assertFalse($business->is_active);

        // Attempt login while unverified -> EMAIL_VERIFICATION_REQUIRED
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'newowner@test.com',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(403);
        $loginRes->assertJsonPath('error.code', 'EMAIL_VERIFICATION_REQUIRED');

        // Once email is verified, pending business approval blocks with REGISTRATION_PENDING
        User::where('email', 'newowner@test.com')->update(['email_verified_at' => now()]);

        $pendingLoginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'newowner@test.com',
            'password' => 'Password123!',
        ]);

        $pendingLoginRes->assertStatus(403);
        $pendingLoginRes->assertJsonPath('error.code', 'REGISTRATION_PENDING');
    }

    public function test_superadmin_can_approve_pending_business_and_start_the_14_day_trial(): void
    {
        $superAdmin = User::factory()->create([
            'email' => 'admin@orderpilot.com',
            'is_superadmin' => true,
        ]);

        // Signup pending business
        $signupRes = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Trial User',
            'email' => 'trialuser@test.com',
            'password' => 'Password123!',
            'business_name' => 'Trial Grill',
            'business_type' => 'restaurant',
            'address' => 'Plot 22, Saddar, Hyderabad',
            'phone' => '+923001112244',
        ]);
        $signupRes->assertStatus(201);

        $business = Business::where('name', 'Trial Grill')->first();

        // Approve business
        $approveRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
                'plan_id' => 'business',
                'trial_days' => 14,
            ]);

        $approveRes->assertStatus(200);
        $approveRes->assertJsonPath('data.approval_status', 'approved');

        $business->refresh();
        $this->assertTrue($business->is_active);
        $this->assertEquals('approved', $business->approval_status);
        $this->assertEqualsWithDelta(14 * 24 * 3600, $business->trial_ends_at->diffInSeconds($business->trial_started_at, true), 2);

        // SuperAdmin approval does NOT auto-verify email: unverified login is blocked
        $unverifiedLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'trialuser@test.com',
            'password' => 'Password123!',
        ]);
        $unverifiedLogin->assertStatus(403);
        $unverifiedLogin->assertJsonPath('error.code', 'EMAIL_VERIFICATION_REQUIRED');

        // Once email is verified, login succeeds
        User::where('email', 'trialuser@test.com')->update(['email_verified_at' => now()]);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'trialuser@test.com',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(200);
        $loginRes->assertJsonPath('data.user.email', 'trialuser@test.com');
    }

    public function test_expired_14_day_payg_trial_does_not_lock_the_restaurant_out(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);

        // Signup & approve business
        $signupRes = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Expired User',
            'email' => 'expired@test.com',
            'password' => 'Password123!',
            'business_name' => 'Expired Diner',
            'business_type' => 'restaurant',
            'address' => 'Plot 24, Qasimabad, Hyderabad',
            'phone' => '+923001112255',
        ]);
        $signupRes->assertStatus(201);

        $business = Business::where('name', 'Expired Diner')->first();
        $this->actingAs($superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve");

        // Let the 14-day trial run out (trial dates are final after approval, so time moves instead of the date).
        $this->travel(15)->days();

        // Verify owner's email so login can reach the trial check
        User::where('email', 'expired@test.com')->update(['email_verified_at' => now()]);

        // A PAYG restaurant is wallet-funded: the end of the free trial never locks it out (commission simply starts).
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'expired@test.com',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(200);
    }

    private function pendingBusiness(string $name, string $email): Business
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Owner '.$name,
            'email' => $email,
            'password' => 'Password123!',
            'business_name' => $name,
            'business_type' => 'restaurant',
            'address' => 'Plot 22, Saddar, Hyderabad',
            'phone' => '+92300'.str_pad((string) (crc32($email) % 10000000), 7, '0', STR_PAD_LEFT),
        ])->assertStatus(201);

        return Business::where('name', $name)->firstOrFail();
    }

    public function test_approving_without_a_trial_length_gives_the_default_14_day_trial(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->pendingBusiness('Fourteen Grill', 'fourteen@test.com');

        // The admin screen sends no trial_days, so the platform default decides.
        $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", ['plan_id' => 'business'])
            ->assertStatus(200);

        $business->refresh();
        $this->assertEqualsWithDelta(14 * 24 * 3600, $business->trial_ends_at->diffInSeconds(now(), true), 120);
        $this->assertFalse($business->isTrialExpired());

        // Still open on day 13, locked out after day 14.
        $this->travel(13)->days();
        $this->assertFalse($business->fresh()->isTrialExpired());
        $this->travel(2)->days();
        $this->assertTrue($business->fresh()->isTrialExpired());
    }

    public function test_the_platform_trial_setting_never_changes_the_14_day_payg_trial(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($superAdmin)
            ->postJson('/api/v1/superadmin/settings', ['defaults' => ['trialDays' => 21]])
            ->assertStatus(200);
        $business = $this->pendingBusiness('Twenty One Cafe', 'twentyone@test.com');

        $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", ['plan_id' => 'business'])
            ->assertStatus(200);
        $this->assertEqualsWithDelta(14 * 24 * 3600, $business->fresh()->trial_ends_at->diffInSeconds(now(), true), 120);

        $other = $this->pendingBusiness('Three Day Cafe', 'threeday@test.com');
        $this->actingAs($superAdmin)->postJson("/api/v1/superadmin/businesses/{$other->id}/approve", ['trial_days' => 3])
            ->assertStatus(422);
        $this->assertSame('pending', $other->fresh()->approval_status);
    }

    public function test_signup_stays_available_and_pending_while_payg_onboarding_is_off(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);

        $business = $this->pendingBusiness('Offline Signup Diner', 'offlinesignup@test.com');

        $this->assertSame(['pending', false, null], [$business->approval_status, (bool) $business->is_active, $business->trial_ends_at]);
        $this->assertSame(0, DB::table('business_billing_modes')->where('business_id', $business->id)->count());
    }

    public function test_a_new_restaurant_is_never_approved_onto_weekly_billing_when_payg_onboarding_is_off(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->pendingBusiness('Refused Diner', 'refused@test.com');

        $this->actingAs($superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve")
            ->assertStatus(409)->assertJsonPath('error.code', 'PAYG_ONBOARDING_UNAVAILABLE');

        $business->refresh();
        $this->assertSame(['pending', false, null, null], [$business->approval_status, (bool) $business->is_active, $business->trial_started_at, $business->trial_ends_at]);
        $this->assertSame(0, DB::table('business_billing_pricing_versions')->where('business_id', $business->id)->count());
        $this->assertSame(0, DB::table('business_billing_modes')->where('business_id', $business->id)->count());
    }

    public function test_superadmin_can_create_business_directly_with_instant_activation(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);

        $createRes = $this->actingAs($superAdmin)->postJson('/api/v1/superadmin/businesses', [
            'name' => 'Direct Owner',
            'email' => 'directowner@test.com',
            'phone' => '+923009988776',
            'password' => 'DirectPass123!',
            'business_name' => 'Direct Bakery',
            'business_type' => 'restaurant',
            'plan_id' => 'business',
            'activate_immediately' => true,
        ]);

        $createRes->assertStatus(201);
        $createRes->assertJsonPath('data.approval_status', 'approved');

        $business = Business::where('name', 'Direct Bakery')->first();
        $this->assertNotNull($business);
        $this->assertTrue($business->is_active);

        // Owner login should work immediately
        $loginRes = $this->flushSession()->postJson('/api/v1/auth/login', [
            'email' => 'directowner@test.com',
            'password' => 'DirectPass123!',
        ]);

        $loginRes->assertStatus(200);
        $loginRes->assertJsonPath('data.user.email', 'directowner@test.com');
    }
}
