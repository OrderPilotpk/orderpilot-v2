<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanAdminService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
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
        $plan = Plan::create(['id' => 'plan-read-guard', 'name' => 'Read Guard', 'slug' => 'read-guard', 'price_monthly' => 0, 'currency' => 'PKR', 'max_staff_users' => 1, 'features' => []]);
        $this->getJson("/api/v1/superadmin/subscription-billing/plans/{$plan->id}/subscribers")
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
        $this->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/publish")
            ->assertStatus(422);
        $this->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/versions", [
            'price_minor' => 1600000,
            'staff_limit' => 10,
            'features' => ['ai_bot' => true],
            'effective_from' => CarbonImmutable::now()->addDay()->toIso8601String(),
            'reason' => 'Must reject archived reference',
        ])->assertStatus(422);
        $this->patchJson("/api/v1/superadmin/subscription-billing/plans/{$planId}", ['is_active' => true])
            ->assertStatus(422);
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
                'message' => 'SUBSCRIPTION_PLAN_IMMUTABLE: Financial terms require a new version; availability requires publish, unpublish, or archive actions.',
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
        $this->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/versions", [
            'price_minor' => 650000,
            'staff_limit' => 4,
            'features' => ['ai_bot' => true],
            'effective_from' => '2026-06-01 00:00:00',
            'reason' => 'Concurrent boundary collision',
        ])->assertStatus(422);
        $this->assertSame(2, SubscriptionPlanVersion::query()->where('plan_id', $planId)->count());

        // 4. Inspect plan detail endpoint returns both versions in history
        $detailResponse = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/superadmin/subscription-billing/plans/{$planId}")
            ->assertOk();

        $detailResponse->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.versions.0.version', 2)
            ->assertJsonPath('data.versions.0.price_minor', 650000)
            ->assertJsonPath('data.versions.1.version', 1)
            ->assertJsonPath('data.versions.1.price_minor', 500000)
            ->assertJsonPath('data.subscriber_count', 1);

        $this->getJson('/api/v1/superadmin/subscription-billing/plans')
            ->assertOk()
            ->assertJsonPath('data.0.subscriber_count', 1);
        $this->getJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/subscribers")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.business.id', $business->id)
            ->assertJsonPath('data.0.plan_version.version_id', $v1Id)
            ->assertJsonPath('data.0.plan_version.version', 1);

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

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow(null);
        parent::tearDown();
    }

    public function test_new_version_does_not_mutate_shared_legacy_plan_price_staff_limits_or_feature_flags(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Create initial legacy Plan record
        $plan = Plan::create([
            'id' => 'legacy-shared-plan',
            'name' => 'Legacy Shared Plan',
            'slug' => 'legacy-shared-plan',
            'description' => 'Original description',
            'price_monthly' => 2500,
            'max_staff_users' => 2,
            'currency' => 'PKR',
            'features' => ['ai_bot' => true, 'table_ordering' => false, 'whatsapp_gateway' => true],
            'is_active' => true,
            'is_public' => true,
        ]);

        SubscriptionPlanVersion::create([
            'plan_id' => $plan->id,
            'version' => 1,
            'price_minor' => 250000,
            'currency' => 'PKR',
            'staff_limit' => 2,
            'features_snapshot' => ['ai_bot' => true, 'table_ordering' => false, 'whatsapp_gateway' => true],
            'effective_from' => CarbonImmutable::now()->subDays(10),
            'effective_until' => null,
            'reason' => 'v1 initial',
            'created_by' => $admin->id,
        ]);

        // SuperAdmin creates Version 2 with distinct price, staff limit, and features
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$plan->id}/versions", [
                'price_minor' => 750000,
                'staff_limit' => 8,
                'features' => ['ai_bot' => true, 'table_ordering' => true, 'whatsapp_gateway' => true],
                'effective_from' => CarbonImmutable::now()->toIso8601String(),
                'reason' => 'Version 2 with table ordering and higher staff limit',
            ])
            ->assertStatus(201);

        // Assert shared legacy Plan fields were NOT mutated
        $plan->refresh();
        $this->assertEquals(2500, $plan->price_monthly);
        $this->assertSame(2, $plan->max_staff_users);
        $this->assertSame(['ai_bot' => true, 'table_ordering' => false, 'whatsapp_gateway' => true], $plan->features);

        // Assert new version exists in subscription_plan_versions table
        $this->assertDatabaseHas('subscription_plan_versions', [
            'plan_id' => $plan->id,
            'version' => 2,
            'price_minor' => 750000,
            'staff_limit' => 8,
        ]);
    }

    public function test_existing_ppo_subscriber_retains_original_feature_entitlements_after_monthly_version_creation(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Shared Plan
        $plan = Plan::create([
            'id' => 'ppo-entitlement-plan',
            'name' => 'PPO Entitlement Plan',
            'slug' => 'ppo-entitlement-plan',
            'price_monthly' => 1200,
            'max_staff_users' => 3,
            'currency' => 'PKR',
            'features' => ['ai_bot' => true, 'table_ordering' => false],
            'is_active' => true,
            'is_public' => true,
        ]);

        SubscriptionPlanVersion::create([
            'plan_id' => $plan->id,
            'version' => 1,
            'price_minor' => 120000,
            'currency' => 'PKR',
            'staff_limit' => 3,
            'features_snapshot' => ['ai_bot' => true, 'table_ordering' => false],
            'effective_from' => CarbonImmutable::now()->subDays(30),
            'effective_until' => null,
            'reason' => 'Initial v1',
            'created_by' => $admin->id,
        ]);

        // PPO Business with active legacy subscription referencing this plan
        $ppoBusiness = Business::create([
            'name' => 'PPO Cafe',
            'slug' => 'ppo-cafe',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'ppo-entitlement-plan',
        ]);
        app(BillingContractService::class)->create(
            $ppoBusiness->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO contract'
        );

        $ppoBusiness->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => 'active',
            'amount' => 1200,
            'currency' => 'PKR',
            'trial_ends_at' => null,
            'starts_at' => CarbonImmutable::now()->subDays(20),
        ]);

        // Verify initial feature entitlement
        $this->assertTrue($ppoBusiness->hasFeature('ai_bot'));
        $this->assertFalse($ppoBusiness->hasFeature('table_ordering'));

        // SuperAdmin creates Version 2 enabling table_ordering on the Monthly version
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$plan->id}/versions", [
                'price_minor' => 600000,
                'staff_limit' => 10,
                'features' => ['ai_bot' => true, 'table_ordering' => true],
                'effective_from' => CarbonImmutable::now()->toIso8601String(),
                'reason' => 'Version 2 with table ordering',
            ])
            ->assertStatus(201);

        // PPO business must retain original entitlements (table_ordering remains false)
        $ppoBusiness->refresh();
        $this->assertTrue($ppoBusiness->hasFeature('ai_bot'));
        $this->assertFalse($ppoBusiness->hasFeature('table_ordering'));
    }

    public function test_future_effective_version_does_not_prematurely_change_currently_displayed_monthly_terms(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $now = CarbonImmutable::parse('2026-03-01 12:00:00 UTC');
        CarbonImmutable::setTestNow($now);

        // Create plan effective now
        $createResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Future Terms Tier',
                'slug' => 'future-terms-tier',
                'price_minor' => 400000,
                'staff_limit' => 3,
                'features' => ['ai_bot' => true, 'table_ordering' => false],
                'effective_from' => $now->toIso8601String(),
                'reason' => 'v1 initial',
            ])
            ->assertStatus(201);

        $planId = $createResponse->json('data.id');

        // Create Version 2 effective 10 days in the future
        $futureDate = $now->addDays(10);
        $v2Response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/versions", [
                'price_minor' => 800000,
                'staff_limit' => 6,
                'features' => ['ai_bot' => true, 'table_ordering' => true],
                'effective_from' => $futureDate->toIso8601String(),
                'reason' => 'Scheduled v2',
            ])
            ->assertStatus(201);

        // v2 response should show current_version is STILL v1, not the future v2
        $v2Response->assertJsonPath('data.current_version.version', 1)
            ->assertJsonPath('data.current_version.price_minor', 400000)
            ->assertJsonPath('data.price_minor', 400000)
            ->assertJsonPath('data.price_monthly', 4000)
            ->assertJsonPath('data.staff_limit', 3);

        // Query plan detail endpoint directly
        $detail = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/superadmin/subscription-billing/plans/{$planId}")
            ->assertOk();

        // Currently effective version must still be version 1
        $detail->assertJsonPath('data.current_version.version', 1)
            ->assertJsonPath('data.current_version.price_minor', 400000)
            ->assertJsonPath('data.price_minor', 400000)
            ->assertJsonPath('data.price_monthly', 4000)
            ->assertJsonPath('data.staff_limit', 3)
            ->assertJsonPath('data.features.table_ordering', false);

        // Version 2 appears in versions array
        $detail->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.versions.0.version', 2)
            ->assertJsonPath('data.versions.0.price_minor', 800000);

        // Also test a plan whose initial version is entirely in the future
        $futurePlanResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Completely Future Tier',
                'slug' => 'completely-future-tier',
                'price_minor' => 500000,
                'staff_limit' => 2,
                'features' => ['ai_bot' => true],
                'effective_from' => $now->addMonths(1)->toIso8601String(),
                'reason' => 'Future plan launch',
            ])
            ->assertStatus(201);

        $futurePlanResponse->assertJsonPath('data.current_version', null)
            ->assertJsonPath('data.price_minor', null)
            ->assertJsonPath('data.price_monthly', null)
            ->assertJsonPath('data.staff_limit', null);
    }

    public function test_effective_version_becomes_current_at_its_actual_boundary(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $t0 = CarbonImmutable::parse('2026-05-01 00:00:00 UTC');
        CarbonImmutable::setTestNow($t0);

        // Create plan at T0
        $createResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Boundary Tier',
                'slug' => 'boundary-tier',
                'price_minor' => 300000,
                'staff_limit' => 2,
                'features' => ['ai_bot' => true, 'table_ordering' => false],
                'effective_from' => $t0->toIso8601String(),
                'reason' => 'Boundary test initial',
            ])
            ->assertStatus(201);

        $planId = $createResponse->json('data.id');

        // Create Version 2 scheduled for T0 + 5 days
        $tBoundary = $t0->addDays(5);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/versions", [
                'price_minor' => 600000,
                'staff_limit' => 4,
                'features' => ['ai_bot' => true, 'table_ordering' => true],
                'effective_from' => $tBoundary->toIso8601String(),
                'reason' => 'Scheduled v2 for day 5',
            ])
            ->assertStatus(201);

        // 1. Right before boundary (T0 + 4 days, 23:59:59): v1 is current
        CarbonImmutable::setTestNow($tBoundary->subSecond());
        $beforeBoundary = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/superadmin/subscription-billing/plans/{$planId}")
            ->assertOk();

        $beforeBoundary->assertJsonPath('data.current_version.version', 1)
            ->assertJsonPath('data.current_version.price_minor', 300000)
            ->assertJsonPath('data.price_minor', 300000)
            ->assertJsonPath('data.features.table_ordering', false);

        // 2. Exactly at boundary (T0 + 5 days): v2 becomes current
        CarbonImmutable::setTestNow($tBoundary);
        $atBoundary = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/superadmin/subscription-billing/plans/{$planId}")
            ->assertOk();

        $atBoundary->assertJsonPath('data.current_version.version', 2)
            ->assertJsonPath('data.current_version.price_minor', 600000)
            ->assertJsonPath('data.price_minor', 600000)
            ->assertJsonPath('data.price_monthly', 6000)
            ->assertJsonPath('data.staff_limit', 4)
            ->assertJsonPath('data.features.table_ordering', true);
    }

    public function test_usd_or_other_non_pkr_currencies_are_rejected_by_monthly_management_api(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // 1. Plan creation with USD rejected via API
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'USD Plan',
                'slug' => 'usd-plan',
                'price_minor' => 500000,
                'currency' => 'USD',
                'staff_limit' => 2,
                'features' => ['ai_bot' => true],
                'reason' => 'Should fail due to non-PKR',
            ])
            ->assertStatus(422);

        // 2. Plan creation with EUR rejected via API
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'EUR Plan',
                'slug' => 'eur-plan',
                'price_minor' => 500000,
                'currency' => 'EUR',
                'staff_limit' => 2,
                'features' => ['ai_bot' => true],
                'reason' => 'Should fail due to non-PKR',
            ])
            ->assertStatus(422);

        // 3. Create valid PKR plan first
        $validPlanResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'PKR Plan',
                'slug' => 'pkr-plan',
                'price_minor' => 500000,
                'currency' => 'PKR',
                'staff_limit' => 2,
                'features' => ['ai_bot' => true],
                'reason' => 'Initial PKR',
            ])
            ->assertStatus(201);

        $planId = $validPlanResponse->json('data.id');

        // 4. Version creation with USD rejected via API
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/versions", [
                'price_minor' => 700000,
                'currency' => 'USD',
                'staff_limit' => 3,
                'features' => ['ai_bot' => true],
                'reason' => 'USD version should fail',
            ])
            ->assertStatus(422);

        // 5. Domain service level validation directly throws InvalidArgumentException
        $service = app(SubscriptionPlanAdminService::class);
        $plan = Plan::find($planId);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SUBSCRIPTION_PLAN_CURRENCY_INVALID: Monthly subscription plans must use PKR currency.');
        $service->createVersion($plan, [
            'price_minor' => 700000,
            'currency' => 'USD',
            'staff_limit' => 3,
            'features' => ['ai_bot' => true],
            'reason' => 'Direct service call with USD',
        ], (string) $admin->id);
    }

    public function test_public_catalog_only_exposes_currently_effective_version_of_published_plans(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $now = CarbonImmutable::parse('2026-07-01 10:00:00 UTC');
        CarbonImmutable::setTestNow($now);

        // Create published plan with v1
        $createResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/superadmin/subscription-billing/plans', [
                'name' => 'Catalog Effective Tier',
                'slug' => 'catalog-effective-tier',
                'price_minor' => 500000,
                'staff_limit' => 2,
                'features' => ['ai_bot' => true],
                'effective_from' => $now->toIso8601String(),
                'is_public' => true,
                'is_active' => true,
                'reason' => 'Catalog v1',
            ])
            ->assertStatus(201);

        $planId = $createResponse->json('data.id');

        // Add a future version (effective in 30 days)
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/superadmin/subscription-billing/plans/{$planId}/versions", [
                'price_minor' => 990000,
                'staff_limit' => 5,
                'features' => ['ai_bot' => true, 'analytics' => true],
                'effective_from' => $now->addDays(30)->toIso8601String(),
                'reason' => 'Future v2',
            ])
            ->assertStatus(201);

        // Fetch public catalog
        $catalog = $this->getJson('/api/v1/subscription-billing/plans')
            ->assertOk()
            ->json('data');

        $planInCatalog = collect($catalog)->firstWhere('plan_id', $planId);
        $this->assertNotNull($planInCatalog);
        // Public catalog must show currently effective v1 terms (500000 minor units), NOT future v2 terms
        $this->assertSame(1, $planInCatalog['version']);
        $this->assertSame(500000, $planInCatalog['price_minor']);
        $this->assertSame(2, $planInCatalog['staff_limit']);
    }
}
