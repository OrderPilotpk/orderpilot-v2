<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\MonthlySubscriptionAccessDeniedException;
use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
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
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_trial_transitions_to_active_only_after_verified_full_payment(): void
    {
        $business = $this->monthlyBusiness('trial-paid');
        $sub = $this->subscription($business);
        $invoice = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $invoice, $invoice->outstanding_minor);

        $result = $this->lifecycle()->evaluate($sub->id, $sub->trial_ends_at);

        $this->assertSame('active', $result->status);
        $this->assertDatabaseHas('subscription_audit_records', ['business_subscription_id' => $sub->id, 'event_type' => 'subscription_activated']);
    }

    public function test_pending_claim_with_or_without_proof_cannot_grant_access_or_prevent_suspension_after_grace(): void
    {
        $business = $this->monthlyBusiness('pending-protection');
        $sub = $this->subscription($business);
        $invoice = $this->invoice($sub->id);
        $this->receivingAccount();
        $grace = $this->lifecycle()->evaluate($sub->id, $sub->trial_ends_at);
        $this->assertSame('grace_period', $grace->status);
        $this->assertSame($sub->trial_ends_at->copy()->addDays(3)->toIso8601String(), $grace->grace_ends_at->toIso8601String());

        // Grace period does not grant operational access
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay()))['allowed']);

        CarbonImmutable::setTestNow($sub->trial_ends_at->copy()->addDay());
        try {
            $pending = $this->payments()->submit($business->id, $this->paymentAttributes($invoice->outstanding_minor), $this->actor());
        } finally {
            CarbonImmutable::setTestNow();
        }
        $suspended = $this->lifecycle()->evaluate($sub->id, $grace->grace_ends_at);
        $this->assertSame('suspended', $suspended->status);
        $this->assertTrue($business->fresh()->is_active);
        $this->assertDatabaseHas('subscription_audit_records', ['business_subscription_id' => $sub->id, 'event_type' => 'subscription_suspended']);

        // Even with uploaded receipt proof, pending payment cannot grant access or prevent suspension after grace
        $sub->update(['status' => 'grace_period']);
        $this->proof($business, $pending);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay()))['allowed']);
        $protected = $this->lifecycle()->evaluate($sub->id, $grace->grace_ends_at);
        $this->assertSame('suspended', $protected->status);
    }

    public function test_partial_or_reversed_payment_does_not_reactivate_and_full_verified_payment_does(): void
    {
        $business = $this->monthlyBusiness('recovery');
        $sub = $this->subscription($business);
        $invoice = $this->invoice($sub->id);
        $this->receivingAccount();
        $grace = $this->lifecycle()->evaluate($sub->id, $sub->trial_ends_at);
        $suspended = $this->lifecycle()->evaluate($sub->id, $grace->grace_ends_at);
        $this->assertSame('suspended', $suspended->status);

        $partial = $this->verify($business, $invoice, 100);
        $this->assertSame('suspended', $this->lifecycle()->evaluate($sub->id, $grace->grace_ends_at)->status);
        $this->payments()->reverse($partial->id, 'Reversed proof', $this->actor());
        $this->assertSame('suspended', $this->lifecycle()->evaluate($sub->id, $grace->grace_ends_at)->status);
        $this->verify($business, $invoice->fresh(), $invoice->fresh()->outstanding_minor);
        $this->assertSame('active', $this->lifecycle()->evaluate($sub->id, $grace->grace_ends_at)->status);
    }

    public function test_receipt_backed_initial_payment_verified_after_period_end_requires_paid_renewal_coverage(): void
    {
        $business = $this->monthlyBusiness('late-initial-verification');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $grace = $this->lifecycle()->evaluate($sub->id, $sub->trial_ends_at);

        CarbonImmutable::setTestNow($sub->trial_ends_at->copy()->addDay());
        try {
            $pending = $this->payments()->submit($business->id, $this->paymentAttributes($initial->outstanding_minor), $this->actor());
            $this->proof($business, $pending);
        } finally {
            CarbonImmutable::setTestNow();
        }
        $this->assertSame('suspended', $this->lifecycle()->evaluate($sub->id, $grace->grace_ends_at)->status);

        $late = $sub->current_period_end->copy()->addDay();
        CarbonImmutable::setTestNow($late);
        try {
            $this->payments()->verify($pending->id, [['invoice_id' => $initial->id, 'amount_minor' => $initial->outstanding_minor]], $this->actor());
            $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($late))['allowed']);

            $renewal = app(\App\Domain\SubscriptionBilling\SubscriptionInvoiceService::class)->issueRenewal($sub, $late, $sub->current_period_end->copy()->addMonth());
            $this->assertSame('suspended', $this->lifecycle()->evaluate($sub->id, $late)->status);
            $this->verify($business, $renewal, $renewal->outstanding_minor);

            $reactivated = $this->lifecycle()->evaluate($sub->id, $late);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame('active', $reactivated->status);
        $this->assertSame($renewal->period_start->toIso8601String(), $reactivated->current_period_start->toIso8601String());
        $this->assertSame($renewal->period_end->toIso8601String(), $reactivated->current_period_end->toIso8601String());
        $this->assertDatabaseHas('subscription_audit_records', ['business_subscription_id' => $sub->id, 'event_type' => 'subscription_reactivated']);
    }

    public function test_suspended_subscription_recovers_missing_renewal_only_after_scheduler_issue_and_verified_payment(): void
    {
        $business = $this->monthlyBusiness('suspended-renewal-recovery');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $grace = $this->lifecycle()->evaluate($sub->id, $sub->trial_ends_at);
        $suspended = $this->lifecycle()->evaluate($sub->id, $grace->grace_ends_at);
        $this->assertSame('suspended', $suspended->status);

        $late = $sub->current_period_end->copy()->addDay();
        CarbonImmutable::setTestNow($late);
        try {
            $this->verify($business, $initial, $initial->outstanding_minor);
            $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
            $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
        } finally {
            CarbonImmutable::setTestNow();
        }

        $renewal = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('period_start', $sub->current_period_end)->sole();
        $this->assertSame(2, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame('suspended', $sub->fresh()->status);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($late))['allowed']);

        $this->verify($business, $renewal, $renewal->outstanding_minor);
        $reactivated = $this->lifecycle()->evaluate($sub->id, $late);
        $this->assertSame('active', $reactivated->status);
        $this->assertSame($renewal->period_end->toIso8601String(), $reactivated->current_period_end->toIso8601String());
    }

    public function test_renewal_scheduler_does_not_issue_for_cancelling_cancelled_or_ppo_businesses(): void
    {
        $business = $this->monthlyBusiness('suspended-cancelling');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);
        $sub->update(['status' => 'suspended', 'cancel_at_period_end' => true]);
        $ppo = $this->business('renewal-ppo');
        app(BillingContractService::class)->create($ppo->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-01-01 UTC'), 'PPO fixture');

        CarbonImmutable::setTestNow($sub->current_period_end->copy()->addDay());
        try {
            $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame('suspended', $sub->fresh()->status);
        $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $ppo->id)->count());

        $sub->update(['status' => 'cancelled']);
        $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
    }

    public function test_renewal_command_uses_five_day_window_and_is_idempotent(): void
    {
        $business = $this->monthlyBusiness('renewal');
        $sub = $this->subscription($business);
        $invoice = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $invoice, $invoice->outstanding_minor);
        CarbonImmutable::setTestNow($sub->current_period_end->copy()->subDays(4));
        try {
            $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
            $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(2, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
    }

    public function test_early_paid_renewal_does_not_advance_entitlement_before_its_boundary(): void
    {
        $business = $this->monthlyBusiness('early-paid-renewal');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);
        $renewal = app(\App\Domain\SubscriptionBilling\SubscriptionInvoiceService::class)->issueRenewal($sub, $sub->current_period_end->copy()->subDays(4), $sub->current_period_end->copy()->addMonth());
        $this->verify($business, $renewal, $renewal->outstanding_minor);

        $before = $this->lifecycle()->evaluate($sub->id, $sub->current_period_end->copy()->subSecond());
        $this->assertSame($sub->current_period_start->toIso8601String(), $before->current_period_start->toIso8601String());
        $this->assertSame($sub->current_period_end->toIso8601String(), $before->current_period_end->toIso8601String());

        $advanced = $this->lifecycle()->evaluate($sub->id, $sub->current_period_end);
        $this->assertSame($renewal->period_start->toIso8601String(), $advanced->current_period_start->toIso8601String());
        $this->assertSame($renewal->period_end->toIso8601String(), $advanced->current_period_end->toIso8601String());
        $this->assertTrue(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($renewal->period_end->copy()->subSecond()))['allowed']);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($renewal->period_end->copy()->addDays(4)))['allowed']);
    }

    public function test_stale_trialing_access_blocks_at_trial_end_without_unpaid_grace_access(): void
    {
        $business = $this->monthlyBusiness('stale-trial');
        $sub = $this->subscription($business);

        $this->assertTrue(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->trial_ends_at->copy()->subSecond()))['allowed']);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->trial_ends_at))['allowed']);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->trial_ends_at->copy()->addDays(2)))['allowed']);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->trial_ends_at->copy()->addDays(4)))['allowed']);
    }

    public function test_stale_active_access_blocks_at_current_boundary_without_unpaid_renewal_grace(): void
    {
        $business = $this->monthlyBusiness('stale-renewal');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);
        $this->lifecycle()->evaluate($sub->id, $sub->trial_ends_at);
        app(\App\Domain\SubscriptionBilling\SubscriptionInvoiceService::class)->issueRenewal($sub, $sub->current_period_end->copy()->subDays(4), $sub->current_period_end->copy()->addMonth());

        $this->assertTrue(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->current_period_end->copy()->subSecond()))['allowed']);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->current_period_end))['allowed']);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->current_period_end->copy()->addDays(2)))['allowed']);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->current_period_end->copy()->addDays(4)))['allowed']);
    }

    public function test_cancellation_at_original_boundary_preserves_prepaid_renewal_for_review(): void
    {
        $business = $this->monthlyBusiness('prepaid-cancel');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);
        $renewal = app(\App\Domain\SubscriptionBilling\SubscriptionInvoiceService::class)->issueRenewal($sub, $sub->current_period_end->copy()->subDays(4), $sub->current_period_end->copy()->addMonth());
        $this->verify($business, $renewal, $renewal->outstanding_minor);
        $this->lifecycle()->requestCancellation($sub->id, $sub->current_period_end->copy()->subDay(), $this->actor());

        $cancelled = $this->lifecycle()->evaluate($sub->id, $sub->current_period_end);
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame($sub->current_period_end->toIso8601String(), $cancelled->cancelled_at->toIso8601String());
        $this->assertSame(0, $renewal->fresh()->outstanding_minor);
        $this->assertDatabaseHas('subscription_audit_records', ['business_subscription_id' => $sub->id, 'event_type' => 'subscription_cancelled']);
    }

    public function test_access_policy_enforces_scheduled_cancellation_boundary_before_scheduler_evaluation(): void
    {
        $business = $this->monthlyBusiness('delayed-cancellation');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);
        $this->lifecycle()->evaluate($sub->id, $sub->trial_ends_at);
        $renewal = app(\App\Domain\SubscriptionBilling\SubscriptionInvoiceService::class)->issueRenewal($sub, $sub->current_period_end->copy()->subDays(4), $sub->current_period_end->copy()->addMonth());
        $this->verify($business, $renewal, $renewal->outstanding_minor);
        $this->lifecycle()->requestCancellation($sub->id, $sub->current_period_end->copy()->subDay(), $this->actor());

        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->current_period_end->copy()->subSecond()))['allowed']);
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($sub->current_period_end))['allowed']);
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, CarbonImmutable::instance($sub->current_period_end->copy()->addDay()))['allowed']);
        $this->assertTrue($policy->decide($business, 'existing_order_management', CarbonImmutable::instance($sub->current_period_end->copy()->addDay()))['allowed']);
        $this->assertSame('active', $sub->fresh()->status);
        $this->assertSame(0, $renewal->fresh()->outstanding_minor);
    }

    public function test_missing_renewal_moves_stale_active_access_to_grace_then_recovers_invoice_idempotently(): void
    {
        $business = $this->monthlyBusiness('missing-renewal');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);
        $this->lifecycle()->evaluate($sub->id, $sub->trial_ends_at);
        $afterGrace = $sub->current_period_end->copy()->addDays(4);
        $this->assertFalse(app(BusinessServiceAccessPolicy::class)->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::instance($afterGrace))['allowed']);

        CarbonImmutable::setTestNow($afterGrace);
        try {
            $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
            $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
        } finally {
            CarbonImmutable::setTestNow();
        }
        $this->assertSame(2, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $grace = $this->lifecycle()->evaluate($sub->id, $afterGrace);
        $this->assertSame('grace_period', $grace->status);
        $this->assertSame('suspended', $this->lifecycle()->evaluate($sub->id, $afterGrace)->status);
        $renewal = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('period_start', $sub->current_period_end)->sole();
        $this->verify($business, $renewal, $renewal->outstanding_minor);
        $reactivated = $this->lifecycle()->evaluate($sub->id, $afterGrace);
        $this->assertSame('active', $reactivated->status);
        $this->assertSame($renewal->period_start->toIso8601String(), $reactivated->current_period_start->toIso8601String());
        $this->assertSame($renewal->period_end->toIso8601String(), $reactivated->current_period_end->toIso8601String());
    }

    public function test_cancellation_is_scheduled_and_becomes_terminal_at_period_boundary(): void
    {
        $business = $this->monthlyBusiness('cancel');
        $sub = $this->subscription($business);
        $scheduled = $this->lifecycle()->requestCancellation($sub->id, $sub->trial_started_at->addDay(), $this->actor());
        $this->assertTrue($scheduled->cancel_at_period_end);
        $cancelled = $this->lifecycle()->evaluate($sub->id, $sub->current_period_end);
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertNull($cancelled->current_guard);
    }

    public function test_access_policy_blocks_only_suspended_monthly_managed_intake_and_keeps_ppo_and_contractless_unchanged(): void
    {
        $monthly = $this->monthlyBusiness('access');
        $sub = $this->subscription($monthly);
        $sub->update(['status' => 'suspended']);
        $this->expectException(MonthlySubscriptionAccessDeniedException::class);
        app(BusinessServiceAccessPolicy::class)->assertAllowed($monthly, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
    }

    public function test_ppo_and_contractless_access_is_not_classified_as_monthly(): void
    {
        $ppo = $this->business('ppo');
        app(BillingContractService::class)->create($ppo->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-01-01 UTC'), 'PPO fixture');
        $legacy = $this->business('legacy');
        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertTrue($policy->decide($ppo, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER)['allowed']);
        $this->assertTrue($policy->decide($legacy, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER)['allowed']);
        $this->assertFalse($policy->usesMonthlyLifecycle($legacy));
    }

    public function test_suspended_monthly_owner_can_still_reach_billing_recovery_despite_legacy_trial_timestamp(): void
    {
        $business = $this->monthlyBusiness('billing-recovery');
        $subscription = $this->subscription($business);
        $subscription->update(['status' => 'suspended']);
        $business->update(['trial_ends_at' => now()->subDay()]);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/payments')
            ->assertOk();
    }

    private function lifecycle(): SubscriptionLifecycleService
    {
        return app(SubscriptionLifecycleService::class);
    }

    private function payments(): SubscriptionPaymentService
    {
        return app(SubscriptionPaymentService::class);
    }

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'Lifecycle '.$suffix, 'slug' => 'lifecycle-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function monthlyBusiness(string $suffix): Business
    {
        $business = $this->business($suffix);
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly fixture');

        return $business;
    }

    private function subscription(Business $business): BusinessSubscription
    {
        $plan = Plan::create(['id' => 'lifecycle-plan-'.uniqid(), 'name' => 'Monthly', 'slug' => 'lifecycle-plan-'.uniqid(), 'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'PKR', 'max_staff_users' => 1, 'features' => []]);
        $version = app(SubscriptionPlanVersionService::class)->create($plan->id, ['price_minor' => 1000, 'currency' => 'PKR', 'staff_limit' => 1, 'features_snapshot' => []], CarbonImmutable::parse('2026-01-01 UTC'), 'Fixture');

        return app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-01 UTC'));
    }

    private function invoice(string $subscriptionId): SubscriptionInvoice
    {
        return SubscriptionInvoice::query()->where('subscription_id', $subscriptionId)->sole();
    }

    private function receivingAccount(): void
    {
        if (! CommercialReceivingAccount::query()->where('method', 'bank_transfer')->exists()) {
            CommercialReceivingAccount::create(['method' => 'bank_transfer', 'label' => 'Bank', 'provider_name' => 'Test Bank', 'account_title' => 'OrderPilot', 'account_number' => '123456', 'is_active' => true, 'display_order' => 1]);
        }
    }

    private function paymentAttributes(int $amount): array
    {
        return ['amount_minor' => $amount, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'REF-'.uniqid(), 'idempotency_key' => uniqid('payment-', true)];
    }

    private function verify(Business $business, SubscriptionInvoice $invoice, int $amount): SubscriptionPayment
    {
        $payment = $this->payments()->submit($business->id, $this->paymentAttributes($amount), $this->actor());
        $this->proof($business, $payment);

        return $this->payments()->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => $amount]], $this->actor());
    }

    private function proof(Business $business, SubscriptionPayment $payment): SubscriptionPaymentProof
    {
        return SubscriptionPaymentProof::create(['subscription_payment_id' => $payment->id, 'business_id' => $business->id, 'storage_disk' => 'local', 'file_path' => 'private/test/'.$payment->id.'.pdf', 'mime_type' => 'application/pdf', 'file_size_bytes' => 1, 'sha256' => hash('sha256', $payment->id), 'uploaded_at' => $payment->submitted_at, 'uploaded_by_type' => 'user', 'uploaded_by_id' => $payment->submitted_by_id]);
    }

    private function actor(): string
    {
        return (string) User::factory()->create()->id;
    }
}
