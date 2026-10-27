<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrialAndApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlanSeeder::class);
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

    public function test_superadmin_can_approve_pending_business_and_start_3_day_trial(): void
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
                'billing_model' => 'pay_per_order',
                'plan_id' => 'business',
                'trial_days' => 3,
            ]);

        $approveRes->assertStatus(200);
        $approveRes->assertJsonPath('data.approval_status', 'approved');

        $business->refresh();
        $this->assertTrue($business->is_active);
        $this->assertEquals('approved', $business->approval_status);
        $this->assertNotNull($business->trial_ends_at);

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

    public function test_expired_3_day_trial_blocks_login_and_api_access(): void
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
        $this->actingAs($superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => 'pay_per_order',
        ]);

        // Manually simulate trial expiration (set trial_ends_at 4 days ago)
        $business->trial_ends_at = now()->subDays(4);
        $business->save();

        // Verify owner's email so login can reach the trial check
        User::where('email', 'expired@test.com')->update(['email_verified_at' => now()]);

        // Login should be blocked with TRIAL_EXPIRED 403
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'expired@test.com',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(403);
        $loginRes->assertJsonPath('error.code', 'TRIAL_EXPIRED');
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
            'billing_model' => 'pay_per_order',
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
