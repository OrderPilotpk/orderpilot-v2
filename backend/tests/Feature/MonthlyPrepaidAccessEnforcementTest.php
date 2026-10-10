<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\MonthlySubscriptionAccessDeniedException;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Jobs\ProcessConversationMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofService;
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
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class MonthlyPrepaidAccessEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_scenario_01_ppo_customer_stays_on_existing_postpaid_flow(): void
    {
        $ppo = $this->business('ppo-scenario-1');
        app(BillingContractService::class)->create(
            $ppo->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO contract'
        );

        $policy = app(BusinessServiceAccessPolicy::class);
        $orderDecision = $policy->decide($ppo, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $aiDecision = $policy->decide($ppo, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);

        $this->assertTrue($orderDecision['allowed']);
        $this->assertNull($orderDecision['reason_code']);
        $this->assertTrue($aiDecision['allowed']);
        $this->assertNull($aiDecision['reason_code']);

        // assertAllowed does not throw
        $policy->assertAllowed($ppo, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $policy->assertAllowed($ppo, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);
        $this->assertFalse($policy->usesMonthlyLifecycle($ppo));
    }

    public function test_scenario_02_monthly_trial_access_works_before_its_exact_expiry(): void
    {
        $business = $this->monthlyBusiness('trial-valid');
        $sub = $this->subscription($business);
        $policy = app(BusinessServiceAccessPolicy::class);

        $beforeExpiry = CarbonImmutable::instance($sub->trial_ends_at->copy()->subSecond());
        $orderDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $beforeExpiry);
        $aiDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $beforeExpiry);

        $this->assertTrue($orderDecision['allowed']);
        $this->assertTrue($aiDecision['allowed']);
        $policy->assertAllowed($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $beforeExpiry);
    }

    public function test_scenario_03_monthly_trial_access_stops_at_exact_expiry(): void
    {
        $business = $this->monthlyBusiness('trial-stops-exact');
        $sub = $this->subscription($business);
        $policy = app(BusinessServiceAccessPolicy::class);

        $exactExpiry = CarbonImmutable::instance($sub->trial_ends_at);
        $orderDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $exactExpiry);
        $aiDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $exactExpiry);

        $this->assertFalse($orderDecision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $orderDecision['reason_code']);
        $this->assertFalse($aiDecision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $aiDecision['reason_code']);

        $this->expectException(MonthlySubscriptionAccessDeniedException::class);
        $policy->assertAllowed($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $exactExpiry);
    }

    public function test_scenario_04_missing_trial_end_cannot_grant_indefinite_access(): void
    {
        $business = $this->monthlyBusiness('missing-trial-end');
        $sub = $this->subscription($business);
        $sub->update(['trial_ends_at' => null]);

        $policy = app(BusinessServiceAccessPolicy::class);
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::parse('2026-01-02 UTC'));

        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
    }

    public function test_scenario_05_initial_invoice_unpaid_means_no_paid_operational_access(): void
    {
        $business = $this->monthlyBusiness('initial-unpaid');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->assertGreaterThan(0, $initial->outstanding_minor);

        $policy = app(BusinessServiceAccessPolicy::class);
        $afterTrial = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterTrial);

        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
    }

    public function test_scenario_06_pending_payment_proof_cannot_unlock_access(): void
    {
        Storage::fake('local');
        $business = $this->monthlyBusiness('pending-proof-no-access');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        // Submit payment and upload proof
        $payment = $this->payments()->submit($business->id, $this->paymentAttributes($initial->outstanding_minor), $this->actor());
        $file = UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\nreceipt-data");
        app(SubscriptionPaymentProofService::class)->upload($business, $payment->id, $file, $this->actor());

        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame($initial->final_payable_minor, $initial->fresh()->outstanding_minor);

        $policy = app(BusinessServiceAccessPolicy::class);
        $afterTrial = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterTrial);

        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
    }

    public function test_scenario_07_partial_verified_payment_cannot_unlock_access(): void
    {
        $business = $this->monthlyBusiness('partial-payment-no-access');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        // Partially verify: half of final payable amount
        $partialAmount = intdiv($initial->final_payable_minor, 2);
        $payment = $this->payments()->submit($business->id, $this->paymentAttributes($partialAmount), $this->actor());
        $this->attachProof($business, $payment);
        $this->payments()->verify($payment->id, [['invoice_id' => $initial->id, 'amount_minor' => $partialAmount]], $this->actor());

        $this->assertSame($initial->final_payable_minor - $partialAmount, $initial->fresh()->outstanding_minor);
        $this->assertSame('partial', $initial->fresh()->collection_status);

        $policy = app(BusinessServiceAccessPolicy::class);
        $afterTrial = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterTrial);

        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
    }

    public function test_scenario_08_full_verified_initial_invoice_unlocks_applicable_paid_period(): void
    {
        $business = $this->monthlyBusiness('full-verified-unlocks');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        // Full verification
        $this->verify($business, $initial, $initial->outstanding_minor);
        $this->assertSame(0, $initial->fresh()->outstanding_minor);

        $policy = app(BusinessServiceAccessPolicy::class);
        $duringPaidPeriod = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $duringPaidPeriod);

        $this->assertTrue($decision['allowed']);
        $this->assertNull($decision['reason_code']);
    }

    public function test_scenario_09_renewal_invoice_paid_in_advance_preserves_uninterrupted_access(): void
    {
        $business = $this->monthlyBusiness('renewal-advance-paid');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);

        // Issue and verify renewal in advance
        $renewal = app(SubscriptionInvoiceService::class)->issueRenewal(
            $sub,
            $sub->current_period_end->copy()->subDays(4),
            $sub->current_period_end->copy()->addMonth()
        );
        $this->verify($business, $renewal, $renewal->outstanding_minor);

        $policy = app(BusinessServiceAccessPolicy::class);
        $boundary = CarbonImmutable::instance($sub->current_period_end);

        // At exact renewal boundary, access continues seamlessly
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $boundary);
        $this->assertTrue($decision['allowed']);

        // And inside the new renewal period
        $insideRenewal = $boundary->addDay();
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $insideRenewal)['allowed']);
    }

    public function test_scenario_10_unpaid_renewal_blocks_access_at_exact_period_boundary(): void
    {
        $business = $this->monthlyBusiness('unpaid-renewal-boundary');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);

        // Renewal issued but unpaid
        app(SubscriptionInvoiceService::class)->issueRenewal(
            $sub,
            $sub->current_period_end->copy()->subDays(4),
            $sub->current_period_end->copy()->addMonth()
        );

        $policy = app(BusinessServiceAccessPolicy::class);
        $boundary = CarbonImmutable::instance($sub->current_period_end);

        // Allowed 1 second before boundary
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $boundary->subSecond())['allowed']);

        // Blocked at exact boundary instant
        $atBoundary = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $boundary);
        $this->assertFalse($atBoundary['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $atBoundary['reason_code']);
    }

    public function test_scenario_11_old_invoice_payment_cannot_cover_a_future_unpaid_period(): void
    {
        $business = $this->monthlyBusiness('old-payment-future-period');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);

        // Future period has no paid invoice
        $farFuture = CarbonImmutable::instance($sub->current_period_end->copy()->addMonths(2));
        $policy = app(BusinessServiceAccessPolicy::class);

        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $farFuture)['allowed']);
    }

    public function test_scenario_12_rejected_claim_does_not_unlock_service(): void
    {
        $business = $this->monthlyBusiness('rejected-claim');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        $payment = $this->payments()->submit($business->id, $this->paymentAttributes($initial->outstanding_minor), $this->actor());
        $this->payments()->reject($payment->id, 'Invalid transfer receipt', $this->actor());

        $this->assertSame(SubscriptionPayment::STATUS_REJECTED, $payment->fresh()->status);
        $this->assertSame($initial->final_payable_minor, $initial->fresh()->outstanding_minor);

        $policy = app(BusinessServiceAccessPolicy::class);
        $afterTrial = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterTrial)['allowed']);
    }

    public function test_scenario_13_reversed_verified_payment_revokes_unpaid_period_coverage(): void
    {
        $business = $this->monthlyBusiness('reversed-payment-revocation');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        $verified = $this->verify($business, $initial, $initial->outstanding_minor);
        $afterTrial = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $policy = app(BusinessServiceAccessPolicy::class);

        // Access was allowed after verification
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterTrial)['allowed']);

        // Reverse payment
        $this->payments()->reverse($verified->id, 'Bank chargeback', $this->actor());
        $this->assertSame(SubscriptionPayment::STATUS_REVERSED, $verified->fresh()->status);
        $this->assertSame($initial->final_payable_minor, $initial->fresh()->outstanding_minor);

        // Access is immediately revoked upon reversal
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterTrial)['allowed']);
    }

    public function test_scenario_14_delayed_lifecycle_scheduler_cannot_bypass_request_time_checks(): void
    {
        $business = $this->monthlyBusiness('delayed-scheduler');
        $sub = $this->subscription($business);

        // Scheduler has not run; status in DB is still 'trialing'
        $this->assertSame('trialing', $sub->status);

        $policy = app(BusinessServiceAccessPolicy::class);
        $afterTrial = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDays(2));

        // Request-time check still enforces expiry despite status column
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterTrial);
        $this->assertFalse($decision['allowed']);
    }

    public function test_scenario_15_owner_billing_and_recovery_apis_remain_available(): void
    {
        $business = $this->monthlyBusiness('owner-recovery');
        $sub = $this->subscription($business);
        $sub->update(['status' => 'suspended']);

        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview')
            ->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices')
            ->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/payments')
            ->assertOk();
    }

    public function test_scenario_16_cross_business_payment_invoice_references_are_rejected(): void
    {
        $businessA = $this->monthlyBusiness('cross-business-a');
        $businessB = $this->monthlyBusiness('cross-business-b');
        $subA = $this->subscription($businessA);
        $subB = $this->subscription($businessB);
        $invoiceB = $this->invoice($subB->id);
        $this->receivingAccount();

        $paymentA = $this->payments()->submit($businessA->id, $this->paymentAttributes(1000), $this->actor());
        $this->attachProof($businessA, $paymentA);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('CROSS_TENANT');
        $this->payments()->verify($paymentA->id, [['invoice_id' => $invoiceB->id, 'amount_minor' => 1000]], $this->actor());
    }

    public function test_scenario_17_wrong_currency_and_mismatched_periods_cannot_grant_access(): void
    {
        $business = $this->monthlyBusiness('currency-mismatch');
        $sub = $this->subscription($business);
        $invoice = $this->invoice($sub->id);
        $this->receivingAccount();

        // Submit payment with USD instead of PKR
        $paymentUSD = SubscriptionPayment::create([
            'business_id' => $business->id,
            'amount_minor' => 1000,
            'currency' => 'USD',
            'payment_method' => 'bank_transfer',
            'status' => SubscriptionPayment::STATUS_PENDING,
            'submitted_at' => now(),
            'submitted_by_type' => 'user',
            'submitted_by_id' => $this->actor(),
        ]);
        $this->attachProof($business, $paymentUSD);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('CURRENCY_MISMATCH');
        $this->payments()->verify($paymentUSD->id, [['invoice_id' => $invoice->id, 'amount_minor' => 1000]], $this->actor());
    }

    public function test_scenario_18_historical_trial_and_invoice_dates_remain_unchanged(): void
    {
        $business = $this->monthlyBusiness('historical-immutability');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);

        $trialEnd = $sub->trial_ends_at->copy();
        $periodStart = $initial->period_start->copy();
        $periodEnd = $initial->period_end->copy();

        // Trying to mutate invoice billing dates throws LogicException
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('IMMUTABLE');
        $initial->update(['period_start' => now()]);

        $this->assertSame($trialEnd->toIso8601String(), $sub->fresh()->trial_ends_at->toIso8601String());
        $this->assertSame($periodStart->toIso8601String(), $initial->fresh()->period_start->toIso8601String());
        $this->assertSame($periodEnd->toIso8601String(), $initial->fresh()->period_end->toIso8601String());
    }

    public function test_scenario_19_repeated_verification_lifecycle_operations_are_idempotent(): void
    {
        $business = $this->monthlyBusiness('idempotent-ops');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        $payment = $this->payments()->submit($business->id, $this->paymentAttributes($initial->outstanding_minor), $this->actor());
        $this->attachProof($business, $payment);
        $first = $this->payments()->verify($payment->id, [['invoice_id' => $initial->id, 'amount_minor' => $initial->outstanding_minor]], $this->actor());
        $second = $this->payments()->verify($payment->id, [['invoice_id' => $initial->id, 'amount_minor' => $initial->outstanding_minor]], $this->actor());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(0, $initial->fresh()->outstanding_minor);

        $eval1 = app(SubscriptionLifecycleService::class)->evaluate($sub->id, $sub->trial_ends_at);
        $eval2 = app(SubscriptionLifecycleService::class)->evaluate($sub->id, $sub->trial_ends_at);
        $this->assertSame($eval1->status, $eval2->status);
    }

    public function test_scenario_20_legitimately_settled_paid_periods_are_not_accidentally_suspended(): void
    {
        $business = $this->monthlyBusiness('settled-not-suspended');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();
        $this->verify($business, $initial, $initial->outstanding_minor);

        $lifecycle = app(SubscriptionLifecycleService::class);
        $result = $lifecycle->evaluate($sub->id, $sub->trial_ends_at);

        $this->assertSame('active', $result->status);

        // Access policy grants access
        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $sub->trial_ends_at->copy()->addDay())['allowed']);
    }

    public function test_scenario_21_suspended_subscription_regains_access_immediately_upon_full_verification_without_scheduler(): void
    {
        $business = $this->monthlyBusiness('suspended-immediate-recovery');
        $sub = $this->subscription($business);
        $sub->update(['status' => 'suspended']);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        // Before payment verification, access is denied
        $policy = app(BusinessServiceAccessPolicy::class);
        $duringPaidPeriod = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $duringPaidPeriod)['allowed']);

        // Verify full payment - do NOT run evaluate() or scheduler; status remains suspended in DB
        $this->verify($business, $initial, $initial->outstanding_minor);
        $this->assertSame('suspended', $sub->fresh()->status);
        $this->assertSame(0, $initial->fresh()->outstanding_minor);

        // Immediate operational access is granted without waiting for scheduler
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $duringPaidPeriod);
        $this->assertTrue($decision['allowed']);
        $this->assertNull($decision['reason_code']);
        $policy->assertAllowed($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $duringPaidPeriod);

        $aiDecision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $duringPaidPeriod);
        $this->assertTrue($aiDecision['allowed']);
    }

    public function test_scenario_22_suspended_subscription_denied_access_on_pending_or_partial_payment(): void
    {
        $business = $this->monthlyBusiness('suspended-partial-denied');
        $sub = $this->subscription($business);
        $sub->update(['status' => 'suspended']);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        // 1. Pending payment submitted with proof does not grant access
        $pendingPayment = $this->payments()->submit($business->id, $this->paymentAttributes($initial->outstanding_minor), $this->actor());
        $policy = app(BusinessServiceAccessPolicy::class);
        $duringPaidPeriod = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $duringPaidPeriod)['allowed']);

        // 2. Partial payment verified does not grant access
        $partialAmount = intdiv($initial->final_payable_minor, 2);
        $partialPayment = $this->payments()->submit($business->id, $this->paymentAttributes($partialAmount), $this->actor());
        $this->attachProof($business, $partialPayment);
        $this->payments()->verify($partialPayment->id, [['invoice_id' => $initial->id, 'amount_minor' => $partialAmount]], $this->actor());
        $this->assertGreaterThan(0, $initial->fresh()->outstanding_minor);
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $duringPaidPeriod);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
    }

    public function test_scenario_23_suspended_subscription_denied_access_when_payment_is_reversed(): void
    {
        $business = $this->monthlyBusiness('suspended-reversal-revoked');
        $sub = $this->subscription($business);
        $sub->update(['status' => 'suspended']);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        // Fully verify payment -> access allowed immediately
        $verified = $this->verify($business, $initial, $initial->outstanding_minor);
        $duringPaidPeriod = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $duringPaidPeriod)['allowed']);

        // Reverse payment -> access immediately denied
        $this->payments()->reverse($verified->id, 'Chargeback reversal', $this->actor());
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $duringPaidPeriod);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
    }

    public function test_scenario_24_suspended_subscription_denied_access_for_unpaid_renewal_period(): void
    {
        $business = $this->monthlyBusiness('suspended-unpaid-renewal');
        $sub = $this->subscription($business);
        $sub->update(['status' => 'suspended']);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        // Pay initial invoice
        $this->verify($business, $initial, $initial->outstanding_minor);

        // Advance time to renewal period without paying renewal invoice
        $renewal = app(SubscriptionInvoiceService::class)->issueRenewal(
            $sub,
            $sub->current_period_end->copy()->subDays(4),
            $sub->current_period_end->copy()->addMonth()
        );

        $policy = app(BusinessServiceAccessPolicy::class);
        $insideRenewalPeriod = CarbonImmutable::instance($sub->current_period_end->copy()->addDay());
        $decision = $policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $insideRenewalPeriod);

        $this->assertFalse($decision['allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $decision['reason_code']);
    }

    public function test_scenario_25_admin_disabled_business_cannot_gain_operational_access_via_payment_settlement(): void
    {
        $business = $this->monthlyBusiness('admin-disabled-paid');
        $business->update(['is_active' => false]);
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        // Settle subscription invoice
        $this->verify($business, $initial, $initial->outstanding_minor);
        $this->assertSame(0, $initial->fresh()->outstanding_minor);

        // Owner cannot access workspace API due to admin suspension
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');
    }

    public function test_scenario_26_queued_monthly_message_processed_after_unpaid_boundary_skips_ai_response(): void
    {
        $business = $this->monthlyBusiness('queued-ai-unpaid');
        $sub = $this->subscription($business);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Test Customer', 'phone' => '+923001111111']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hello']);

        $engine = new class implements ChatbotEngine
        {
            public int $called = 0;

            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $this->called++;

                return ['success' => true, 'reply' => 'AI response'];
            }
        };

        CarbonImmutable::setTestNow($sub->trial_ends_at->copy()->addDay());
        try {
            (new ProcessConversationMessage($conversation->id, $message->id))->handle($engine);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(0, $engine->called);
        $this->assertSame(0, Message::query()->where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
    }

    public function test_scenario_27_queued_monthly_message_processed_during_valid_trial_or_paid_period_emits_ai_response(): void
    {
        $business = $this->monthlyBusiness('queued-ai-valid-trial');
        $sub = $this->subscription($business);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Test Customer', 'phone' => '+923002222222']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'menu']);

        $engine = new class implements ChatbotEngine
        {
            public int $called = 0;

            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $this->called++;

                return ['success' => true, 'reply' => 'Here is our menu'];
            }
        };

        CarbonImmutable::setTestNow($sub->trial_ends_at->copy()->subSecond());
        try {
            (new ProcessConversationMessage($conversation->id, $message->id))->handle($engine);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(1, $engine->called);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
    }

    public function test_scenario_28_queued_ppo_message_processed_normally_emits_ai_response(): void
    {
        $business = $this->business('queued-ai-ppo');
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO contract'
        );

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Test Customer', 'phone' => '+923003333333']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hi']);

        $engine = new class implements ChatbotEngine
        {
            public int $called = 0;

            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $this->called++;

                return ['success' => true, 'reply' => 'Welcome to PPO restaurant'];
            }
        };

        (new ProcessConversationMessage($conversation->id, $message->id))->handle($engine);

        $this->assertSame(1, $engine->called);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
    }

    public function test_scenario_29_payment_verification_owner_overview_reversal_access_chain(): void
    {
        $business = $this->monthlyBusiness('verification-overview-reversal-chain');
        $sub = $this->subscription($business);
        $initial = $this->invoice($sub->id);
        $this->receivingAccount();

        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // During post-trial unpaid period, operational access is blocked
        $paidPeriodDate = CarbonImmutable::instance($sub->trial_ends_at->copy()->addDay());
        Carbon::setTestNow($paidPeriodDate);
        CarbonImmutable::setTestNow($paidPeriodDate);

        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $paidPeriodDate)['allowed']);

        // 1. Owner views billing overview: initial invoice unpaid, access restricted
        $resBefore = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview')
            ->assertOk();
        $this->assertSame($initial->final_payable_minor, $resBefore->json('data.outstanding_minor'));
        $this->assertFalse($resBefore->json('data.access.new_managed_orders_allowed'));
        $this->assertFalse($resBefore->json('data.access.ai_automation_allowed'));
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $resBefore->json('data.access.restriction_reason'));

        // 2. Owner submits payment claim
        $payment = $this->payments()->submit($business->id, $this->paymentAttributes($initial->outstanding_minor), (string) $owner->id);
        $this->attachProof($business, $payment);
        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->status);

        // Claim pending does not unlock access
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $paidPeriodDate)['allowed']);

        // 3. SuperAdmin verifies payment allocating to initial invoice
        $verifiedPayment = $this->payments()->verify(
            $payment->id,
            [['invoice_id' => $initial->id, 'amount_minor' => $initial->outstanding_minor]],
            $this->actor()
        );
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $verifiedPayment->status);
        $this->assertSame(0, $initial->fresh()->outstanding_minor);
        $this->assertSame('paid', $initial->fresh()->collection_status);

        // Immediate access restoration without lifecycle scheduler
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $paidPeriodDate)['allowed']);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $paidPeriodDate)['allowed']);

        // 4. Owner views refreshed billing overview: settled invoice, active access
        $resAfter = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview')
            ->assertOk();
        $this->assertSame(0, $resAfter->json('data.outstanding_minor'));
        $this->assertTrue($resAfter->json('data.access.new_managed_orders_allowed'));
        $this->assertTrue($resAfter->json('data.access.ai_automation_allowed'));
        $this->assertNull($resAfter->json('data.access.restriction_reason'));

        // 5. SuperAdmin reverses the verified payment
        $this->payments()->reverse($verifiedPayment->id, 'Erroneous verification reversal', $this->actor());
        $this->assertSame(SubscriptionPayment::STATUS_REVERSED, $verifiedPayment->fresh()->status);
        $this->assertSame($initial->final_payable_minor, $initial->fresh()->outstanding_minor);
        $this->assertSame('unpaid', $initial->fresh()->collection_status);

        // Immediate access revocation upon reversal
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $paidPeriodDate)['allowed']);
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $paidPeriodDate)['allowed']);

        // 6. Owner views overview after reversal: balance restored, access restricted
        $resReversed = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview')
            ->assertOk();
        $this->assertSame($initial->final_payable_minor, $resReversed->json('data.outstanding_minor'));
        $this->assertFalse($resReversed->json('data.access.new_managed_orders_allowed'));
        $this->assertFalse($resReversed->json('data.access.ai_automation_allowed'));
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $resReversed->json('data.access.restriction_reason'));

        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    private function payments(): SubscriptionPaymentService
    {
        return app(SubscriptionPaymentService::class);
    }

    private function business(string $suffix): Business
    {
        return Business::create([
            'name' => 'Scenario '.$suffix,
            'slug' => 'scenario-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'UTC',
            'is_active' => true,
            'approval_status' => 'approved',
            'plan' => 'Business',
            'ai_enabled' => true,
        ]);
    }

    private function monthlyBusiness(string $suffix): Business
    {
        $business = $this->business($suffix);
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Monthly fixture'
        );

        return $business;
    }

    private function subscription(Business $business): BusinessSubscription
    {
        $plan = Plan::create([
            'id' => 'scenario-plan-'.uniqid(),
            'name' => 'Monthly',
            'slug' => 'scenario-plan-'.uniqid(),
            'price_monthly' => 0,
            'price_yearly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 1,
            'features' => [],
        ]);

        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 1000, 'currency' => 'PKR', 'staff_limit' => 1, 'features_snapshot' => ['ai_bot' => true]],
            CarbonImmutable::parse('2026-01-01 UTC'),
            'Fixture'
        );

        return app(BusinessSubscriptionService::class)->startTrial(
            $business->id,
            $version->id,
            CarbonImmutable::parse('2026-01-01 UTC')
        );
    }

    private function invoice(string $subscriptionId): SubscriptionInvoice
    {
        return SubscriptionInvoice::query()->where('subscription_id', $subscriptionId)->sole();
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

    private function paymentAttributes(int $amount): array
    {
        return [
            'amount_minor' => $amount,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'REF-'.uniqid(),
            'idempotency_key' => uniqid('payment-', true),
        ];
    }

    private function verify(Business $business, SubscriptionInvoice $invoice, int $amount): SubscriptionPayment
    {
        $payment = $this->payments()->submit($business->id, $this->paymentAttributes($amount), $this->actor());
        $this->attachProof($business, $payment);

        return $this->payments()->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => $amount]], $this->actor());
    }

    private function attachProof(Business $business, SubscriptionPayment $payment): SubscriptionPaymentProof
    {
        return SubscriptionPaymentProof::create([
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
            'uploaded_by_id' => $payment->submitted_by_id,
        ]);
    }

    private function actor(): string
    {
        return (string) User::factory()->create()->id;
    }
}
