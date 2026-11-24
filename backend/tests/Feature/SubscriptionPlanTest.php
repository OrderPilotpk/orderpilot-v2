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

    public function test_superadmin_plan_mutations_are_disabled_but_historical_plans_remain_readable(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $business = Business::create([
            'name' => 'Burger Spot',
            'slug' => 'burger-spot',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('plans', ['id' => 'plan-pro', 'price_monthly' => 12999]);

        $updateRes = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/plans/plan-pro', [
                'price_monthly' => 13999,
                'max_staff_users' => 6,
            ]);

        $updateRes->assertStatus(410)
            ->assertJsonPath('error.code', 'FEATURE_DISABLED');

        $assignRes = $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/assign-plan", [
                'plan_id' => 'plan-pro',
                'billing_cycle' => 'monthly',
            ]);

        $assignRes->assertStatus(410)
            ->assertJsonPath('error.code', 'FEATURE_DISABLED');

        $this->assertDatabaseMissing('subscriptions', ['business_id' => $business->id]);
    }

}
