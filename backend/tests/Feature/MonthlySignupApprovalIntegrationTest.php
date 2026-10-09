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

    private function signup(string $suffix, string $versionId)
    {
        return $this->postJson('/api/v1/auth/signup', [
            'name' => 'Monthly '.$suffix,
            'email' => $suffix.'@example.test',
            'password' => 'Password123!',
            'business_name' => 'Monthly '.$suffix,
            'business_type' => 'restaurant',
            'currency' => 'PKR',
            'requested_billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'requested_plan_version_id' => $versionId,
        ]);
    }

    private function createVersion(string $suffix, int $priceMinor = 100000, bool $public = true): SubscriptionPlanVersion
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
                'features_snapshot' => ['ai_bot' => true],
            ],
            CarbonImmutable::parse('2026-01-01 00:00:00 UTC'),
            'Fixture version',
            null,
        );
    }
}
