<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessMember;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonthlyBillingRecoveryAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_financially_restricted_monthly_owner_can_access_billing_overview_and_invoices(): void
    {
        $business = $this->monthlyBusiness('fin-recovery', [
            'is_active' => false,
            'metadata' => [
                'suspension_type' => 'financial',
                'suspension_reason' => 'unpaid_monthly_subscription',
            ],
        ]);
        $owner = $this->owner($business);
        $this->receivingAccount();

        // Billing overview remains available for financial recovery
        $overviewResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview');

        $overviewResponse->assertOk()
            ->assertJsonPath('data.billing_model', 'monthly_subscription');

        // Invoices list remains available for financial recovery
        $invoicesResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices');

        $invoicesResponse->assertOk();
    }

    public function test_financially_restricted_monthly_owner_can_submit_payment_and_access_receiving_accounts(): void
    {
        $business = $this->monthlyBusiness('fin-pay', [
            'is_active' => false,
            'metadata' => [
                'suspension_type' => 'financial',
                'suspension_reason' => 'unpaid',
            ],
        ]);
        $owner = $this->owner($business);
        $this->receivingAccount();

        // Receiving accounts available for payment instructions
        $accountsResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/receiving-accounts');

        $accountsResponse->assertOk();

        // Payment submission succeeds to allow debt settlement
        $paymentResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/subscription-billing/payments', [
                'amount_minor' => 1000,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'REC-12345',
            ]);

        $paymentResponse->assertCreated()
            ->assertJsonPath('data.status', 'pending_verification');
    }

    public function test_financially_restricted_monthly_owner_cannot_access_unrelated_workspace_privileges(): void
    {
        $business = $this->monthlyBusiness('fin-deny-ws', [
            'is_active' => false,
            'metadata' => [
                'suspension_type' => 'financial',
                'suspension_reason' => 'non_payment',
            ],
        ]);
        $owner = $this->owner($business);

        // Access to workspace settings/dashboard is denied with FINANCIAL_RESTRICTION
        $workspaceResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace');

        $workspaceResponse->assertStatus(403)
            ->assertJsonPath('error.code', 'FINANCIAL_RESTRICTION');

        // Access to orders workspace is also denied
        $ordersResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/orders');

        $ordersResponse->assertStatus(403)
            ->assertJsonPath('error.code', 'FINANCIAL_RESTRICTION');
    }

    public function test_non_owner_staff_cannot_access_billing_recovery_when_financially_restricted(): void
    {
        $business = $this->monthlyBusiness('fin-staff-deny', [
            'is_active' => false,
            'metadata' => [
                'suspension_type' => 'financial',
                'suspension_reason' => 'billing_hold',
            ],
        ]);
        $staff = User::factory()->create();
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $staff->id,
            'role' => 'waiter',
            'is_active' => true,
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview');

        $response->assertStatus(403);
    }

    public function test_global_security_suspension_denies_all_routes_including_billing_recovery(): void
    {
        $business = $this->monthlyBusiness('sec-deny-all', [
            'is_active' => false,
            'metadata' => [
                'suspension_type' => 'security',
                'suspension_reason' => 'Terms of service violation',
            ],
        ]);
        $owner = $this->owner($business);

        // Security suspension must NEVER be bypassed by billing recovery
        $billingResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview');

        $billingResponse->assertStatus(403)
            ->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');

        $workspaceResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace');

        $workspaceResponse->assertStatus(403)
            ->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');
    }

    public function test_unpaid_monthly_business_restricts_new_managed_orders_and_ai_automation_in_access_policy(): void
    {
        $business = $this->monthlyBusiness('unpaid-policy', [
            'is_active' => true,
        ]);
        $policy = app(BusinessServiceAccessPolicy::class);

        // Far future date after trial expiration with no paid invoice settlement
        $afterTrial = CarbonImmutable::parse('2026-03-01 UTC');

        $orderDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterTrial);
        $this->assertFalse($orderDecision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $orderDecision['reason_code']);

        $aiDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $afterTrial);
        $this->assertFalse($aiDecision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $aiDecision['reason_code']);

        // Non-managed capabilities (billing reads, settings) remain permitted
        $generalDecision = $policy->decide($business, 'view_billing_history', $afterTrial);
        $this->assertTrue($generalDecision['allowed']);
    }

    public function test_operational_hold_blocks_workspace_operations_while_permitting_billing_recovery(): void
    {
        $business = $this->monthlyBusiness('active-op-hold', [
            'is_active' => true,
            'metadata' => [
                'operational_hold' => 'financial',
            ],
        ]);
        $owner = $this->owner($business);
        $this->receivingAccount();

        // Billing overview accessible for recovery
        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview')
            ->assertOk();

        // Workspace operations blocked
        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FINANCIAL_RESTRICTION');

        // Access policy blocks managed order capability
        $policy = app(BusinessServiceAccessPolicy::class);
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
        $this->assertContains('OPERATIONAL_HOLD', $decision['restriction_codes']);
        $this->assertContains('MONTHLY_PAYMENT_REQUIRED', $decision['restriction_codes']);
    }

    public function test_superadmin_payment_issue_suspension_without_structured_hold_is_strictly_blocked(): void
    {
        // SuperAdmin toggle-status suspension sets suspension_reason = 'Payment Issue' without structured hold
        $business = $this->monthlyBusiness('payment-issue-hard', [
            'is_active' => false,
            'metadata' => [
                'suspension_reason' => 'Payment Issue',
                'suspension_notes' => 'Invoice unpaid for over 30 days',
            ],
        ]);
        $owner = $this->owner($business);

        // Cannot bypass via billing recovery: fuzzy string matching is forbidden
        $billingResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview');

        $billingResponse->assertStatus(403)
            ->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');

        $workspaceResponse = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace');

        $workspaceResponse->assertStatus(403)
            ->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');
    }

    public function test_ppo_operational_access_cannot_bypass_valid_financial_hold(): void
    {
        $business = Business::create([
            'name' => 'PPO Hold Restaurant',
            'slug' => 'ppo-hold-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'UTC',
            'is_active' => true,
            'approval_status' => 'approved',
            'metadata' => [
                'operational_hold' => 'financial',
            ],
        ]);

        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO fixture'
        );

        $policy = app(BusinessServiceAccessPolicy::class);

        $orderDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $this->assertFalse($orderDecision['allowed']);
        $this->assertSame('OPERATIONAL_HOLD', $orderDecision['reason_code']);

        $aiDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);
        $this->assertFalse($aiDecision['allowed']);
        $this->assertSame('OPERATIONAL_HOLD', $aiDecision['reason_code']);
    }

    private function monthlyBusiness(string $suffix, array $attributes = []): Business
    {
        $business = Business::create(array_merge([
            'name' => 'Monthly Recovery '.$suffix,
            'slug' => 'monthly-recovery-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'UTC',
            'is_active' => true,
            'approval_status' => 'approved',
        ], $attributes));

        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Monthly fixture'
        );

        $plan = Plan::create([
            'id' => 'plan-'.uniqid(),
            'name' => 'Monthly Plan',
            'slug' => 'plan-'.uniqid(),
            'price_monthly' => 0,
            'price_yearly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
        ]);

        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 1000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => []],
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Fixture'
        );

        app(BusinessSubscriptionService::class)->startTrial(
            $business->id,
            $version->id,
            CarbonImmutable::parse('2026-01-01 UTC')
        );

        return $business;
    }

    private function owner(Business $business): User
    {
        $owner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        return $owner;
    }

    private function receivingAccount(): void
    {
        if (! CommercialReceivingAccount::query()->where('method', 'bank_transfer')->exists()) {
            CommercialReceivingAccount::create([
                'method' => 'bank_transfer',
                'label' => 'Bank',
                'provider_name' => 'Test Bank',
                'account_title' => 'OrderPilot',
                'account_number' => '123456',
                'is_active' => true,
                'display_order' => 1,
            ]);
        }
    }
}
