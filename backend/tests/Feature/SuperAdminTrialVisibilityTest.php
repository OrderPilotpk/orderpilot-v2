<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SuperAdminTrialVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlanSeeder::class);

        $this->superAdmin = User::factory()->create([
            'email' => 'admin@orderpilot.com',
            'is_superadmin' => true,
        ]);
    }

    protected function createBusiness(array $attributes = []): Business
    {
        return Business::create(array_merge([
            'id' => (string) Str::uuid(),
            'name' => 'Business ' . uniqid(),
            'slug' => 'biz-' . uniqid(),
            'type' => 'restaurant',
            'phone' => '+92300' . rand(1000000, 9999999),
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ], $attributes));
    }

    protected function attachOwner(Business $business, User $owner): void
    {
        DB::table('business_members')->insert([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_active_trial_and_expired_trial_filtering_and_precedence(): void
    {
        // 1. Approved + active + future trial
        $activeTrialBusiness = $this->createBusiness([
            'name' => 'Active Trial Restaurant',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(2),
        ]);

        // 2. Approved + active + expired trial
        $expiredTrialBusiness = $this->createBusiness([
            'name' => 'Expired Trial Cafe',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDay(),
        ]);

        // Verify status=trial returns only active trial
        $trialRes = $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/superadmin/businesses?status=trial');
        $trialRes->assertStatus(200);
        $trialIds = collect($trialRes->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($activeTrialBusiness->id, $trialIds);
        $this->assertNotContains($expiredTrialBusiness->id, $trialIds);

        // Verify status=expired returns only expired trial
        $expiredRes = $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/superadmin/businesses?status=expired');
        $expiredRes->assertStatus(200);
        $expiredIds = collect($expiredRes->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($expiredTrialBusiness->id, $expiredIds);
        $this->assertNotContains($activeTrialBusiness->id, $expiredIds);

        // 3. Expired trial can still have is_active = true while API reports is_trial_expired = true
        $expiredItem = collect($expiredRes->json('data.data'))->firstWhere('id', $expiredTrialBusiness->id);
        $this->assertNotNull($expiredItem);
        $this->assertTrue($expiredItem['is_active']);
        $this->assertTrue($expiredItem['is_trial_expired']);
        $this->assertFalse($expiredItem['is_trial_active']);
    }

    public function test_existing_login_behavior_remains_403_trial_expired(): void
    {
        $owner = User::factory()->create([
            'email' => 'trialowner@test.com',
            'password' => bcrypt('Password123!'),
        ]);

        $business = $this->createBusiness([
            'name' => 'Trial Burger',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDays(2),
        ]);
        $this->attachOwner($business, $owner);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'trialowner@test.com',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(403);
        $loginRes->assertJsonPath('error.code', 'TRIAL_EXPIRED');
    }

    public function test_pending_and_suspended_businesses_not_counted_as_active_trial(): void
    {
        // Pending business with future trial date
        $pendingBusiness = $this->createBusiness([
            'name' => 'Pending Diner',
            'approval_status' => 'pending',
            'is_active' => false,
            'trial_ends_at' => now()->addDays(2),
        ]);

        // Suspended business with future trial date
        $suspendedBusiness = $this->createBusiness([
            'name' => 'Suspended Diner',
            'approval_status' => 'approved',
            'is_active' => false,
            'trial_ends_at' => now()->addDays(2),
        ]);

        $trialRes = $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/superadmin/businesses?status=trial');
        $trialIds = collect($trialRes->json('data.data'))->pluck('id')->toArray();

        $this->assertNotContains($pendingBusiness->id, $trialIds);
        $this->assertNotContains($suspendedBusiness->id, $trialIds);
    }

    public function test_paid_subscription_bypass_does_not_classify_as_expired(): void
    {
        $paidBusiness = $this->createBusiness([
            'name' => 'Paid Restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDays(5),
        ]);

        $plan = Plan::first() ?? Plan::create([
            'id' => 'business',
            'name' => 'Business Plan',
            'price' => 24999,
        ]);

        Subscription::create([
            'id' => (string) Str::uuid(),
            'business_id' => $paidBusiness->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'amount' => 24999,
            'current_period_ends_at' => now()->addMonth(),
        ]);

        $this->assertFalse($paidBusiness->isTrialExpired());
        $this->assertFalse($paidBusiness->isTrialActive());

        $expiredRes = $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/superadmin/businesses?status=expired');
        $expiredIds = collect($expiredRes->json('data.data'))->pluck('id')->toArray();
        $this->assertNotContains($paidBusiness->id, $expiredIds);
    }

    public function test_dashboard_overview_returns_accurate_trial_counts_and_alerts(): void
    {
        // 1 active trial
        $activeTrial = $this->createBusiness([
            'name' => 'Active Trial Hub',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(2),
        ]);

        // 1 expired trial
        $expiredOwner = User::factory()->create([
            'name' => 'Abdul Wajid Khan',
            'email' => 'wajid@test.com',
        ]);
        $expiredTrial = $this->createBusiness([
            'name' => 'Test Restaurant1',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subHours(12),
        ]);
        $this->attachOwner($expiredTrial, $expiredOwner);

        // 1 pending business
        $this->createBusiness([
            'name' => 'Pending Spot',
            'approval_status' => 'pending',
            'is_active' => false,
        ]);

        // 1 archived business with expired trial
        $archived = $this->createBusiness([
            'name' => 'Archived Spot',
            'approval_status' => 'approved',
            'is_active' => false,
            'trial_ends_at' => now()->subDays(10),
        ]);
        $archived->delete();

        $overviewRes = $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/superadmin/overview');

        $overviewRes->assertStatus(200);
        $kpis = $overviewRes->json('data.kpis');

        $this->assertEquals(1, $kpis['trial_active_businesses']);
        $this->assertEquals(1, $kpis['trial_expired_businesses']);

        $alerts = $overviewRes->json('data.trial_alerts');
        $this->assertIsArray($alerts);
        $this->assertCount(1, $alerts);
        $this->assertEquals($expiredTrial->id, $alerts[0]['business_id']);
        $this->assertEquals('Test Restaurant1', $alerts[0]['business_name']);
        $this->assertEquals('Abdul Wajid Khan', $alerts[0]['owner_name']);
        $this->assertGreaterThan(0, $alerts[0]['expired_for_seconds']);
    }

    public function test_existing_filters_and_combining_with_search_and_vertical(): void
    {
        $expiredRestaurant = $this->createBusiness([
            'name' => 'Alpha Pizza',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDay(),
        ]);

        $expiredSalon = $this->createBusiness([
            'name' => 'Beta Salon',
            'type' => 'salon',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDay(),
        ]);

        $activeBusiness = $this->createBusiness([
            'name' => 'Gamma Clinic',
            'type' => 'clinic',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => null,
        ]);

        $suspendedBusiness = $this->createBusiness([
            'name' => 'Delta Store',
            'approval_status' => 'approved',
            'is_active' => false,
        ]);

        // Test status=active
        $activeRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses?status=active');
        $activeIds = collect($activeRes->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($activeBusiness->id, $activeIds);
        $this->assertNotContains($suspendedBusiness->id, $activeIds);

        // Test status=suspended
        $suspRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses?status=suspended');
        $suspIds = collect($suspRes->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($suspendedBusiness->id, $suspIds);
        $this->assertNotContains($activeBusiness->id, $suspIds);

        // Test status=expired + vertical=restaurant
        $combinedVertical = $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/superadmin/businesses?status=expired&vertical=restaurant');
        $combIds = collect($combinedVertical->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($expiredRestaurant->id, $combIds);
        $this->assertNotContains($expiredSalon->id, $combIds);

        // Test status=expired + search=Alpha
        $combinedSearch = $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/superadmin/businesses?status=expired&search=Alpha');
        $searchIds = collect($combinedSearch->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($expiredRestaurant->id, $searchIds);
        $this->assertNotContains($expiredSalon->id, $searchIds);

        // Check pagination total
        $this->assertEquals(1, $combinedSearch->json('data.meta.total'));
    }

    public function test_active_filter_excludes_trials_and_matches_dashboard_semantics(): void
    {
        $regularActive = $this->createBusiness([
            'name' => 'Regular Active Biz',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => null,
        ]);

        $activeTrial = $this->createBusiness([
            'name' => 'Active Trial Biz',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(2),
        ]);

        $expiredTrial = $this->createBusiness([
            'name' => 'Expired Trial Biz',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDays(2),
        ]);

        // status=active must contain only regular active business among these
        $activeRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses?status=active');
        $activeIds = collect($activeRes->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($regularActive->id, $activeIds);
        $this->assertNotContains($activeTrial->id, $activeIds);
        $this->assertNotContains($expiredTrial->id, $activeIds);

        // overview active_businesses count matches status=active total
        $overviewRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/overview');
        $activeCount = $overviewRes->json('data.kpis.active_businesses');
        $this->assertEquals($activeCount, $activeRes->json('data.meta.total'));
    }

    public function test_suspended_business_with_expired_trial_date_does_not_pollute_expired_category(): void
    {
        $suspendedExpired = $this->createBusiness([
            'name' => 'Suspended Old Trial',
            'approval_status' => 'approved',
            'is_active' => false,
            'trial_ends_at' => now()->subDays(10),
        ]);

        $activeExpired = $this->createBusiness([
            'name' => 'Active Genuine Expired',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDays(2),
        ]);

        // Suspended business appears in status=suspended
        $suspRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses?status=suspended');
        $suspIds = collect($suspRes->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($suspendedExpired->id, $suspIds);
        $this->assertNotContains($activeExpired->id, $suspIds);

        // Suspended business does NOT appear in status=expired
        $expiredRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses?status=expired');
        $expiredIds = collect($expiredRes->json('data.data'))->pluck('id')->toArray();
        $this->assertNotContains($suspendedExpired->id, $expiredIds);
        $this->assertContains($activeExpired->id, $expiredIds);

        // KPI trial_expired_businesses does NOT include suspended business
        $overviewRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/overview');
        $this->assertEquals(1, $overviewRes->json('data.kpis.trial_expired_businesses'));

        // trial_alerts does NOT include suspended business
        $alerts = $overviewRes->json('data.trial_alerts');
        $alertBizIds = collect($alerts)->pluck('business_id')->toArray();
        $this->assertNotContains($suspendedExpired->id, $alertBizIds);
        $this->assertContains($activeExpired->id, $alertBizIds);
    }

    public function test_topped_up_business_with_expired_trial_is_not_displayed_as_trial_expired(): void
    {
        $unpaid = $this->createBusiness([
            'name' => 'Unpaid Diner',
            'trial_ends_at' => now()->subDay(),
        ]);
        $paid = $this->createBusiness([
            'name' => 'Paid Diner',
            'trial_ends_at' => now()->subDay(),
        ]);

        \App\Models\BusinessAiBudgetEntry::create([
            'business_id' => $paid->id,
            'entry_type' => \App\Models\BusinessAiBudgetEntry::ENTRY_TYPE_TOP_UP,
            'amount_minor' => 500000,
            'currency' => 'PKR',
            'created_by_type' => 'superadmin',
            'created_by_id' => $this->superAdmin->id,
            'reference' => 'topup-test-1',
            'idempotency_key' => 'topup-test-1',
        ]);

        $paidRes = $this->actingAs($this->superAdmin)
            ->getJson("/api/v1/superadmin/businesses/{$paid->id}");
        $paidRes->assertStatus(200);
        $this->assertFalse($paidRes->json('data.is_trial_expired'));
        $this->assertEquals('active', $paidRes->json('data.status'));

        $unpaidRes = $this->actingAs($this->superAdmin)
            ->getJson("/api/v1/superadmin/businesses/{$unpaid->id}");
        $this->assertTrue($unpaidRes->json('data.is_trial_expired'));
        $this->assertEquals('trial_expired', $unpaidRes->json('data.status'));

        $expiredList = $this->actingAs($this->superAdmin)
            ->getJson('/api/v1/superadmin/businesses?status=trial_expired');
        $ids = collect($expiredList->json('data.data'))->pluck('id')->all();
        $this->assertContains($unpaid->id, $ids);
        $this->assertNotContains($paid->id, $ids);

        // Access control is untouched: model-level trial expiry still true.
        $this->assertTrue($paid->fresh()->isTrialExpired());
    }

    public function test_show_business_returns_is_active_and_authoritative_status_for_expired_trial(): void
    {
        $expiredActive = $this->createBusiness([
            'name' => 'Expired Active Diner',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDay(),
        ]);

        $suspendedBiz = $this->createBusiness([
            'name' => 'Suspended Diner',
            'approval_status' => 'approved',
            'is_active' => false,
            'trial_ends_at' => now()->subDay(),
        ]);

        // 1. Show business for expired trial that is operationally active
        $resActive = $this->actingAs($this->superAdmin)
            ->getJson("/api/v1/superadmin/businesses/{$expiredActive->id}");
        $resActive->assertStatus(200);

        $this->assertArrayHasKey('is_active', $resActive->json('data'));
        $this->assertTrue($resActive->json('data.is_active'), 'Active expired trial must return is_active: true');
        $this->assertTrue($resActive->json('data.is_trial_expired'));
        $this->assertFalse($resActive->json('data.is_trial_active'));
        $this->assertEquals('trial_expired', $resActive->json('data.status'));

        // 2. Show business for suspended business
        $resSuspended = $this->actingAs($this->superAdmin)
            ->getJson("/api/v1/superadmin/businesses/{$suspendedBiz->id}");
        $resSuspended->assertStatus(200);

        $this->assertArrayHasKey('is_active', $resSuspended->json('data'));
        $this->assertFalse($resSuspended->json('data.is_active'), 'Suspended business must return is_active: false');
        $this->assertEquals('suspended', $resSuspended->json('data.status'));
    }

    public function test_recent_businesses_returns_authoritative_lifecycle_status_and_is_active(): void
    {
        // 1. Suspended
        $suspended = $this->createBusiness([
            'name' => 'Recent Suspended',
            'approval_status' => 'approved',
            'is_active' => false,
            'created_at' => now()->subMinutes(4),
        ]);

        // 2. Regular Active
        $regularActive = $this->createBusiness([
            'name' => 'Recent Active',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => null,
            'created_at' => now()->subMinutes(3),
        ]);

        // 3. Active Trial
        $activeTrial = $this->createBusiness([
            'name' => 'Recent Active Trial',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(2),
            'created_at' => now()->subMinutes(2),
        ]);

        // 4. Expired Trial
        $expiredTrial = $this->createBusiness([
            'name' => 'Recent Expired Trial',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDay(),
            'created_at' => now()->subMinute(),
        ]);

        $res = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/overview');
        $res->assertStatus(200);

        $recent = collect($res->json('data.recent_businesses'));

        $expiredRow = $recent->firstWhere('id', $expiredTrial->id);
        $this->assertNotNull($expiredRow);
        $this->assertEquals('trial_expired', $expiredRow['status']);
        $this->assertTrue($expiredRow['is_active']);
        $this->assertTrue($expiredRow['is_trial_expired']);
        $this->assertFalse($expiredRow['is_trial_active']);

        $activeTrialRow = $recent->firstWhere('id', $activeTrial->id);
        $this->assertNotNull($activeTrialRow);
        $this->assertEquals('trial_active', $activeTrialRow['status']);
        $this->assertTrue($activeTrialRow['is_active']);
        $this->assertFalse($activeTrialRow['is_trial_expired']);
        $this->assertTrue($activeTrialRow['is_trial_active']);

        $regularActiveRow = $recent->firstWhere('id', $regularActive->id);
        $this->assertNotNull($regularActiveRow);
        $this->assertEquals('active', $regularActiveRow['status']);
        $this->assertTrue($regularActiveRow['is_active']);
        $this->assertFalse($regularActiveRow['is_trial_expired']);
        $this->assertFalse($regularActiveRow['is_trial_active']);

        $suspendedRow = $recent->firstWhere('id', $suspended->id);
        $this->assertNotNull($suspendedRow);
        $this->assertEquals('suspended', $suspendedRow['status']);
        $this->assertFalse($suspendedRow['is_active']);
    }

    public function test_dashboard_consistency_end_to_end_for_expired_trial_business(): void
    {
        $fixture = $this->createBusiness([
            'name' => 'EndToEnd Consistency Bistro',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDays(2),
        ]);

        // A) Businesses list returns is_trial_expired = true, is_active = true
        $listRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses');
        $listRow = collect($listRes->json('data.data'))->firstWhere('id', $fixture->id);
        $this->assertNotNull($listRow);
        $this->assertTrue($listRow['is_trial_expired']);
        $this->assertTrue($listRow['is_active']);

        // B) Expired filter includes it
        $expFilterRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses?status=expired');
        $expIds = collect($expFilterRes->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($fixture->id, $expIds);

        // C) Active filter excludes it
        $actFilterRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/businesses?status=active');
        $actIds = collect($actFilterRes->json('data.data'))->pluck('id')->toArray();
        $this->assertNotContains($fixture->id, $actIds);

        // D) Dashboard Overview
        $overviewRes = $this->actingAs($this->superAdmin)->getJson('/api/v1/superadmin/overview');
        $this->assertGreaterThanOrEqual(1, $overviewRes->json('data.kpis.trial_expired_businesses'));

        // E) Needs Attention alert includes it
        $alertIds = collect($overviewRes->json('data.trial_alerts'))->pluck('business_id')->toArray();
        $this->assertContains($fixture->id, $alertIds);

        // F) Recent Businesses has authoritative status trial_expired
        $recentRow = collect($overviewRes->json('data.recent_businesses'))->firstWhere('id', $fixture->id);
        $this->assertNotNull($recentRow);
        $this->assertEquals('trial_expired', $recentRow['status']);
        $this->assertTrue($recentRow['is_active']);

        // G) Business 360 detail
        $showRes = $this->actingAs($this->superAdmin)->getJson("/api/v1/superadmin/businesses/{$fixture->id}");
        $this->assertEquals('trial_expired', $showRes->json('data.status'));
        $this->assertTrue($showRes->json('data.is_trial_expired'));
        $this->assertTrue($showRes->json('data.is_active'));
    }
}
