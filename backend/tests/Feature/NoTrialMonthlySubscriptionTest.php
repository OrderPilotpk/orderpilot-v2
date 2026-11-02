<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\SubscriptionBilling\BusinessStaffSeatService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\CalendarBillingAnchor;
use App\Domain\SubscriptionBilling\MonthlyBillingStatusDto;
use App\Domain\SubscriptionBilling\MonthlySubscriptionAccessDeniedException;
use App\Domain\SubscriptionBilling\NoTrialSubscriptionInitializer;
use App\Domain\SubscriptionBilling\SubscriptionAuditService;
use App\Domain\SubscriptionBilling\SubscriptionBillingReadService;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\OrderBillingEntry;
use App\Models\Plan;
use App\Models\RestaurantOrder;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentProof;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class NoTrialMonthlySubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_no_second_14_day_trial_granted(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $initializer = app(NoTrialSubscriptionInitializer::class);
        $sub = $initializer->initialize($business->id, $version->id, $effectiveAt, $admin->id);

        $this->assertNull($sub->trial_started_at);
        $this->assertNull($sub->trial_ends_at);
        $this->assertSame(BusinessSubscription::STATUS_AWAITING_PAYMENT, $sub->status);
        $this->assertSame('current', $sub->current_guard);
        $this->assertSame($effectiveAt->toIso8601String(), $sub->current_period_start->toIso8601String());

        // Billing anchor in Asia/Karachi (UTC+5): 10:00 UTC is 15:00 local, day is 1.
        $this->assertSame(1, (int) $sub->billing_anchor_day);

        // Period end must be next month boundary (2026-04-01 10:00:00 UTC), NOT a 14-day trial!
        $this->assertSame('2026-04-01T10:00:00+00:00', $sub->current_period_end->toIso8601String());
        $this->assertGreaterThan(25, $sub->current_period_start->diffInDays($sub->current_period_end));
    }

    public function test_valid_plan_version_and_effective_date_enforced(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();

        $plan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Future Only Plan',
            'slug' => 'future-'.Str::random(8),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
            'is_public' => true,
            'is_active' => true,
        ]);
        $futureVersion = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 600000, 'currency' => 'PKR', 'staff_limit' => 15, 'features_snapshot' => []],
            CarbonImmutable::parse('2026-06-01 00:00:00 UTC'),
            'Future Plan Version'
        );

        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');
        $initializer = app(NoTrialSubscriptionInitializer::class);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $initializer->initialize($business->id, $futureVersion->id, $effectiveAt, $admin->id);
    }

    public function test_incorrect_or_absent_monthly_contract_rejected(): void
    {
        $business = Business::create([
            'name' => 'PPO Business',
            'slug' => 'ppo-'.Str::random(8),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO'
        );

        $plan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Standard',
            'slug' => 'standard-'.Str::random(8),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 500000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => []],
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Standard v1'
        );

        $admin = User::factory()->create(['is_superadmin' => true]);
        $initializer = app(NoTrialSubscriptionInitializer::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('SUBSCRIPTION_MONTHLY_CONTRACT_REQUIRED');
        $initializer->initialize($business->id, $version->id, CarbonImmutable::parse('2026-03-01 UTC'), $admin->id);
    }

    public function test_monthly_contract_must_cover_entire_initial_period(): void
    {
        $business = Business::create([
            'name' => 'Short Contract Business',
            'slug' => 'short-'.Str::random(8),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        // Contract ends March 15, while initial period would need until April 1
        BusinessBillingContract::create([
            'business_id' => $business->id,
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'effective_from' => CarbonImmutable::parse('2026-03-01 00:00:00 UTC'),
            'effective_until' => CarbonImmutable::parse('2026-03-15 00:00:00 UTC'),
            'contract_status' => 'active',
            'reason' => 'Short test contract',
        ]);

        $plan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Standard Short',
            'slug' => 'standard-short-'.Str::random(8),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 500000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => []],
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Standard v1'
        );

        $admin = User::factory()->create(['is_superadmin' => true]);
        $initializer = app(NoTrialSubscriptionInitializer::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('SUBSCRIPTION_INVOICE_MONTHLY_CONTRACT_REQUIRED');
        $initializer->initialize($business->id, $version->id, CarbonImmutable::parse('2026-03-01 10:00:00 UTC'), $admin->id);
    }

    public function test_first_invoice_created_once_with_immutable_snapshot(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $sub = app(BusinessSubscriptionService::class)->initializeNoTrial($business->id, $version->id, $effectiveAt, $admin->id);

        $invoices = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->get();
        $this->assertCount(1, $invoices);

        $invoice = $invoices->first();
        $this->assertSame('finalized', $invoice->invoice_status);
        $this->assertSame('unpaid', $invoice->collection_status);
        $this->assertSame(500000, (int) $invoice->amount_minor);
        $this->assertSame(500000, (int) $invoice->final_payable_minor);
        $this->assertSame(500000, (int) $invoice->outstanding_minor);
        $this->assertSame(0, (int) $invoice->settled_minor);
        $this->assertSame($effectiveAt->toIso8601String(), $invoice->issued_at->toIso8601String());
        $this->assertSame($effectiveAt->toIso8601String(), $invoice->due_at->toIso8601String());
        $this->assertSame($sub->current_period_start->toIso8601String(), $invoice->period_start->toIso8601String());
        $this->assertSame($sub->current_period_end->toIso8601String(), $invoice->period_end->toIso8601String());

        $snapshot = $invoice->plan_snapshot;
        $this->assertSame($version->plan_id, $snapshot['plan_id']);
        $this->assertSame($version->version, $snapshot['version']);
        $this->assertSame(500000, (int) $snapshot['price_minor']);
        $this->assertSame('PKR', $snapshot['currency']);
        $this->assertSame('full_calendar_month', $snapshot['proration']['policy']);
    }

    public function test_duplicate_initializer_requests_are_idempotent(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $sub1 = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);
        $sub2 = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);

        $this->assertSame($sub1->id, $sub2->id);
        $this->assertSame(1, BusinessSubscription::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub1->id)->count());
    }

    public function test_conflicting_current_subscription_blocks_initialization(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        // Existing trialing subscription
        app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-02-01 UTC'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('SUBSCRIPTION_CURRENT_EXISTS');
        app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);
    }

    public function test_unpaid_initial_invoice_restricts_operational_access(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);

        CarbonImmutable::setTestNow('2026-03-05 12:00:00 UTC');
        $policy = app(BusinessServiceAccessPolicy::class);

        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);

        $aiDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);
        $this->assertFalse($aiDecision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $aiDecision['reason_code']);

        $this->expectException(MonthlySubscriptionAccessDeniedException::class);
        $policy->assertAllowed($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
    }

    public function test_zero_price_invoice_does_not_count_as_verified_paid_coverage(): void
    {
        [$business, , $admin] = $this->setupMonthlyFixture();
        $freePlan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Zero Price Coverage Test',
            'slug' => 'zero-'.Str::random(8),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => ['online_ordering'],
            'is_public' => true,
            'is_active' => true,
        ]);
        $freeVersion = app(SubscriptionPlanVersionService::class)->create(
            $freePlan->id,
            ['price_minor' => 0, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => ['online_ordering']],
            CarbonImmutable::parse('2026-02-01 UTC'),
            'Zero price coverage regression'
        );
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');
        $subscription = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $freeVersion->id, $effectiveAt, $admin->id);
        CarbonImmutable::setTestNow('2026-03-02 10:00:00 UTC');

        $invoice = SubscriptionInvoice::where('subscription_id', $subscription->id)->sole();
        $this->assertSame(0, (int) $invoice->final_payable_minor);
        $this->assertSame(0, (int) $invoice->settled_minor);
        $this->assertSame(BusinessSubscription::STATUS_AWAITING_PAYMENT, app(SubscriptionLifecycleService::class)->evaluate($subscription->id, CarbonImmutable::now(), $admin->id)->status);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER)['allowed']);
    }

    public function test_pending_receipt_restricts_operational_access(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        // Submit pending payment
        CommercialReceivingAccount::create([
            'method' => 'bank_transfer',
            'label' => 'Bank',
            'provider_name' => 'Test Bank',
            'account_title' => 'OrderPilot',
            'account_number' => '123456',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $payment = app(SubscriptionPaymentService::class)->submit(
            $business->id,
            [
                'amount_minor' => (int) $invoice->final_payable_minor,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'PROOF-1234',
                'idempotency_key' => (string) Str::uuid(),
            ],
            $admin->id
        );

        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $payment->id,
            'business_id' => $business->id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/'.$payment->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $payment->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => $admin->id,
        ]);

        CarbonImmutable::setTestNow('2026-03-05 12:00:00 UTC');
        $policy = app(BusinessServiceAccessPolicy::class);
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);

        // Check Owner billing DTO shows awaiting verification
        $statusDto = app(SubscriptionBillingReadService::class)->resolveBillingStatus($business, CarbonImmutable::now());
        $this->assertSame(MonthlyBillingStatusDto::STATE_AWAITING_VERIFICATION, $statusDto->state);
        $this->assertTrue($statusDto->isRestricted);
    }

    public function test_verified_full_payment_enables_valid_paid_access(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        CommercialReceivingAccount::create([
            'method' => 'bank_transfer',
            'label' => 'Bank',
            'provider_name' => 'Test Bank',
            'account_title' => 'OrderPilot',
            'account_number' => '123456',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $payment = app(SubscriptionPaymentService::class)->submit(
            $business->id,
            [
                'amount_minor' => (int) $invoice->final_payable_minor,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'FULL-PAY',
                'idempotency_key' => (string) Str::uuid(),
            ],
            $admin->id
        );

        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $payment->id,
            'business_id' => $business->id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/'.$payment->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $payment->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => $admin->id,
        ]);

        app(SubscriptionPaymentService::class)->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => (int) $invoice->final_payable_minor]], $admin->id);

        CarbonImmutable::setTestNow('2026-03-05 12:00:00 UTC');
        $updatedSub = app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now(), $admin->id);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $updatedSub->status);

        $policy = app(BusinessServiceAccessPolicy::class);
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $this->assertTrue($decision['allowed']);
        $this->assertNull($decision['reason_code']);

        $staffLimit = app(BusinessStaffSeatService::class)->getStaffLimit($business);
        $this->assertSame(5, $staffLimit);

        $this->assertTrue($business->hasFeature('online_ordering'));

        $statusDto = app(SubscriptionBillingReadService::class)->resolveBillingStatus($business, CarbonImmutable::now());
        $this->assertSame(MonthlyBillingStatusDto::STATE_PAID, $statusDto->state);
        $this->assertFalse($statusDto->isRestricted);
        $this->assertSame(0, $statusDto->outstandingMinor);
        $this->assertSame($invoice->period_end->toIso8601String(), $statusDto->paidThroughAt);
    }

    public function test_partial_payment_does_not_enable_full_paid_access(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        CommercialReceivingAccount::create([
            'method' => 'bank_transfer',
            'label' => 'Bank',
            'provider_name' => 'Test Bank',
            'account_title' => 'OrderPilot',
            'account_number' => '123456',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $halfAmount = intdiv((int) $invoice->final_payable_minor, 2);
        $payment = app(SubscriptionPaymentService::class)->submit(
            $business->id,
            [
                'amount_minor' => $halfAmount,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'PARTIAL-PAY',
                'idempotency_key' => (string) Str::uuid(),
            ],
            $admin->id
        );

        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $payment->id,
            'business_id' => $business->id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/'.$payment->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $payment->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => $admin->id,
        ]);

        app(SubscriptionPaymentService::class)->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => $halfAmount]], $admin->id);

        CarbonImmutable::setTestNow('2026-03-05 12:00:00 UTC');
        app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now(), $admin->id);

        $policy = app(BusinessServiceAccessPolicy::class);
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);

        $staffLimit = app(BusinessStaffSeatService::class)->getStaffLimit($business);
        $this->assertSame(0, $staffLimit);

        $this->assertFalse($business->hasFeature('online_ordering'));
    }

    public function test_payment_reversal_removes_paid_authorization(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        CommercialReceivingAccount::create([
            'method' => 'bank_transfer',
            'label' => 'Bank',
            'provider_name' => 'Test Bank',
            'account_title' => 'OrderPilot',
            'account_number' => '123456',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $payment = app(SubscriptionPaymentService::class)->submit(
            $business->id,
            [
                'amount_minor' => (int) $invoice->final_payable_minor,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'REVERSIBLE-PAY',
                'idempotency_key' => (string) Str::uuid(),
            ],
            $admin->id
        );

        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $payment->id,
            'business_id' => $business->id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/'.$payment->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $payment->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => $admin->id,
        ]);

        app(SubscriptionPaymentService::class)->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => (int) $invoice->final_payable_minor]], $admin->id);
        CarbonImmutable::setTestNow('2026-03-02 12:00:00 UTC');
        app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now(), $admin->id);

        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER)['allowed']);

        // Reverse the payment
        app(SubscriptionPaymentService::class)->reverse($payment->id, 'Bounced cheque', $admin->id);

        // Access must immediately be denied
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);

        // Lifecycle moves active subscription to grace
        $updatedSub = app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now(), $admin->id);
        $this->assertSame(BusinessSubscription::STATUS_GRACE_PERIOD, $updatedSub->status);
    }

    public function test_no_trial_lifecycle_advancement_and_renewal(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        CommercialReceivingAccount::create([
            'method' => 'bank_transfer',
            'label' => 'Bank',
            'provider_name' => 'Test Bank',
            'account_title' => 'OrderPilot',
            'account_number' => '123456',
            'is_active' => true,
            'display_order' => 1,
        ]);

        // Settle initial invoice
        $payment1 = app(SubscriptionPaymentService::class)->submit(
            $business->id,
            [
                'amount_minor' => (int) $invoice->final_payable_minor,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'PAY-INIT',
                'idempotency_key' => (string) Str::uuid(),
            ],
            $admin->id
        );
        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $payment1->id,
            'business_id' => $business->id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/'.$payment1->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $payment1->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => $admin->id,
        ]);
        app(SubscriptionPaymentService::class)->verify($payment1->id, [['invoice_id' => $invoice->id, 'amount_minor' => (int) $invoice->final_payable_minor]], $admin->id);
        CarbonImmutable::setTestNow('2026-03-02 10:00:00 UTC');
        app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now(), $admin->id);
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $sub->fresh()->status);

        // Near boundary, issue renewal invoice
        $boundary = CarbonImmutable::instance($sub->current_period_end);
        CarbonImmutable::setTestNow($boundary->subDays(2));
        $end = app(CalendarBillingAnchor::class)->nextBoundary($boundary, (int) $sub->billing_anchor_day, $business->timezone);
        $renewal = app(SubscriptionInvoiceService::class)->issueRenewal($sub->fresh(), CarbonImmutable::now(), $end);

        // Settle renewal invoice
        $payment2 = app(SubscriptionPaymentService::class)->submit(
            $business->id,
            [
                'amount_minor' => (int) $renewal->final_payable_minor,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'PAY-RENEWAL',
                'idempotency_key' => (string) Str::uuid(),
            ],
            $admin->id
        );
        SubscriptionPaymentProof::create([
            'subscription_payment_id' => $payment2->id,
            'business_id' => $business->id,
            'storage_disk' => 'local',
            'file_path' => 'private/test/'.$payment2->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $payment2->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => $admin->id,
        ]);
        app(SubscriptionPaymentService::class)->verify($payment2->id, [['invoice_id' => $renewal->id, 'amount_minor' => (int) $renewal->final_payable_minor]], $admin->id);

        // Advance to boundary
        CarbonImmutable::setTestNow($boundary->addSecond());
        app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now(), $admin->id);

        $freshSub = $sub->fresh();
        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $freshSub->status);
        $this->assertSame($renewal->period_start->toIso8601String(), $freshSub->current_period_start->toIso8601String());
        $this->assertSame($renewal->period_end->toIso8601String(), $freshSub->current_period_end->toIso8601String());
    }

    public function test_owner_billing_status_dto_never_shows_fake_trial(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);

        CarbonImmutable::setTestNow($effectiveAt->addHour());
        $statusDto = app(SubscriptionBillingReadService::class)->resolveBillingStatus($business, CarbonImmutable::now());

        $this->assertNotSame(MonthlyBillingStatusDto::STATE_FREE_TRIAL, $statusDto->state);
        $this->assertStringNotContainsString('Free trial', $statusDto->stateLabel);
        $this->assertSame(MonthlyBillingStatusDto::STATE_RESTRICTED, $statusDto->state);
        $this->assertNull($statusDto->trialEndsAt);
        $this->assertNull($statusDto->paidThroughAt);
        $this->assertTrue($statusDto->isRestricted);
        $this->assertSame(500000, $statusDto->outstandingMinor);
        $this->assertSame(500000, $statusDto->dueTodayMinor);
    }

    public function test_existing_genuine_trials_remain_unchanged(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $startedAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $trialSub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $startedAt, $admin->id);

        $this->assertNotNull($trialSub->trial_started_at);
        $this->assertNotNull($trialSub->trial_ends_at);
        $this->assertSame(BusinessSubscription::STATUS_TRIALING, $trialSub->status);
        $this->assertSame('2026-03-15T10:00:00+00:00', $trialSub->trial_ends_at->toIso8601String());

        // During genuine trial, access is allowed
        CarbonImmutable::setTestNow($startedAt->addDays(2));
        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER)['allowed']);

        $statusDto = app(SubscriptionBillingReadService::class)->resolveBillingStatus($business, CarbonImmutable::now());
        $this->assertSame(MonthlyBillingStatusDto::STATE_UPCOMING, $statusDto->state);
        $this->assertNotNull($statusDto->trialEndsAt);
    }

    public function test_ppo_debt_and_statement_history_remain_untouched(): void
    {
        $business = Business::create([
            'name' => 'Historical PPO Business',
            'slug' => 'ppo-hist-'.Str::random(8),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        // Historical PPO contract
        BusinessBillingContract::create([
            'business_id' => $business->id,
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'effective_from' => CarbonImmutable::parse('2026-01-01 00:00:00 UTC'),
            'effective_until' => CarbonImmutable::parse('2026-03-01 00:00:00 UTC'),
            'contract_status' => 'completed',
            'reason' => 'Historical PPO period',
        ]);
        // Current Monthly contract
        BusinessBillingContract::create([
            'business_id' => $business->id,
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'effective_from' => CarbonImmutable::parse('2026-03-01 00:00:00 UTC'),
            'effective_until' => null,
            'contract_status' => 'active',
            'reason' => 'Monthly contract',
        ]);

        // Create historical PPO statement
        $ppoStatement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-HIST-PPO',
            'period_start' => CarbonImmutable::parse('2026-01-01 00:00:00 UTC'),
            'period_end' => CarbonImmutable::parse('2026-02-01 00:00:00 UTC'),
            'currency' => 'PKR',
            'statement_status' => 'finalized',
            'gross_orders_count' => 10,
            'eligible_orders_count' => 10,
            'eligible_sales_minor' => 1000000,
            'gross_fee_minor' => 50000,
            'adjustment_minor' => 0,
            'final_payable_minor' => 50000,
            'settled_minor' => 20000,
            'outstanding_minor' => 30000,
            'collection_status' => 'partial',
            'finalized_at' => CarbonImmutable::parse('2026-02-01 01:00:00 UTC'),
            'due_at' => CarbonImmutable::parse('2026-02-08 00:00:00 UTC'),
        ]);

        $plan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Monthly Plan',
            'slug' => 'monthly-'.Str::random(8),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 500000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => []],
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Monthly v1'
        );

        $admin = User::factory()->create(['is_superadmin' => true]);
        $effectiveAt = CarbonImmutable::parse('2026-03-01 00:00:00 UTC');

        app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);

        // Verify historical PPO statement remains 100% untouched
        $freshPpo = $ppoStatement->fresh();
        $this->assertSame(30000, (int) $freshPpo->outstanding_minor);
        $this->assertSame(50000, (int) $freshPpo->final_payable_minor);
        $this->assertSame(20000, (int) $freshPpo->settled_minor);
        $this->assertSame('finalized', $freshPpo->statement_status);
        $this->assertSame('partial', $freshPpo->collection_status);
    }

    public function test_cross_tenant_isolation(): void
    {
        [$businessA, $versionA, $admin] = $this->setupMonthlyFixture();
        [$businessB, $versionB] = $this->setupMonthlyFixture();

        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');
        $subA = app(NoTrialSubscriptionInitializer::class)->initialize($businessA->id, $versionA->id, $effectiveAt, $admin->id);
        $subB = app(NoTrialSubscriptionInitializer::class)->initialize($businessB->id, $versionB->id, $effectiveAt, $admin->id);

        $this->assertNotSame($subA->id, $subB->id);
        $this->assertSame($businessA->id, $subA->business_id);
        $this->assertSame($businessB->id, $subB->business_id);

        $invoiceA = SubscriptionInvoice::query()->where('subscription_id', $subA->id)->sole();
        $invoiceB = SubscriptionInvoice::query()->where('subscription_id', $subB->id)->sole();

        $this->assertNotSame($invoiceA->id, $invoiceB->id);
        $this->assertSame($businessA->id, $invoiceA->business_id);
        $this->assertSame($businessB->id, $invoiceB->business_id);
    }

    public function test_audit_records_are_persisted(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);

        $events = SubscriptionAuditRecord::query()
            ->where('business_id', $business->id)
            ->where('business_subscription_id', $sub->id)
            ->pluck('event_type')
            ->all();

        $this->assertContains('subscription_created', $events);
        $this->assertContains('subscription_no_trial_initialized', $events);
        $this->assertContains('subscription_invoice_issued', $events);
    }

    public function test_month_end_and_timezone_boundaries(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        // Set business timezone to Asia/Karachi (UTC+5)
        $business->update(['timezone' => 'Asia/Karachi']);

        // Jan 31 2026 19:30:00 UTC is Feb 1 2026 00:30:00 in Asia/Karachi
        $effectiveAt = CarbonImmutable::parse('2026-01-31 19:30:00 UTC');
        $sub = app(NoTrialSubscriptionInitializer::class)->initialize($business->id, $version->id, $effectiveAt, $admin->id);

        // In Asia/Karachi, 2026-01-31 19:30 UTC is Feb 1, 00:30 PKT. Anchor day is 1.
        $this->assertSame(1, (int) $sub->billing_anchor_day);

        // Next boundary for day 1 after Feb 1 is March 1 at 00:30 PKT -> Feb 28 19:30 UTC.
        $this->assertSame('2026-02-28T19:30:00+00:00', $sub->current_period_end->toIso8601String());
    }

    public function test_policy_v1_and_v2_compatibility(): void
    {
        [$business, $version, $admin] = $this->setupMonthlyFixture();
        $effectiveAt = CarbonImmutable::parse('2026-03-01 10:00:00 UTC');

        $initializer = app(NoTrialSubscriptionInitializer::class);
        $sub = $initializer->initialize(
            $business->id,
            $version->id,
            $effectiveAt,
            $admin->id,
            BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR
        );

        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();
        $this->assertSame(500000, (int) $invoice->final_payable_minor);
        $this->assertSame(BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR, $invoice->plan_snapshot['policy_version']);
    }

    /** @return array{0:Business,1:SubscriptionPlanVersion,2:User} */
    private function setupMonthlyFixture(): array
    {
        $business = Business::create([
            'name' => 'Monthly Test Business',
            'slug' => 'monthly-'.Str::random(8),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Monthly'
        );

        $plan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Standard Plan',
            'slug' => 'std-'.Str::random(8),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => ['online_ordering', 'pos_terminal'],
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 500000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => ['online_ordering', 'pos_terminal']],
            CarbonImmutable::parse('2026-01-01 UTC'),
            'v1',
            null
        );

        $admin = User::factory()->create(['is_superadmin' => true]);

        return [$business, $version, $admin];
    }
}
