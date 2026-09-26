<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class BusinessSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private function createBusiness(array $attributes = []): Business
    {
        $name = $attributes['name'] ?? 'Test Store';
        return Business::create(array_merge([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . Str::random(5),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
        ], $attributes));
    }

    public function test_suspended_business_owner_cannot_login(): void
    {
        $user = User::factory()->create([
            'email' => 'restaurant@orderpilot.pk',
            'password' => Hash::make('Password123!'),
            'is_superadmin' => false,
        ]);

        $business = $this->createBusiness([
            'name' => 'Burger Haven',
            'is_active' => false, // Suspended
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'restaurant@orderpilot.pk',
            'password' => 'Password123!',
        ]);

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'code' => 'BUSINESS_SUSPENDED',
            ],
        ]);
        $this->assertStringContainsString('Burger Haven', $response->json('error.message'));
    }

    public function test_active_business_owner_can_login_successfully(): void
    {
        $user = User::factory()->create([
            'email' => 'active@orderpilot.pk',
            'password' => Hash::make('Password123!'),
            'is_superadmin' => false,
        ]);

        $business = $this->createBusiness([
            'name' => 'Pizza Palace',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'active@orderpilot.pk',
            'password' => 'Password123!',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.user.email', 'active@orderpilot.pk');
        $this->assertNotEmpty($response->json('data.token'));
    }

    public function test_superadmin_can_login_even_if_associated_with_suspended_business(): void
    {
        $admin = User::factory()->create([
            'email' => 'superadmin@orderpilot.pk',
            'password' => Hash::make('Password123!'),
            'is_superadmin' => true,
        ]);

        $business = $this->createBusiness([
            'name' => 'Legacy Business',
            'is_active' => false,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $admin->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'superadmin@orderpilot.pk',
            'password' => 'Password123!',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.user.is_superadmin', true);
    }

    public function test_suspended_business_is_blocked_by_workspace_middleware(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);
        $business = $this->createBusiness(['is_active' => false]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
            'X-Business-Id' => $business->id,
        ])->getJson('/api/v1/workspace');

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'code' => 'BUSINESS_SUSPENDED',
            ],
        ]);
    }

    public function test_superadmin_suspending_business_revokes_member_tokens(): void
    {
        $superadmin = User::factory()->create(['is_superadmin' => true]);
        $member = User::factory()->create(['is_superadmin' => false]);
        $business = $this->createBusiness(['is_active' => true]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $member->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // Give member 2 tokens
        $member->createToken('session-1');
        $member->createToken('session-2');
        $this->assertEquals(2, $member->tokens()->count());

        $adminToken = $superadmin->createToken('admin-token')->plainTextToken;

        // Suspend business via SuperAdmin endpoint
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $adminToken,
        ])->postJson("/api/v1/superadmin/businesses/{$business->id}/toggle-status");

        $response->assertStatus(200);
        $response->assertJsonPath('data.is_active', false);

        // Assert member tokens were deleted
        $this->assertEquals(0, $member->fresh()->tokens()->count());
    }

    public function test_auth_me_returns_403_for_suspended_business_user(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);
        $business = $this->createBusiness(['is_active' => false]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->getJson('/api/v1/auth/me');

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'code' => 'BUSINESS_SUSPENDED',
            ],
        ]);
    }

    public function test_suspension_reason_and_notes_included_in_login_error(): void
    {
        $superadmin = User::factory()->create(['is_superadmin' => true]);
        $user = User::factory()->create([
            'email' => 'suspended_with_reason@orderpilot.pk',
            'password' => Hash::make('Password123!'),
            'is_superadmin' => false,
        ]);

        $business = $this->createBusiness(['name' => 'Kebab Express', 'is_active' => true]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $adminToken = $superadmin->createToken('admin-token')->plainTextToken;

        // Suspend business with reason and custom notes
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $adminToken,
        ])->postJson("/api/v1/superadmin/businesses/{$business->id}/toggle-status", [
            'reason' => 'Payment Issue',
            'notes' => 'Invoice #9928 unpaid for over 30 days',
        ]);

        $response->assertStatus(200);

        // Attempt login
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'suspended_with_reason@orderpilot.pk',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(403);
        $loginRes->assertJson([
            'error' => [
                'code' => 'BUSINESS_SUSPENDED',
            ],
        ]);

        $msg = $loginRes->json('error.message');
        $this->assertStringContainsString('Kebab Express', $msg);
        $this->assertStringContainsString('Payment Issue', $msg);
        $this->assertStringContainsString('Invoice #9928 unpaid for over 30 days', $msg);
    }

    public function test_suspended_business_login_uses_dynamic_support_email(): void
    {
        \Illuminate\Support\Facades\DB::table('system_settings')->updateOrInsert(
            ['key' => 'platform_settings'],
            ['value' => json_encode(['general' => ['supportEmail' => 'helpdesk@custom-domain.com']])]
        );

        $user = User::factory()->create([
            'email' => 'dynamic_support@orderpilot.pk',
            'password' => Hash::make('Password123!'),
            'is_superadmin' => false,
        ]);

        $business = $this->createBusiness([
            'name' => 'Dynamic Email Store',
            'is_active' => false,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'dynamic_support@orderpilot.pk',
            'password' => 'Password123!',
        ]);

        $response->assertStatus(403);
        $this->assertStringContainsString('helpdesk@custom-domain.com', $response->json('error.message'));
    }
}
