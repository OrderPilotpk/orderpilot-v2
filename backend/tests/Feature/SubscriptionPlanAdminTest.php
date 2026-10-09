<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionPlanAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_plan_with_initial_version(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $payload = [
            'name' => 'Growth Plan',
            'slug' => 'growth-plan',
            'description' => 'Perfect for growing restaurants',
            'price_minor' => 899900,
            'currency' => 'PKR',
            'staff_limit' => 5,
            'features' => [
                'ai_bot' => true,
                'whatsapp_gateway' => true,
                'order_placement' => true,
                'catalog_sync' => true,
                'analytics' => true,
                'table_ordering' => false,
            ],
            'is_public' => true,
            'is_active' => true,
            'reason' => 'Initial launch of Growth tier',
        ];

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', $payload)
            ->assertStatus(201);

        $response->assertJsonPath('data.name', 'Growth Plan')
            ->assertJsonPath('data.slug', 'growth-plan')
            ->assertJsonPath('data.price_monthly', 8999)
            ->assertJsonPath('data.max_staff_users', 5)
            ->assertJsonPath('data.is_public', true)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.current_version.version', 1)
            ->assertJsonPath('data.current_version.price_minor', 899900)
            ->assertJsonPath('data.current_version.staff_limit', 5)
            ->assertJsonPath('data.current_version.features.ai_bot', true)
            ->assertJsonPath('data.current_version.features.table_ordering', false);

        $this->assertDatabaseHas('plans', [
            'slug' => 'growth-plan',
            'name' => 'Growth Plan',
            'is_public' => true,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('subscription_plan_versions', [
            'version' => 1,
            'price_minor' => 899900,
            'staff_limit' => 5,
            'created_by' => $admin->id,
            'reason' => 'Initial launch of Growth tier',
        ]);
    }

    public function test_non_superadmin_cannot_mutate_plans(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);

        $payload = [
            'name' => 'Unauthorized Plan',
            'slug' => 'unauthorized-plan',
            'price_minor' => 500000,
            'staff_limit' => 2,
            'features' => ['ai_bot' => true],
            'reason' => 'Should fail',
        ];

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', $payload)
            ->assertStatus(403);
    }

    public function test_invalid_price_or_staff_limit_or_features_rejected(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // 1. Negative price
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Bad Price',
                'slug' => 'bad-price',
                'price_minor' => -100,
                'staff_limit' => 2,
                'features' => ['ai_bot' => true],
                'reason' => 'Negative test',
            ])
            ->assertStatus(422);

        // 2. Staff limit 0
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Bad Staff',
                'slug' => 'bad-staff',
                'price_minor' => 50000,
                'staff_limit' => 0,
                'features' => ['ai_bot' => true],
                'reason' => 'Zero staff test',
            ])
            ->assertStatus(422);

        // 3. Unknown feature key
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Unknown Feature',
                'slug' => 'unknown-feature',
                'price_minor' => 50000,
                'staff_limit' => 2,
                'features' => ['non_existent_super_feature' => true],
                'reason' => 'Unknown feature test',
            ])
            ->assertStatus(422);

        // 4. Non-boolean feature value
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'String Boolean Feature',
                'slug' => 'string-bool-feature',
                'price_minor' => 50000,
                'staff_limit' => 2,
                'features' => ['ai_bot' => 'false'],
                'reason' => 'Malformed bool test',
            ])
            ->assertStatus(422);
    }

    public function test_published_plan_appears_in_public_catalog_and_unpublished_disappears(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $createResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Pro Plus',
                'slug' => 'pro-plus',
                'description' => 'Pro Plus Description',
                'price_minor' => 1500000,
                'staff_limit' => 10,
                'features' => ['ai_bot' => true, 'table_ordering' => true],
                'is_public' => true,
                'is_active' => true,
                'reason' => 'Pro Plus release',
            ])
            ->assertStatus(201);

        $planId = $createResponse->json('data.id');

        // 1. Appears in public catalog
        $publicCatalog = $this->getJson('/api/v1/subscription-billing/plans')
            ->assertOk()
            ->json('data');

        $this->assertContains($planId, collect($publicCatalog)->pluck('plan_id')->all());

        // 2. Unpublish plan
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/unpublish")
            ->assertOk()
            ->assertJsonPath('data.is_public', false);

        // 3. Disappears from public catalog
        $publicCatalogAfter = $this->getJson('/api/v1/subscription-billing/plans')
            ->assertOk()
            ->json('data');

        $this->assertNotContains($planId, collect($publicCatalogAfter)->pluck('plan_id')->all());

        // 4. Re-publish plan
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/publish")
            ->assertOk()
            ->assertJsonPath('data.is_public', true)
            ->assertJsonPath('data.is_active', true);

        $publicCatalogRestored = $this->getJson('/api/v1/subscription-billing/plans')
            ->assertOk()
            ->json('data');

        $this->assertContains($planId, collect($publicCatalogRestored)->pluck('plan_id')->all());

        // 5. Archive plan
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/archive")
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.is_public', false);

        $publicCatalogArchived = $this->getJson('/api/v1/subscription-billing/plans')
            ->assertOk()
            ->json('data');

        $this->assertNotContains($planId, collect($publicCatalogArchived)->pluck('plan_id')->all());
    }

    public function test_updating_non_financial_metadata_succeeds_and_financial_edit_on_plan_is_rejected(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $createResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Starter Tier',
                'slug' => 'starter-tier',
                'description' => 'Original description',
                'price_minor' => 300000,
                'staff_limit' => 2,
                'features' => ['whatsapp_gateway' => true],
                'is_public' => false,
                'reason' => 'Starter tier',
            ])
            ->assertStatus(201);

        $planId = $createResponse->json('data.id');

        // 1. Non-financial PATCH succeeds
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/superadmin/subscription-billing/plans/{$planId}", [
                'name' => 'Starter Tier Renamed',
                'description' => 'Updated description text',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Starter Tier Renamed')
            ->assertJsonPath('data.description', 'Updated description text');

        // 2. Direct financial edit via PATCH fails
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/superadmin/subscription-billing/plans/{$planId}", [
                'price_minor' => 400000,
            ])
            ->assertStatus(422)
            ->assertJsonFragment([
                'message' => 'SUBSCRIPTION_PLAN_IMMUTABLE: Price, currency, staff limit, and features cannot be updated directly on historical plans. Create a new plan version instead.',
            ]);
    }

    public function test_new_version_preserves_earlier_immutable_history_and_existing_subscribers(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // 1. Create plan with v1 terms (price: 5000 PKR, staff: 2, table_ordering: false)
        $createResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Standard Tier',
                'slug' => 'standard-tier',
                'price_minor' => 500000,
                'staff_limit' => 2,
                'features' => ['ai_bot' => true, 'table_ordering' => false],
                'effective_from' => '2026-01-01 00:00:00',
                'is_public' => true,
                'is_active' => true,
                'reason' => 'Version 1',
            ])
            ->assertStatus(201);

        $planId = $createResponse->json('data.id');
        $v1Id = $createResponse->json('data.current_version.version_id');

        // 2. A business signs up on v1
        $business = Business::create([
            'name' => 'Subscriber Cafe',
            'slug' => 'subscriber-cafe',
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Monthly contract'
        );
        $sub = app(BusinessSubscriptionService::class)->startTrial(
            $business->id,
            $v1Id,
            CarbonImmutable::parse('2026-01-01 UTC')
        );

        $this->assertFalse($business->hasFeature('table_ordering'));
        $this->assertSame($v1Id, $sub->plan_version_id);

        // 3. SuperAdmin creates Version 2 with new terms (price: 6500 PKR, staff: 4, table_ordering: true)
        $v2Response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/versions", [
                'price_minor' => 650000,
                'staff_limit' => 4,
                'features' => ['ai_bot' => true, 'table_ordering' => true],
                'effective_from' => '2026-06-01 00:00:00',
                'reason' => 'Version 2 with table ordering and higher staff limit',
            ])
            ->assertStatus(201);

        $v2Id = $v2Response->json('data.current_version.version_id');
        $this->assertNotSame($v1Id, $v2Id);
        $this->assertSame(2, $v2Response->json('data.current_version.version'));

        // 4. Inspect plan detail endpoint returns both versions in history
        $detailResponse = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/superadmin/subscription-billing/plans/{$planId}")
            ->assertOk();

        $detailResponse->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.versions.0.version', 2)
            ->assertJsonPath('data.versions.0.price_minor', 650000)
            ->assertJsonPath('data.versions.1.version', 1)
            ->assertJsonPath('data.versions.1.price_minor', 500000);

        // 5. Existing subscriber remains bound to Version 1 terms (immutable)
        $business->refresh();
        $sub->refresh();
        $this->assertSame($v1Id, $sub->plan_version_id);
        $this->assertFalse($business->hasFeature('table_ordering'));

        // Historical v1 record in DB has effective_until set to 2026-06-01, but snapshot intact
        $v1Record = SubscriptionPlanVersion::find($v1Id);
        $this->assertSame(500000, $v1Record->price_minor);
        $this->assertSame(2, $v1Record->staff_limit);
        $this->assertFalse($v1Record->features_snapshot['table_ordering']);
    }

    public function test_ppo_commercial_pricing_remains_isolated(): void
    {
        $ppo = Business::create([
            'name' => 'PPO Untouched Cafe',
            'slug' => 'ppo-untouched-cafe',
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        app(BillingContractService::class)->create(
            $ppo->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO contract'
        );

        $admin = User::factory()->create(['is_superadmin' => true]);

        // Creating monthly plans has zero side-effects on PPO
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Isolated Monthly Tier',
                'slug' => 'isolated-monthly-tier',
                'price_minor' => 1000000,
                'staff_limit' => 3,
                'features' => ['ai_bot' => true],
                'reason' => 'Monthly tier',
            ])
            ->assertStatus(201);

        $contract = BusinessBillingContract::withoutGlobalScopes()
            ->where('business_id', $ppo->id)
            ->firstOrFail();

        $this->assertSame(BusinessBillingContract::MODEL_PAY_PER_ORDER, $contract->billing_model);
    }
}
