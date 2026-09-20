<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    public function test_plans_seeder_populates_default_plans(): void
    {
        $this->assertDatabaseHas('plans', ['id' => 'plan-starter', 'name' => 'Starter', 'price_monthly' => 4999]);
        $this->assertDatabaseHas('plans', ['id' => 'plan-pro', 'name' => 'Pro', 'price_monthly' => 12999]);
        $this->assertDatabaseHas('plans', ['id' => 'plan-business', 'name' => 'Business', 'price_monthly' => 24999]);
    }

    public function test_business_has_feature_resolves_via_active_subscription(): void
    {
        $business = Business::create([
            'name' => 'Test Cafe',
            'slug' => 'test-cafe',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $proPlan = Plan::find('plan-pro');

        Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $proPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'amount' => 12999,
        ]);

        $this->assertTrue($business->hasFeature('ai_bot'));
        $this->assertTrue($business->hasFeature('meta_cloud_api'));
        $this->assertFalse($business->hasFeature('table_ordering'));
    }

    public function test_tenant_can_view_active_subscription(): void
    {
        $business = Business::create([
            'name' => 'Pizza House',
            'slug' => 'pizza-house',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $user = User::factory()->create();
        $business->users()->attach($user->id, [
            'id' => (string) Str::uuid(),
            'role' => 'Owner',
            'is_active' => true,
        ]);

        $starterPlan = Plan::find('plan-starter');

        Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $starterPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'amount' => 4999,
        ]);

        $response = $this->actingAs($user)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription');

        $response->assertStatus(200)
            ->assertJsonPath('data.subscription.plan.name', 'Starter')
            ->assertJsonPath('data.subscription.plan.price_monthly', 4999)
            ->assertJsonPath('data.usage.staff_users.used', 1)
            ->assertJsonPath('data.usage.staff_users.max', 1);
    }

    public function test_superadmin_can_update_plan_price_and_assign_to_business(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $business = Business::create([
            'name' => 'Burger Spot',
            'slug' => 'burger-spot',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        // 1. Update plan price
        $updateRes = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/plans/plan-pro', [
                'price_monthly' => 13999,
                'max_staff_users' => 6,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.plan.price_monthly', 13999)
            ->assertJsonPath('data.plan.max_staff_users', 6);

        // 2. Assign updated Pro plan to business
        $assignRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/assign-plan", [
                'plan_id' => 'plan-pro',
                'billing_cycle' => 'monthly',
            ]);

        $assignRes->assertStatus(200)
            ->assertJsonPath('data.subscription.plan_id', 'plan-pro')
            ->assertJsonPath('data.subscription.amount', 13999);

        $this->assertDatabaseHas('subscriptions', [
            'business_id' => $business->id,
            'plan_id' => 'plan-pro',
            'amount' => 13999,
        ]);
    }

    public function test_subscription_expiration_command_transitions_grace_period_and_disables_ai(): void
    {
        $business = Business::create([
            'name' => 'Expired Cafe',
            'slug' => 'expired-cafe',
            'type' => 'restaurant',
            'is_active' => true,
            'ai_enabled' => true,
        ]);

        $proPlan = Plan::find('plan-pro');

        $sub = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $proPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'amount' => 12999,
            'current_period_ends_at' => now()->subDays(5),
        ]);

        $this->artisan('app:check-subscription-expirations')->assertExitCode(0);

        $sub->refresh();
        $this->assertEquals('expired', $sub->status);
        $this->assertFalse($business->fresh()->isAiEnabled());
    }
}
