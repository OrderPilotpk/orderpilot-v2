<?php

namespace Tests\Feature;

use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MonthlySignupApprovalIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $regularUser;

    private int $signupPhoneSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlanSeeder::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        $this->regularUser = User::factory()->create(['is_superadmin' => false]);
        Carbon::setTestNow(Carbon::parse('2026-10-10 10:00:00 UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_signup_saves_selected_monthly_plan_version_and_leaves_business_pending(): void
    {
        $version = $this->createVersion('pro');

        $response = $this->signup('pro', $version->id);
        $response->assertCreated()->assertJsonPath('data.approval_pending', true);

        $business = Business::where('name', 'Monthly pro')->sole();
        $this->assertSame('pending', $business->approval_status);
        $this->assertFalse($business->is_active);
        $this->assertSame(BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $business->metadata['subscription_billing_request']['billing_model']);
        $this->assertSame($version->id, $business->metadata['subscription_billing_request']['plan_version_id']);
    }

    public function test_pending_monthly_business_displays_requested_plan_in_superadmin_list_and_detail(): void
    {
        $version = $this->createVersion('starter', priceMinor: 450000);
        $this->signup('starter', $version->id);
        $business = Business::where('name', 'Monthly starter')->sole();

        // 1. SuperAdmin business list endpoint
        $listResponse = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/businesses?status=pending');
        $listResponse->assertOk();
        $item = collect($listResponse->json('data.data'))->firstWhere('id', $business->id);
        $this->assertNotNull($item);
        $this->assertSame('monthly_subscription', $item['requested_billing_model']);
        $this->assertSame($version->id, $item['requested_plan_version_id']);
        $this->assertSame('Plan starter', $item['requested_plan_name']);
        $this->assertSame(450000, $item['requested_plan_price_minor']);
        $this->assertSame('PKR', $item['requested_plan_currency']);
        $this->assertSame(1, $item['requested_plan_version']);
        $this->assertTrue($item['is_requested_version_eligible']);

        // 2. SuperAdmin business detail endpoint
        $detailResponse = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}");
        $detailResponse->assertOk();
        $detailResponse->assertJsonPath('data.requested_billing_model', 'monthly_subscription')
            ->assertJsonPath('data.requested_plan_version_id', $version->id)
            ->assertJsonPath('data.requested_plan_name', 'Plan starter')
            ->assertJsonPath('data.requested_plan_price_minor', 450000)
            ->assertJsonPath('data.requested_plan_version', 1)
            ->assertJsonPath('data.is_requested_version_eligible', true);
    }

    public function test_monthly_approval_provisions_exactly_14_day_trial_and_initial_invoice(): void
    {
        $version = $this->createVersion('trial14');
        $this->signup('trial14', $version->id);
        $business = Business::where('name', 'Monthly trial14')->sole();

        $approvalTime = Carbon::now();
        $expectedTrialEnd = $approvalTime->copy()->addDays(14);

        $response = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $version->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION)
            ->assertJsonPath('data.trial_started_at', $approvalTime->toIso8601String())
            ->assertJsonPath('data.trial_ends_at', $expectedTrialEnd->toIso8601String());

        $subscription = BusinessSubscription::query()->where('business_id', $business->id)->sole();
        $this->assertSame('trialing', $subscription->status);
        $this->assertSame($version->id, $subscription->plan_version_id);
        $this->assertTrue($subscription->trial_ends_at->equalTo($expectedTrialEnd));

        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame($version->id, $invoice->plan_version_id);

        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $this->assertSame(BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $contract->billing_model);
    }

    public function test_initial_invoice_and_contract_are_not_duplicated_on_retry(): void
    {
        $version = $this->createVersion('idempotent');
        $this->signup('idempotent', $version->id);
        $business = Business::where('name', 'Monthly idempotent')->sole();

        $payload = [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $version->id,
        ];

        // First approval
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $payload)->assertOk();
        $firstTrialEnd = BusinessSubscription::query()->where('business_id', $business->id)->sole()->trial_ends_at;

        // Second approval attempt 2 hours later
        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $payload)->assertOk();

        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(1, BusinessSubscription::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, SubscriptionInvoice::query()->where('business_id', $business->id)->count());
        $this->assertTrue(BusinessSubscription::query()->where('business_id', $business->id)->sole()->trial_ends_at->equalTo($firstTrialEnd));
    }

    public function test_stale_or_unpublished_monthly_plan_cannot_silently_be_approved(): void
    {
        $version = $this->createVersion('stale');
        $this->signup('stale', $version->id);
        $business = Business::where('name', 'Monthly stale')->sole();

        // Expire the version so it becomes stale
        DB::table('subscription_plan_versions')->where('id', $version->id)->update([
            'effective_until' => Carbon::now()->subMinute(),
        ]);

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $version->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'MONTHLY_PLAN_SELECTION_STALE');

        $this->assertSame('pending', $business->fresh()->approval_status);
        $this->assertFalse($business->fresh()->is_active);
        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessSubscription::query()->where('business_id', $business->id)->count());
    }

    public function test_requested_monthly_cannot_accidentally_become_pay_per_order(): void
    {
        $version = $this->createVersion('guard');
        $this->signup('guard', $version->id);
        $business = Business::where('name', 'Monthly guard')->sole();

        // Attempting to approve Monthly applicant as pay_per_order must fail
        $response = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'trial_days' => 3,
        ]);

        $response->assertStatus(422)->assertJsonPath('error.code', 'BILLING_MODEL_MISMATCH');
        $this->assertSame('pending', $business->fresh()->approval_status);
        $this->assertFalse($business->fresh()->is_active);
        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_ppo_approval_remains_unchanged(): void
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'PPO Restaurant',
            'email' => 'ppo-owner@example.test',
            'password' => 'Password123!',
            'business_name' => 'PPO Restaurant',
            'business_type' => 'restaurant',
            'requested_plan' => 'trial',
            'phone' => '+923001234567',
            'address' => '123 Test Street, Hyderabad',
        ])->assertCreated();

        $business = Business::where('name', 'PPO Restaurant')->sole();
        $this->assertNull($business->metadata['subscription_billing_request']);

        $response = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'trial_days' => 7,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.billing_model', BusinessBillingContract::MODEL_PAY_PER_ORDER);

        $this->assertTrue($business->fresh()->is_active);
        $this->assertSame('approved', $business->fresh()->approval_status);
        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $this->assertSame(BusinessBillingContract::MODEL_PAY_PER_ORDER, $contract->billing_model);
    }

    public function test_non_superadmin_approval_remains_forbidden(): void
    {
        $version = $this->createVersion('forbidden');
        $this->signup('forbidden', $version->id);
        $business = Business::where('name', 'Monthly forbidden')->sole();

        $this->actingAs($this->regularUser)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $version->id,
        ])->assertForbidden();

        $this->assertSame('pending', $business->fresh()->approval_status);
    }

    public function test_approved_monthly_business_detail_and_feature_access_contract(): void
    {
        $version = $this->createVersion('detail-monthly', priceMinor: 120000, features: [
            'ai_bot' => true,
            'catalog_sync' => true,
            'order_placement' => true,
            'analytics' => false,
            'broadcast' => false,
        ]);

        $this->signup('detail-monthly', $version->id);
        $business = Business::where('name', 'Monthly detail-monthly')->sole();

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $version->id,
        ])->assertOk();

        // 1. Approved Monthly business detail endpoint returns HTTP 200
        $res = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}");
        $res->assertOk();

        $res->assertJsonPath('data.approval_status', 'approved');
        $res->assertJsonPath('data.plan', 'Plan detail-monthly (v1)');
        $res->assertJsonPath('data.plan_access.active_subscription.plan_name', 'Plan detail-monthly');
        $res->assertJsonPath('data.plan_access.active_subscription.plan_version', 1);
        $res->assertJsonPath('data.plan_access.active_subscription.status', 'trialing');
        $res->assertJsonPath('data.plan_access.active_subscription.billing_cycle', 'monthly');
        $res->assertJsonPath('data.plan_access.active_subscription.amount', 1200);
        $this->assertNull($res->json('data.plan_access.requested_plan'), 'Approved business must not have pending requested plan');

        // 2. Feature access mapping
        $features = collect($res->json('data.feature_access'));
        $aiFeature = $features->firstWhere('featureKey', 'ai_bot');
        $analyticsFeature = $features->firstWhere('featureKey', 'analytics');
        $broadcastFeature = $features->firstWhere('featureKey', 'broadcast');

        $this->assertTrue($aiFeature['planAccess']);
        $this->assertNull($aiFeature['adminOverride']);
        $this->assertTrue($aiFeature['finalAccess']);

        $this->assertFalse($analyticsFeature['planAccess']);
        $this->assertNull($analyticsFeature['adminOverride']);
        $this->assertFalse($analyticsFeature['finalAccess']);

        $this->assertFalse($broadcastFeature['planAccess']);
        $this->assertNull($broadcastFeature['adminOverride']);
        $this->assertFalse($broadcastFeature['finalAccess']);

        // 3. Explicit SuperAdmin feature override is represented correctly
        $business->setFeatureOverride('analytics', true, 'VIP trial grant');

        $res2 = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}");
        $res2->assertOk();
        $features2 = collect($res2->json('data.feature_access'));
        $analyticsFeature2 = $features2->firstWhere('featureKey', 'analytics');

        $this->assertFalse($analyticsFeature2['planAccess']);
        $this->assertTrue($analyticsFeature2['adminOverride']);
        $this->assertTrue($analyticsFeature2['finalAccess']);
        $this->assertSame('VIP trial grant', $analyticsFeature2['overrideReason']);

        // 4. Legacy metadata.features does NOT misrepresent Monthly entitlements or show as admin override
        $meta = $business->fresh()->metadata ?? [];
        $meta['features'] = ['broadcast' => true];
        $business->metadata = $meta;
        $business->save();

        $res3 = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$business->id}");
        $res3->assertOk();
        $features3 = collect($res3->json('data.feature_access'));
        $broadcastFeature3 = $features3->firstWhere('featureKey', 'broadcast');

        $this->assertFalse($broadcastFeature3['planAccess']);
        $this->assertNull($broadcastFeature3['adminOverride'], 'Legacy metadata.features must not be exposed as explicit admin override for Monthly');
        $this->assertFalse($broadcastFeature3['finalAccess'], 'Legacy metadata.features must not bypass Monthly plan version features');

        // 5. PPO business detail behavior remains unchanged
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'PPO Detail Biz',
            'email' => 'ppo-detail@example.test',
            'password' => 'Password123!',
            'business_name' => 'PPO Detail Biz',
            'business_type' => 'restaurant',
            'currency' => 'PKR',
            'requested_billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'phone' => '+923001234567',
            'address' => '123 Test Street, Hyderabad',
        ])->assertCreated();

        $ppoBiz = Business::where('name', 'PPO Detail Biz')->sole();
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$ppoBiz->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'trial_days' => 5,
        ])->assertOk();

        $ppoRes = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$ppoBiz->id}");
        $ppoRes->assertOk();
        $ppoRes->assertJsonPath('data.approval_status', 'approved');
        $ppoRes->assertJsonPath('data.status', 'trial_active');
    }

    private function signup(string $suffix, string $versionId)
    {
        return $this->postJson('/api/v1/auth/signup', [
            'name' => 'Monthly '.$suffix,
            'email' => $suffix.'@example.test',
            'password' => 'Password123!',
            'business_name' => 'Monthly '.$suffix,
            'business_type' => 'restaurant',
            'address' => '123 Test Street, Hyderabad',
            'phone' => sprintf('+923%09d', ++$this->signupPhoneSequence),
            'currency' => 'PKR',
            'requested_billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'requested_plan_version_id' => $versionId,
        ]);
    }

    private function createVersion(string $suffix, int $priceMinor = 100000, bool $public = true, array $features = ['ai_bot' => true]): SubscriptionPlanVersion
    {
        $plan = Plan::create([
            'id' => 'plan-'.$suffix.'-'.uniqid(),
            'name' => 'Plan '.$suffix,
            'slug' => 'slug-'.$suffix.'-'.uniqid(),
            'price_monthly' => 0,
            'price_yearly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 2,
            'features' => [],
            'is_active' => true,
            'is_public' => $public,
        ]);

        return app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            [
                'price_minor' => $priceMinor,
                'currency' => 'PKR',
                'staff_limit' => 2,
                'features_snapshot' => $features,
            ],
            CarbonImmutable::parse('2026-01-01 00:00:00 UTC'),
            'Fixture version',
            null,
        );
    }
}
