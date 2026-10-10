<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessStaffSeatService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class MonthlyStaffSeatLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_seat_limit_is_strictly_enforced_for_monthly_subscriptions(): void
    {
        $service = app(BusinessStaffSeatService::class);

        // Create Monthly business with a plan version that allows 2 staff seats
        $business = $this->monthlyBusinessWithStaffLimit(2);

        $owner = User::factory()->create(['name' => 'Owner User']);
        $service->addMember($business, $owner, 'owner', true);

        $staff1 = User::factory()->create(['name' => 'Staff 1']);
        $service->addMember($business, $staff1, 'operator', true);

        $this->assertSame(2, $service->getActiveStaffCount($business));
        $this->assertSame(2, $service->getStaffLimit($business));
        $this->assertFalse($service->canAddStaffMember($business));

        // 3rd staff member addition must fail with LogicException
        $staff2 = User::factory()->create(['name' => 'Staff 2']);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('STAFF_LIMIT_EXCEEDED');
        $service->addMember($business, $staff2, 'operator', true);
    }

    public function test_inactive_members_do_not_consume_quota_until_activated(): void
    {
        $service = app(BusinessStaffSeatService::class);
        $business = $this->monthlyBusinessWithStaffLimit(2);

        $owner = User::factory()->create();
        $service->addMember($business, $owner, 'owner', true);

        $staff1 = User::factory()->create();
        $service->addMember($business, $staff1, 'operator', true);

        // Add 3rd member as INACTIVE (e.g. pending invite)
        $staff2 = User::factory()->create();
        $inactiveMember = $service->addMember($business, $staff2, 'operator', false);
        $this->assertFalse($inactiveMember->is_active);
        $this->assertSame(2, $service->getActiveStaffCount($business));

        // Activating 3rd member while at limit must fail
        try {
            $service->activateMember($inactiveMember);
            $this->fail('Activating member over seat limit must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('STAFF_LIMIT_EXCEEDED', $e->getMessage());
        }

        // Deactivating staff1 frees a seat, allowing staff2 activation
        BusinessMember::where('business_id', $business->id)->where('user_id', $staff1->id)->update(['is_active' => false]);
        $this->assertSame(1, $service->getActiveStaffCount($business));
        $this->assertTrue($service->canAddStaffMember($business));

        $activated = $service->activateMember($inactiveMember);
        $this->assertTrue($activated->is_active);
        $this->assertSame(2, $service->getActiveStaffCount($business));
    }

    public function test_downgrade_preserves_existing_members_but_blocks_additional_seats(): void
    {
        $service = app(BusinessStaffSeatService::class);
        $planVersionService = app(SubscriptionPlanVersionService::class);

        $plan = Plan::create([
            'id' => 'downgrade-plan-'.Str::random(6),
            'name' => 'Downgrade Plan',
            'slug' => 'downgrade-'.Str::random(6),
            'price_monthly' => 10000,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
        ]);

        $vHigh = $planVersionService->create($plan->id, [
            'price_minor' => 1000000,
            'currency' => 'PKR',
            'staff_limit' => 5,
            'features_snapshot' => ['orders' => true],
        ], CarbonImmutable::parse('2026-01-01 UTC'), 'High limit');

        $business = Business::create([
            'name' => 'Downgrade Biz',
            'slug' => 'downgrade-biz-'.Str::random(5),
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly');
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $vHigh->id, CarbonImmutable::parse('2026-01-01 UTC'));

        // Add 4 active members (within limit of 5)
        for ($i = 0; $i < 4; $i++) {
            $u = User::factory()->create();
            $service->addMember($business, $u, 'operator', true);
        }
        $this->assertSame(4, $service->getActiveStaffCount($business));

        // Downgrade: Create version with staff_limit = 2 and update subscription plan_version_id
        $vLow = $planVersionService->supersedeOpenEnded($plan->id, [
            'price_minor' => 500000,
            'currency' => 'PKR',
            'staff_limit' => 2,
            'features_snapshot' => ['orders' => true],
        ], CarbonImmutable::parse('2026-02-01 UTC'), 'Low limit');

        $sub->update(['plan_version_id' => $vLow->id]);

        // Existing 4 members are preserved
        $this->assertSame(4, $service->getActiveStaffCount($business));
        $this->assertSame(2, $service->getStaffLimit($business));

        // But new seat additions are blocked
        $this->assertFalse($service->canAddStaffMember($business));
        $newGuy = User::factory()->create();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('STAFF_LIMIT_EXCEEDED');
        $service->addMember($business, $newGuy, 'operator', true);
    }

    public function test_tenant_isolation_prevents_cross_tenant_seat_counting(): void
    {
        $service = app(BusinessStaffSeatService::class);
        $bizA = $this->monthlyBusinessWithStaffLimit(2);
        $bizB = $this->monthlyBusinessWithStaffLimit(2);

        $uA1 = User::factory()->create();
        $uA2 = User::factory()->create();
        $service->addMember($bizA, $uA1, 'owner', true);
        $service->addMember($bizA, $uA2, 'operator', true);

        // Biz A is at capacity (2/2)
        $this->assertSame(2, $service->getActiveStaffCount($bizA));
        $this->assertFalse($service->canAddStaffMember($bizA));

        // Biz B is empty (0/2) and can accept members independently
        $this->assertSame(0, $service->getActiveStaffCount($bizB));
        $this->assertTrue($service->canAddStaffMember($bizB));

        $uB1 = User::factory()->create();
        $memberB = $service->addMember($bizB, $uB1, 'owner', true);
        $this->assertSame(1, $service->getActiveStaffCount($bizB));
        $this->assertSame($bizB->id, $memberB->business_id);
    }

    public function test_subscription_controller_show_returns_truthful_null_when_no_subscription(): void
    {
        $business = Business::create([
            'name' => 'Empty Sub Cafe',
            'slug' => 'empty-sub-cafe-'.Str::random(5),
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $user = User::factory()->create();
        $business->users()->attach($user->id, [
            'id' => (string) Str::uuid(),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription');

        $response->assertStatus(200);
        $this->assertNull($response->json('data.subscription'));
        $this->assertSame(1, $response->json('data.usage.staff_users.used'));
    }

    public function test_superadmin_plans_does_not_seed_on_get_and_returns_truthful_empty_list(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Ensure plans table is empty
        Plan::query()->delete();

        $response = $this->actingAs($admin)->getJson('/api/v1/superadmin/plans');
        $response->assertStatus(200);

        // Must NOT run PlanSeeder side effect
        $this->assertSame(0, Plan::count());
        $this->assertEmpty($response->json('data.plans'));
    }

    private function monthlyBusinessWithStaffLimit(int $limit): Business
    {
        $business = Business::create([
            'name' => 'Monthly Biz '.Str::random(6),
            'slug' => 'monthly-biz-'.Str::random(6),
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $now = CarbonImmutable::now();
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            $now->subMonth(),
            'Monthly contract'
        );

        $plan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Test Plan',
            'slug' => 'test-plan-'.Str::random(8),
            'price_monthly' => 1000,
            'currency' => 'PKR',
            'max_staff_users' => $limit,
            'features' => [],
        ]);

        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            [
                'price_minor' => 100000,
                'currency' => 'PKR',
                'staff_limit' => $limit,
                'features_snapshot' => ['orders' => true],
            ],
            $now->subMonth(),
            'Test version'
        );

        app(BusinessSubscriptionService::class)->startTrial(
            $business->id,
            $version->id,
            $now
        );

        return $business;
    }
}
