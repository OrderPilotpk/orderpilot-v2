<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentProof;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionBillingApiFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_catalog_uses_only_current_public_active_financial_versions(): void
    {
        $current = $this->version('public-current', 1200, isPublic: true, isActive: true, effectiveFrom: '2026-01-01', legacyPrice: 999999);
        $this->version('future', 2200, isPublic: true, isActive: true, effectiveFrom: '2027-01-01');
        $historical = $this->version('historical', 3200, isPublic: true, isActive: true, effectiveFrom: '2025-01-01', effectiveUntil: '2026-01-01');
        $this->version('internal', 4200, isPublic: false, isActive: true, effectiveFrom: '2026-01-01');
        $this->version('inactive', 5200, isPublic: true, isActive: false, effectiveFrom: '2026-01-01');

        CarbonImmutable::setTestNow('2026-10-08 12:00:00 UTC');
        try {
            $response = $this->getJson('/api/v1/subscription-billing/plans')->assertOk();
        } finally {
            CarbonImmutable::setTestNow();
        }

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.version_id', $current->id)
            ->assertJsonPath('data.0.price_minor', 1200)
            ->assertJsonMissingPath('data.0.reason')
            ->assertJsonMissingPath('data.0.created_by');

        $admin = User::factory()->create(['is_superadmin' => true]);
        $adminCatalog = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/plans')->assertOk()->json('data');
        $this->assertCount(5, $adminCatalog);
        $this->assertContains($historical->id, collect($adminCatalog)->pluck('version_id')->all());
    }

    public function test_monthly_overview_returns_canonical_contract_subscription_and_financial_snapshot(): void
    {
        [$business, $subscription, $invoice, $version] = $this->monthly('overview');
        $owner = $this->member($business, 'owner');

        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview')
            ->assertOk()
            ->assertJsonPath('data.billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION)
            ->assertJsonPath('data.subscription.id', $subscription->id)
            ->assertJsonPath('data.subscription.plan.version_id', $version->id)
            ->assertJsonPath('data.subscription.plan.price_minor', 1000)
            ->assertJsonPath('data.outstanding_minor', $invoice->outstanding_minor)
            ->assertJsonPath('data.payment_submission.eligible', true);
    }

    public function test_ppo_and_contractless_overviews_do_not_fabricate_monthly_subscriptions(): void
    {
        $ppo = $this->business('ppo');
        app(BillingContractService::class)->create($ppo->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-01-01 UTC'), 'PPO fixture');
        $contractless = $this->business('contractless');

        foreach ([[$ppo, BusinessBillingContract::MODEL_PAY_PER_ORDER], [$contractless, 'unclassified']] as [$business, $model]) {
            $owner = $this->member($business, 'owner');
            $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
                ->getJson('/api/v1/subscription-billing/overview')
                ->assertOk()
                ->assertJsonPath('data.billing_model', $model)
                ->assertJsonPath('data.subscription', null)
                ->assertJsonPath('data.payment_submission.eligible', false);
        }
    }

    public function test_tenant_invoice_list_detail_filters_paginates_and_preserves_snapshots(): void
    {
        [$business, , $invoice] = $this->monthly('invoices');
        $manager = $this->member($business, 'manager');

        $this->actingAs($manager, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices?collection_status=unpaid&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $invoice->id)
            ->assertJsonPath('data.0.final_payable_minor', $invoice->final_payable_minor)
            ->assertJsonPath('data.0.plan_snapshot.price_minor', 1000)
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($manager, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices/'.$invoice->id)
            ->assertOk()
            ->assertJsonPath('data.outstanding_minor', $invoice->outstanding_minor)
            ->assertJsonStructure(['data' => ['period_start', 'period_end', 'due_at', 'invoice_status', 'collection_status', 'receiving_accounts_snapshot']]);

        $this->actingAs($manager, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices?collection_status=paid')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_cross_tenant_invoice_idor_is_denied(): void
    {
        [$one] = $this->monthly('idor-one');
        [$two, , $otherInvoice] = $this->monthly('idor-two');
        $owner = $this->member($one, 'owner');

        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $one->id)
            ->getJson('/api/v1/subscription-billing/invoices/'.$otherInvoice->id)
            ->assertNotFound();
        $this->assertNotSame($one->id, $two->id);
    }

    public function test_owner_and_manager_can_read_finance_but_operator_cannot(): void
    {
        [$business] = $this->monthly('roles');
        foreach (['owner', 'manager'] as $role) {
            $user = $this->member($business, $role);
            $this->actingAs($user, 'sanctum')->withHeader('X-Business-Id', $business->id)
                ->getJson('/api/v1/subscription-billing/invoices')->assertOk();
        }
        $operator = $this->member($business, 'operator');
        $this->actingAs($operator, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices')->assertForbidden();
    }

    public function test_suspended_owner_retains_billing_recovery_reads(): void
    {
        [$business, $subscription] = $this->monthly('suspended');
        $subscription->update(['status' => 'suspended']);
        $owner = $this->member($business, 'owner');
        $this->receivingAccount();

        foreach (['overview', 'invoices', 'payments', 'receiving-accounts'] as $path) {
            $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
                ->getJson('/api/v1/subscription-billing/'.$path)->assertOk();
        }
    }

    public function test_superadmin_overview_and_subscription_filters_are_grounded_in_monthly_records(): void
    {
        [$activeBusiness] = $this->monthly('admin-active', 'active');
        [$suspendedBusiness] = $this->monthly('admin-suspended', 'suspended');
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/overview')
            ->assertOk()
            ->assertJsonPath('data.effective_monthly_businesses', 2)
            ->assertJsonPath('data.subscriptions_by_status.active', 1)
            ->assertJsonPath('data.subscriptions_by_status.suspended', 1)
            ->assertJsonPath('data.suspended_subscriptions', 1)
            ->assertJsonPath('data.unpaid_invoices', 2);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/businesses?status=suspended&search=admin-suspended')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.business.id', $suspendedBusiness->id);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/businesses/'.$activeBusiness->id)
            ->assertOk()->assertJsonPath('data.billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION);
    }

    public function test_superadmin_payment_queue_defaults_to_pending_and_supports_filters(): void
    {
        [$one] = $this->monthly('queue-one');
        [$two] = $this->monthly('queue-two');
        $pending = $this->payment($one, SubscriptionPayment::STATUS_PENDING, 'QUEUE-ONE');
        $this->payment($two, SubscriptionPayment::STATUS_VERIFIED, 'QUEUE-TWO');
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/payments')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $pending->id);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/payments?status=verified&business_id='.$two->id)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.external_reference', 'QUEUE-TWO');
    }

    public function test_read_apis_do_not_leak_proof_storage_or_private_account_metadata(): void
    {
        [$business] = $this->monthly('no-leaks');
        $owner = $this->member($business, 'owner');
        $payment = $this->payment($business, SubscriptionPayment::STATUS_PENDING, 'PRIVATE');
        SubscriptionPaymentProof::create(['subscription_payment_id' => $payment->id, 'business_id' => $business->id, 'storage_disk' => 'local', 'file_path' => 'private/secret.pdf', 'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'file_size_bytes' => 10, 'sha256' => hash('sha256', 'proof'), 'uploaded_at' => now(), 'uploaded_by_type' => 'user', 'uploaded_by_id' => $owner->id]);
        $this->receivingAccount();

        $paymentPayload = $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/payments/'.$payment->id)->assertOk()->getContent();
        $accountsPayload = $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/receiving-accounts')->assertOk()->getContent();

        $this->assertStringNotContainsString('private/secret.pdf', $paymentPayload);
        $this->assertStringNotContainsString('storage_disk', $paymentPayload);
        $this->assertStringNotContainsString('sha256', $paymentPayload);
        $this->assertStringNotContainsString('is_active', $accountsPayload);
        $this->assertStringNotContainsString('created_at', $accountsPayload);
    }

    private function monthly(string $suffix, string $status = 'trialing'): array
    {
        $business = $this->business($suffix);
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly API fixture');
        $version = $this->version($suffix, 1000, effectiveFrom: '2026-01-01');
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-01 UTC'));
        if ($status !== 'trialing') $subscription->update(['status' => $status]);

        return [$business, $subscription->fresh(), SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole(), $version];
    }

    private function version(string $suffix, int $price, bool $isPublic = true, bool $isActive = true, string $effectiveFrom = '2026-01-01', ?string $effectiveUntil = null, int $legacyPrice = 0): SubscriptionPlanVersion
    {
        $plan = Plan::create(['id' => 'api-plan-'.uniqid(), 'name' => 'API '.$suffix, 'slug' => 'api-'.$suffix.'-'.uniqid(), 'description' => 'Public description', 'price_monthly' => $legacyPrice, 'price_yearly' => 0, 'currency' => 'PKR', 'max_staff_users' => 99, 'features' => ['legacy' => true], 'is_public' => $isPublic, 'is_active' => $isActive]);

        return app(SubscriptionPlanVersionService::class)->create($plan->id, ['price_minor' => $price, 'currency' => 'PKR', 'staff_limit' => 3, 'features_snapshot' => ['ai_bot' => true]], CarbonImmutable::parse($effectiveFrom.' UTC'), 'API fixture', $effectiveUntil ? CarbonImmutable::parse($effectiveUntil.' UTC') : null);
    }

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'API '.$suffix, 'slug' => 'api-business-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function payment(Business $business, string $status, string $reference): SubscriptionPayment
    {
        return SubscriptionPayment::create(['business_id' => $business->id, 'amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => $reference, 'status' => $status, 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => User::factory()->create()->id, 'idempotency_key' => uniqid('api-payment-', true)]);
    }

    private function receivingAccount(): void
    {
        if (! CommercialReceivingAccount::query()->where('method', 'bank_transfer')->exists()) {
            CommercialReceivingAccount::create(['method' => 'bank_transfer', 'label' => 'Bank', 'provider_name' => 'Test Bank', 'account_title' => 'OrderPilot', 'account_number' => '123456', 'is_active' => true, 'display_order' => 1]);
        }
    }
}
