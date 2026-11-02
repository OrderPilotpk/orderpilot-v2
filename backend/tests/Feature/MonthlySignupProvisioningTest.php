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

class MonthlySignupProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $signupPhoneSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        Carbon::setTestNow(Carbon::parse('2026-10-08 12:34:56 UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_monthly_signup_records_only_the_selected_current_public_version_until_approval(): void
    {
        $version = $this->version('valid');

        $this->signup('valid', $version->id)->assertCreated()->assertJsonPath('data.approval_pending', true);

        $business = Business::where('name', 'Monthly valid')->sole();
        $this->assertSame('pending', $business->approval_status);
        $this->assertFalse($business->is_active);
        $this->assertSame('', $business->requested_plan);
        $this->assertSame(BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $business->metadata['subscription_billing_request']['billing_model']);
        $this->assertSame($version->id, $business->metadata['subscription_billing_request']['plan_version_id']);
        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessSubscription::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $business->id)->count());
    }

    public function test_private_future_and_expired_monthly_versions_are_rejected_at_signup(): void
    {
        $private = $this->version('private', public: false);
        $future = $this->version('future', effectiveFrom: '2026-11-01');
        $expired = $this->version('expired', effectiveFrom: '2026-01-01', effectiveUntil: '2026-10-01');

        foreach ([$private, $future, $expired] as $index => $version) {
            $this->signup('invalid-'.$index, $version->id)
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'MONTHLY_PLAN_SELECTION_INVALID');
        }

        $this->assertSame(0, Business::query()->where('name', 'like', 'Monthly invalid-%')->count());
    }

    public function test_monthly_approval_provisions_one_contract_trial_and_initial_invoice_and_allows_owner_login(): void
    {
        $version = $this->version('approve');
        $this->signup('approve', $version->id);
        $business = Business::where('name', 'Monthly approve')->sole();

        $response = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
        ])->assertOk();

        $subscription = BusinessSubscription::query()->where('business_id', $business->id)->sole();
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $response->assertJsonPath('data.billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION)
            ->assertJsonPath('data.subscription_id', $subscription->id)
            ->assertJsonPath('data.trial_started_at', Carbon::now()->toIso8601String())
            ->assertJsonPath('data.trial_ends_at', Carbon::now()->copy()->addDays(14)->toIso8601String());
        $this->assertTrue($business->fresh()->is_active);
        $this->assertSame('approved', $business->fresh()->approval_status);
        $this->assertSame('trialing', $subscription->status);
        $this->assertSame($version->id, $subscription->plan_version_id);
        $this->assertTrue($subscription->trial_ends_at->equalTo(Carbon::now()->copy()->addDays(14)));
        $this->assertTrue($contract->effective_from->equalTo(Carbon::now()));
        $this->assertSame($subscription->id, $invoice->subscription_id);
        $this->assertSame($version->id, $invoice->plan_version_id);

        $this->postJson('/api/v1/auth/login', ['email' => 'approve@example.test', 'password' => 'Password123!'])
            ->assertForbidden()->assertJsonPath('error.code', 'EMAIL_VERIFICATION_REQUIRED');
        $this->assertNull(User::where('email', 'approve@example.test')->sole()->email_verified_at);

        User::where('email', 'approve@example.test')->update(['email_verified_at' => Carbon::now()]);
        $this->postJson('/api/v1/auth/login', ['email' => 'approve@example.test', 'password' => 'Password123!'])
            ->assertOk()->assertJsonPath('data.business.id', $business->id);
    }

    public function test_monthly_approval_is_idempotent_without_resetting_trial_or_financial_records(): void
    {
        $version = $this->version('retry');
        $this->signup('retry', $version->id);
        $business = Business::where('name', 'Monthly retry')->sole();
        $payload = ['billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION];
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $payload)->assertOk();
        $trialEndsAt = BusinessSubscription::query()->where('business_id', $business->id)->sole()->trial_ends_at;

        Carbon::setTestNow(Carbon::now()->addHour());
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $payload)->assertOk();

        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(1, BusinessSubscription::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, SubscriptionInvoice::query()->where('business_id', $business->id)->count());
        $this->assertTrue(BusinessSubscription::query()->where('business_id', $business->id)->sole()->trial_ends_at->equalTo($trialEndsAt));
    }

    public function test_stale_monthly_selection_cannot_silently_change_pricing_or_activate_business(): void
    {
        $version = $this->version('stale');
        $this->signup('stale', $version->id);
        $business = Business::where('name', 'Monthly stale')->sole();
        DB::table('subscription_plan_versions')->where('id', $version->id)->update(['effective_until' => Carbon::now()]);

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
        ])->assertUnprocessable()->assertJsonPath('error.code', 'MONTHLY_PLAN_SELECTION_STALE');

        $this->assertSame('pending', $business->fresh()->approval_status);
        $this->assertFalse($business->fresh()->is_active);
        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessSubscription::query()->where('business_id', $business->id)->count());
    }

    public function test_monthly_approval_failure_rolls_back_new_contract_and_business_state(): void
    {
        $version = $this->version('rollback');
        $this->signup('rollback', $version->id);
        $business = Business::where('name', 'Monthly rollback')->sole();
        BusinessSubscription::create(['business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'status' => 'trialing', 'currency' => 'PKR', 'current_guard' => 'current']);

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
        ])->assertUnprocessable();

        $this->assertSame('pending', $business->fresh()->approval_status);
        $this->assertFalse($business->fresh()->is_active);
        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $business->id)->count());
    }

    public function test_legacy_ppo_signup_remains_unchanged(): void
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'PPO Owner', 'email' => 'ppo@example.test', 'password' => 'Password123!', 'business_name' => 'PPO business', 'business_type' => 'restaurant', 'requested_plan' => 'business', 'phone' => '+923001234567', 'address' => '123 Test Street, Hyderabad',
        ])->assertCreated();
        $business = Business::where('name', 'PPO business')->sole();
        $this->assertSame('business', $business->requested_plan);
        $this->assertNull($business->metadata['subscription_billing_request']);
        $this->assertSame(0, BusinessSubscription::query()->where('business_id', $business->id)->count());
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

    private function version(string $suffix, bool $public = true, string $effectiveFrom = '2026-01-01', ?string $effectiveUntil = null): SubscriptionPlanVersion
    {
        $plan = Plan::create(['id' => 'signup-plan-'.uniqid(), 'name' => 'Signup '.$suffix, 'slug' => 'signup-'.$suffix.'-'.uniqid(), 'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'PKR', 'max_staff_users' => 1, 'features' => [], 'is_active' => true, 'is_public' => $public]);

        return app(SubscriptionPlanVersionService::class)->create($plan->id, ['price_minor' => 1000, 'currency' => 'PKR', 'staff_limit' => 1, 'features_snapshot' => ['ai_bot' => true]], CarbonImmutable::parse($effectiveFrom.' UTC'), 'Signup fixture', $effectiveUntil ? CarbonImmutable::parse($effectiveUntil.' UTC') : null);
    }
}
