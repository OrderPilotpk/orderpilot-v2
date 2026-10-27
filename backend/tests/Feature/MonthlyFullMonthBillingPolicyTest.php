<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\CalendarBillingAnchor;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class MonthlyFullMonthBillingPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_oct_10_trial_ends_oct_24_and_first_paid_period_ends_nov_24_with_exact_full_price(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);

        $business = $this->monthlyBusiness('oct-journey', 'Asia/Karachi');
        $plan = $this->plan('Basic');
        $version = $this->version($plan, 499900); // Rs 4,999.00

        $startedAt = CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi');
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $startedAt);

        $this->assertSame('trialing', $subscription->status);
        $this->assertSame(24, $subscription->billing_anchor_day);
        $this->assertSame('2026-10-24 00:00:00', $subscription->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-24 00:00:00', $subscription->current_period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-24 00:00:00', $subscription->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame(499900, $invoice->amount_minor);
        $this->assertSame(499900, $invoice->final_payable_minor);
        $this->assertSame(499900, $invoice->outstanding_minor);
        $this->assertSame(0, $invoice->settled_minor);
        $this->assertSame('unpaid', $invoice->collection_status);
        $this->assertSame($subscription->trial_ends_at->toIso8601String(), $invoice->due_at->toIso8601String());
        $this->assertSame(BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR, $invoice->plan_snapshot['policy_version']);
        $this->assertSame('full_calendar_month', $invoice->plan_snapshot['proration']['policy']);

        // Check audit record contains policy version
        $audit = SubscriptionAuditRecord::query()->where('business_id', $business->id)->where('event_type', 'subscription_invoice_issued')->firstOrFail();
        $this->assertSame(BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR, $audit->new_values['policy_version']);
    }

    public function test_month_end_dates_handle_clipping_without_cumulative_drift(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $version = $this->version($this->plan('MonthEndPlan'), 499900);

        // Case 1: Jan 17 signup -> Jan 31 trial end -> Feb 28 end in 2026
        $b31 = $this->monthlyBusiness('end-31', 'Asia/Karachi');
        $sub31 = app(BusinessSubscriptionService::class)->startTrial($b31->id, $version->id, CarbonImmutable::parse('2026-01-17 00:00:00 Asia/Karachi'));
        $this->assertSame(31, $sub31->billing_anchor_day);
        $this->assertSame('2026-01-31 00:00:00', $sub31->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-28 00:00:00', $sub31->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        // Subsequent renewal anchors back to 31 in March, 30 in April, 31 in May
        $anchor = app(CalendarBillingAnchor::class);
        $marchEnd = $anchor->nextBoundary(CarbonImmutable::parse('2026-02-28 00:00:00 Asia/Karachi'), 31, 'Asia/Karachi');
        $this->assertSame('2026-03-31 00:00:00', $marchEnd->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $aprilEnd = $anchor->nextBoundary($marchEnd, 31, 'Asia/Karachi');
        $this->assertSame('2026-04-30 00:00:00', $aprilEnd->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $mayEnd = $anchor->nextBoundary($aprilEnd, 31, 'Asia/Karachi');
        $this->assertSame('2026-05-31 00:00:00', $mayEnd->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        // Case 2: Jan 16 signup -> Jan 30 trial end -> Feb 28 end in 2026 -> March 30
        $b30 = $this->monthlyBusiness('end-30', 'Asia/Karachi');
        $sub30 = app(BusinessSubscriptionService::class)->startTrial($b30->id, $version->id, CarbonImmutable::parse('2026-01-16 00:00:00 Asia/Karachi'));
        $this->assertSame(30, $sub30->billing_anchor_day);
        $this->assertSame('2026-01-30 00:00:00', $sub30->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-28 00:00:00', $sub30->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $march30End = $anchor->nextBoundary(CarbonImmutable::parse('2026-02-28 00:00:00 Asia/Karachi'), 30, 'Asia/Karachi');
        $this->assertSame('2026-03-30 00:00:00', $march30End->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        // Case 3: Feb 14 signup -> Feb 28 trial end -> March 28 end
        $b28 = $this->monthlyBusiness('end-28', 'Asia/Karachi');
        $sub28 = app(BusinessSubscriptionService::class)->startTrial($b28->id, $version->id, CarbonImmutable::parse('2026-02-14 00:00:00 Asia/Karachi'));
        $this->assertSame(28, $sub28->billing_anchor_day);
        $this->assertSame('2026-02-28 00:00:00', $sub28->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-28 00:00:00', $sub28->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        // Case 4: Leap year 2028: Jan 17 2028 signup -> Jan 31 trial end -> Feb 29 2028 end
        $bLeap = $this->monthlyBusiness('end-leap', 'UTC');
        $leapVersion = $this->version($this->plan('LeapPlan'), 499900, CarbonImmutable::parse('2028-01-01 UTC'));
        $subLeap = app(BusinessSubscriptionService::class)->startTrial($bLeap->id, $leapVersion->id, CarbonImmutable::parse('2028-01-17 00:00:00 UTC'));
        $this->assertSame(31, $subLeap->billing_anchor_day);
        $this->assertSame('2028-01-31 00:00:00', $subLeap->trial_ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('2028-02-29 00:00:00', $subLeap->current_period_end->format('Y-m-d H:i:s'));
    }

    public function test_business_timezone_and_dst_boundaries_preserve_local_midnight(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);

        // America/New_York has EDT DST change on March 8, 2026
        $business = $this->monthlyBusiness('dst-ny', 'America/New_York');
        $version = $this->version($this->plan('NYPlan'), 500000, CarbonImmutable::parse('2026-01-01 UTC'));

        // Trial started Feb 24, 2026 -> Trial ends March 10, 2026 (after DST transition)
        $startedAt = CarbonImmutable::parse('2026-02-24 00:00:00 America/New_York');
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $startedAt);

        $this->assertSame(10, $subscription->billing_anchor_day);
        $this->assertSame('2026-03-10 00:00:00', $subscription->trial_ends_at->setTimezone('America/New_York')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-10 00:00:00', $subscription->current_period_end->setTimezone('America/New_York')->format('Y-m-d H:i:s'));

        // First paid period is exactly one calendar month in New York
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame(500000, $invoice->amount_minor);
        $this->assertSame('2026-03-10 00:00:00', $invoice->period_start->setTimezone('America/New_York')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-10 00:00:00', $invoice->period_end->setTimezone('America/New_York')->format('Y-m-d H:i:s'));
    }

    public function test_old_policy_compatibility_preserved_when_v1_configured(): void
    {
        // Explicitly set v1 or default
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR]);

        $business = $this->monthlyBusiness('legacy-v1', 'Asia/Karachi');
        $plan = $this->plan('LegacyPlan');
        $version = $this->version($plan, 1299900);

        $startedAt = CarbonImmutable::parse('2026-01-30 20:00:00 UTC'); // Jan 31 01:00:00 Asia/Karachi
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $startedAt);

        $this->assertSame('trialing', $subscription->status);
        $this->assertSame(31, $subscription->billing_anchor_day);
        $this->assertSame('2026-02-14 01:00:00', $subscription->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-28 00:00:00', $subscription->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertLessThan(1299900, $invoice->amount_minor);
        $this->assertGreaterThan(0, $invoice->amount_minor);
        $this->assertSame('anchored_cycle_seconds_half_up', $invoice->plan_snapshot['proration']['policy']);
        $this->assertSame(BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR, $invoice->plan_snapshot['policy_version']);
    }

    public function test_duplicate_invoice_prevention_and_idempotent_reissuance(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);

        $business = $this->monthlyBusiness('idempotent-v2', 'Asia/Karachi');
        $version = $this->version($this->plan('IdempotentPlan'), 499900);

        $startedAt = CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi');
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $startedAt);

        $invoiceService = app(SubscriptionInvoiceService::class);
        $firstInvoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        // Re-issuing initial invoice returns the identical existing invoice without creating duplicates
        $reissued = $invoiceService->issueInitial($sub->fresh(), CarbonImmutable::parse('2026-10-12 00:00:00 Asia/Karachi'));
        $this->assertSame($firstInvoice->id, $reissued->id);
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame(499900, $reissued->final_payable_minor);
    }

    public function test_trial_access_is_free_and_paid_access_requires_fully_verified_settlement(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        config(['subscription_billing.payment_proof_disk' => 'local']);
        Storage::fake('local');

        $business = $this->monthlyBusiness('prepaid-access', 'Asia/Karachi');
        $version = $this->version($this->plan('AccessPlan'), 499900);
        $policy = app(BusinessServiceAccessPolicy::class);

        $startedAt = CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi');
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $startedAt);
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        // 1. During trial (Oct 15): free operational access allowed
        $trialTime = CarbonImmutable::parse('2026-10-15 12:00:00 Asia/Karachi');
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $trialTime)['allowed']);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $trialTime)['allowed']);

        // 2. At trial expiry (Oct 24 00:00:00): unpaid invoice blocks paid operational access
        $expiryTime = CarbonImmutable::parse('2026-10-24 00:00:00 Asia/Karachi');
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $expiryTime)['allowed']);
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $expiryTime)['allowed']);

        // 3. Submitting payment with proof (pending verification): still not granted until verified
        $this->receivingAccount();
        $receivingAccount = app(CommercialReceivingAccountService::class)->getActiveSnapshot()[0];
        $paymentService = app(SubscriptionPaymentService::class);
        $proofService = app(SubscriptionPaymentProofService::class);

        $user = User::factory()->create();
        $payment = $paymentService->submit(
            $business->id,
            [
                'amount_minor' => 499900,
                'currency' => 'PKR',
                'payment_method' => 'bank_transfer',
                'external_reference' => 'TXN-OCT-24',
                'idempotency_key' => 'oct-24-pay',
            ],
            $user->id
        );
        $file = UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
        $proofService->upload($business, $payment->id, $file, $user->id);

        // Pending proof does NOT grant access
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $expiryTime)['allowed']);

        // 4. SuperAdmin verifies actual funds -> exact full invoice settled -> paid access active through Nov 24
        $admin = User::factory()->create();
        CarbonImmutable::setTestNow($expiryTime);
        try {
            $paymentService->verify(
                $payment->id,
                [['invoice_id' => $invoice->id, 'amount_minor' => 499900]],
                $admin->id
            );
        } finally {
            CarbonImmutable::setTestNow();
        }

        $invoice->refresh();
        $this->assertSame(0, $invoice->outstanding_minor);
        $this->assertSame('paid', $invoice->collection_status);

        // Operational access is now granted
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $expiryTime)['allowed']);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $expiryTime)['allowed']);

        // Active throughout the paid period
        $midPaid = CarbonImmutable::parse('2026-11-10 12:00:00 Asia/Karachi');
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $midPaid)['allowed']);

        // 5. After Nov 24 00:00:00: access requires renewal invoice settlement
        $afterPeriodEnd = CarbonImmutable::parse('2026-11-24 00:00:00 Asia/Karachi');
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $afterPeriodEnd)['allowed']);
    }

    public function test_ppo_contracts_and_accounting_remain_strictly_isolated(): void
    {
        $business = $this->business('ppo-isolated');
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::parse('2026-01-01 UTC'),
            'PPO Isolation Test'
        );

        // Monthly trial cannot be started without monthly contract
        $version = $this->version($this->plan('MonthlyPlan'), 499900);
        try {
            app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-10 UTC'));
            $this->fail('Starting monthly subscription on PPO contract must fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('MONTHLY_CONTRACT_REQUIRED', $e->getMessage());
        }

        $this->assertSame(0, BusinessSubscription::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $business->id)->count());
    }

    public function test_bidirectional_policy_preservation_across_global_config_changes(): void
    {
        // 1. Create a v1 subscription while global config is v1
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR]);
        $businessV1 = $this->monthlyBusiness('v1-sub', 'Asia/Karachi');
        $version = $this->version($this->plan('BidirectionalPlan'), 499900);
        $startedAtV1 = CarbonImmutable::parse('2026-01-30 20:00:00 UTC');
        $subV1 = app(BusinessSubscriptionService::class)->startTrial($businessV1->id, $version->id, $startedAtV1);

        // 2. Switch global config to v2
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);

        // Create a v2 subscription while global config is v2
        $businessV2 = $this->monthlyBusiness('v2-sub', 'Asia/Karachi');
        $startedAtV2 = CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi');
        $subV2 = app(BusinessSubscriptionService::class)->startTrial($businessV2->id, $version->id, $startedAtV2);

        // 3. Switch global config back to v1
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR]);

        // Issue renewal for v1 subscription while global config is v2 -> preserves v1 policy
        $invoiceService = app(SubscriptionInvoiceService::class);
        $invoiceV1 = SubscriptionInvoice::query()->where('subscription_id', $subV1->id)->sole();
        $invoiceV1->update(['outstanding_minor' => 0, 'settled_minor' => $invoiceV1->amount_minor, 'collection_status' => 'paid']);
        $subV1->update(['status' => 'active']);
        $dueAtV1 = CarbonImmutable::instance($subV1->current_period_end);
        $expectedEndV1 = app(CalendarBillingAnchor::class)->nextBoundary($dueAtV1, (int) $subV1->billing_anchor_day, 'Asia/Karachi');
        $renewalV1 = $invoiceService->issueRenewal($subV1, $dueAtV1->subDays(2), $expectedEndV1);

        $this->assertSame(BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR, $renewalV1->plan_snapshot['policy_version']);

        // Issue renewal for v2 subscription while global config is v1 -> preserves v2 policy!
        $invoiceV2 = SubscriptionInvoice::query()->where('subscription_id', $subV2->id)->sole();
        $invoiceV2->update(['outstanding_minor' => 0, 'settled_minor' => $invoiceV2->amount_minor, 'collection_status' => 'paid']);
        $subV2->update(['status' => 'active']);
        $dueAtV2 = CarbonImmutable::instance($subV2->current_period_end);
        $expectedEndV2 = app(CalendarBillingAnchor::class)->nextBoundary($dueAtV2, (int) $subV2->billing_anchor_day, 'Asia/Karachi');
        $renewalV2 = $invoiceService->issueRenewal($subV2, $dueAtV2->subDays(2), $expectedEndV2);

        $this->assertSame(BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR, $renewalV2->plan_snapshot['policy_version']);
    }

    public function test_unknown_and_ambiguous_historical_policy_fails_safely(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $business = $this->monthlyBusiness('unknown-policy', 'Asia/Karachi');
        $version = $this->version($this->plan('CorruptPlan'), 499900);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));

        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();
        $snapshot = $invoice->plan_snapshot;
        $snapshot['policy_version'] = 'invalid_future_policy';
        DB::table('subscription_invoices')->where('id', $invoice->id)->update(['plan_snapshot' => json_encode($snapshot)]);

        $invoiceService = app(SubscriptionInvoiceService::class);
        try {
            $invoiceService->resolvePolicyVersion($sub->fresh());
            $this->fail('Unknown policy version must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('POLICY_UNKNOWN', $e->getMessage());
        }

        // Test ambiguous (missing policy_version and missing proration.policy)
        unset($snapshot['policy_version']);
        unset($snapshot['proration']['policy']);
        DB::table('subscription_invoices')->where('id', $invoice->id)->update(['plan_snapshot' => json_encode($snapshot)]);

        try {
            $invoiceService->resolvePolicyVersion($sub->fresh());
            $this->fail('Ambiguous policy must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('POLICY_AMBIGUOUS', $e->getMessage());
        }
    }

    public function test_late_payment_reanchors_subscription_and_supersedes_unpaid_invoice(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('late-journey', 'Asia/Karachi');
        $plan = $this->plan('BasicLate');
        $version = $this->version($plan, 499900);

        $startedAt = CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi');
        $subService = app(BusinessSubscriptionService::class);
        $sub = $subService->startTrial($business->id, $version->id, $startedAt);

        $originalInvoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();
        $this->assertSame('2026-10-24 00:00:00', $originalInvoice->period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-24 00:00:00', $originalInvoice->period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame(499900, $originalInvoice->outstanding_minor);

        // Gap: Oct 24 arrives, invoice unpaid. Operational access is blocked.
        $accessPolicy = app(BusinessServiceAccessPolicy::class);
        $gapTime = CarbonImmutable::parse('2026-10-25 12:00:00 Asia/Karachi');
        $this->assertFalse($accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $gapTime)['allowed']);

        // User submits payment on Oct 26
        $verifiedAt = CarbonImmutable::parse('2026-10-26 14:00:00 Asia/Karachi');
        $paymentService = app(SubscriptionPaymentService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 499900,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'TXN-LATE-123',
        ], $user->id);

        $this->attachProof($business, $payment->id, $user->id);

        // SuperAdmin verifies payment at verifiedAt time
        \Carbon\Carbon::setTestNow($verifiedAt);
        $verifiedPayment = $paymentService->verify($payment->id, [
            ['invoice_id' => $originalInvoice->id, 'amount_minor' => 499900],
        ], $admin->id);

        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $verifiedPayment->status);

        // 1. Original invoice is now superseded with 0 outstanding balance
        $freshOriginal = $originalInvoice->fresh();
        $this->assertSame('superseded', $freshOriginal->invoice_status);
        $this->assertSame('superseded', $freshOriginal->collection_status);
        $this->assertSame(0, $freshOriginal->outstanding_minor);
        $this->assertSame(0, $freshOriginal->settled_minor);
        $this->assertSame(499900, $freshOriginal->amount_minor); // frozen original snapshot intact

        // 2. Replacement invoice exists for Oct 26 - Nov 26 and is fully settled
        $replacementInvoice = SubscriptionInvoice::query()
            ->where('subscription_id', $sub->id)
            ->where('invoice_status', 'finalized')
            ->sole();

        $this->assertSame('2026-10-26 14:00:00', $replacementInvoice->period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-26 14:00:00', $replacementInvoice->period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame(499900, $replacementInvoice->amount_minor);
        $this->assertSame(499900, $replacementInvoice->settled_minor);
        $this->assertSame(0, $replacementInvoice->outstanding_minor);
        $this->assertSame('paid', $replacementInvoice->collection_status);
        $this->assertSame($originalInvoice->id, $replacementInvoice->plan_snapshot['supersedes_invoice_id']);

        // 3. Subscription reanchored to 26th
        $freshSub = $sub->fresh();
        $this->assertSame(26, $freshSub->billing_anchor_day);
        $this->assertSame('2026-10-26 14:00:00', $freshSub->current_period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-26 14:00:00', $freshSub->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        // 4. Access check: Oct 25 (gap) is still false, Oct 27 (paid term) is true
        $this->assertFalse($accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $gapTime)['allowed']);
        $coveredTime = CarbonImmutable::parse('2026-10-27 10:00:00 Asia/Karachi');
        $this->assertTrue($accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $coveredTime)['allowed']);

        // 5. Subsequent renewal will be anchored to Nov 26 14:00:00
        $dueAt = CarbonImmutable::instance($freshSub->current_period_end);
        $expectedRenewalEnd = app(CalendarBillingAnchor::class)->nextBoundary($dueAt, 26, 'Asia/Karachi');
        $renewalInvoice = app(SubscriptionInvoiceService::class)->issueRenewal($freshSub, $dueAt->subDays(2), $expectedRenewalEnd, $admin->id);

        $this->assertSame('2026-11-26 14:00:00', $renewalInvoice->period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-26 14:00:00', $renewalInvoice->period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        // Audit trails check
        $this->assertTrue(SubscriptionAuditRecord::where('event_type', 'subscription_invoice_superseded')->exists());
        $this->assertTrue(SubscriptionAuditRecord::where('event_type', 'subscription_reanchored_late_payment')->exists());
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_on_time_payment_verified_before_due_preserves_original_period_boundaries(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('ontime-journey', 'Asia/Karachi');
        $plan = $this->plan('BasicOnTime');
        $version = $this->version($plan, 499900);

        $startedAt = CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi');
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $startedAt);

        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        // User submits payment on Oct 20 (before Oct 24 trial end)
        $paymentService = app(SubscriptionPaymentService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 499900,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], $user->id);

        $this->attachProof($business, $payment->id, $user->id);

        // Verification happens on Oct 20 (before period start)
        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-10-20 12:00:00 Asia/Karachi'));
        $paymentService->verify($payment->id, [
            ['invoice_id' => $invoice->id, 'amount_minor' => 499900],
        ], $admin->id);

        // Original invoice is settled directly without supersession
        $freshInvoice = $invoice->fresh();
        $this->assertSame('finalized', $freshInvoice->invoice_status);
        $this->assertSame('paid', $freshInvoice->collection_status);
        $this->assertSame('2026-10-24 00:00:00', $freshInvoice->period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-24 00:00:00', $freshInvoice->period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        // Subscription anchor day remains 24
        $this->assertSame(24, $sub->fresh()->billing_anchor_day);
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_unsafe_late_payment_throws_financial_exception_and_prevents_corrupt_reanchoring(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('partial-journey', 'Asia/Karachi');
        $version = $this->version($this->plan('BasicPartial'), 499900);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        // 1. Partial payment late payment: Rs 2,000 paid late on Oct 26
        $paymentService = app(SubscriptionPaymentService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 200000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], $user->id);

        $this->attachProof($business, $payment->id, $user->id);

        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-10-26 14:00:00 Asia/Karachi'));
        try {
            $paymentService->verify($payment->id, [
                ['invoice_id' => $invoice->id, 'amount_minor' => 200000],
            ], $admin->id);
            $this->fail('Partial late payment on v2 full-month subscription must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE', $e->getMessage());
        }

        // Invoice remains finalized and uncorrupted
        $freshInvoice = $invoice->fresh();
        $this->assertSame('finalized', $freshInvoice->invoice_status);
        $this->assertSame('unpaid', $freshInvoice->collection_status);
        $this->assertSame(0, $freshInvoice->settled_minor);
        $this->assertSame(499900, $freshInvoice->outstanding_minor);

        // Subscription anchor day remains 24
        $this->assertSame(24, $sub->fresh()->billing_anchor_day);

        // 2. Conflicting multiple pending payments throw financial exception
        $payment2 = $paymentService->submit($business->id, [
            'amount_minor' => 499900,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], $user->id);
        $this->attachProof($business, $payment2->id, $user->id);

        try {
            $paymentService->verify($payment2->id, [
                ['invoice_id' => $invoice->id, 'amount_minor' => 499900],
            ], $admin->id);
            $this->fail('Late payment with multiple pending claims must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE', $e->getMessage());
            $this->assertStringContainsString('Other pending payments create an ambiguous allocation', $e->getMessage());
        }

        \Carbon\Carbon::setTestNow(null);
    }

    public function test_duplicate_verification_is_idempotent_with_original_and_replacement_invoice_id(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('idempotent-journey', 'Asia/Karachi');
        $version = $this->version($this->plan('BasicIdempotent'), 499900);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $originalInvoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        $paymentService = app(SubscriptionPaymentService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 499900,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], $user->id);

        $this->attachProof($business, $payment->id, $user->id);

        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-10-26 14:00:00 Asia/Karachi'));
        $paymentService->verify($payment->id, [['invoice_id' => $originalInvoice->id, 'amount_minor' => 499900]], $admin->id);

        $replacementInvoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('invoice_status', 'finalized')->sole();

        // 1. Replay using the REPLACEMENT invoice ID: succeeds idempotently
        $verifiedWithReplacement = $paymentService->verify($payment->id, [['invoice_id' => $replacementInvoice->id, 'amount_minor' => 499900]], $admin->id);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $verifiedWithReplacement->status);

        // 2. Replay using the ORIGINAL invoice ID (network retry of initial verification call): succeeds idempotently!
        $verifiedWithOriginal = $paymentService->verify($payment->id, [['invoice_id' => $originalInvoice->id, 'amount_minor' => 499900]], $admin->id);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $verifiedWithOriginal->status);

        // 3. Replay with conflict (wrong amount or wrong invoice) throws conflict exception
        try {
            $paymentService->verify($payment->id, [['invoice_id' => $originalInvoice->id, 'amount_minor' => 100000]], $admin->id);
            $this->fail('Replay with conflicting intent must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_VERIFICATION_CONFLICT', $e->getMessage());
        }

        // Total invoices for subscription: exactly 2 (1 superseded, 1 replacement)
        $this->assertSame(2, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_payment_reversal_reopens_balance_and_recalculates_access(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('reversal-journey', 'Asia/Karachi');
        $version = $this->version($this->plan('BasicReversal'), 499900);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        $paymentService = app(SubscriptionPaymentService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 499900,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], $user->id);

        $this->attachProof($business, $payment->id, $user->id);

        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-10-26 14:00:00 Asia/Karachi'));
        $paymentService->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => 499900]], $admin->id);

        $accessPolicy = app(BusinessServiceAccessPolicy::class);
        $coveredTime = CarbonImmutable::parse('2026-10-27 10:00:00 Asia/Karachi');
        $this->assertTrue($accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $coveredTime)['allowed']);

        // Reverse payment
        $paymentService->reverse($payment->id, 'Bank chargeback / bounced cheque', $admin->id);

        $replacementInvoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('invoice_status', 'finalized')->sole();
        $this->assertSame(0, $replacementInvoice->settled_minor);
        $this->assertSame(499900, $replacementInvoice->outstanding_minor);
        $this->assertSame('unpaid', $replacementInvoice->collection_status);

        // Access is immediately revoked
        $this->assertFalse($accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $coveredTime)['allowed']);
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_superseded_invoice_immutability_and_settled_supersede_prevention(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('immutability-journey', 'Asia/Karachi');
        $version = $this->version($this->plan('BasicImmutable'), 499900);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();
        $admin = User::factory()->create(['is_superadmin' => true]);

        // 1. Modifying frozen amounts/dates on invoice throws
        try {
            $invoice->update(['amount_minor' => 100000]);
            $this->fail('Modifying amount_minor must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('FINANCIAL_SNAPSHOT_IMMUTABLE', $e->getMessage());
        }

        // 2. Modifying invoice_status to arbitrary string throws
        try {
            $invoice->fresh()->update(['invoice_status' => 'cancelled']);
            $this->fail('Modifying invoice_status to cancelled must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('FINANCIAL_SNAPSHOT_IMMUTABLE', $e->getMessage());
        }

        // 3. Settled invoice cannot be superseded
        $freshInvoice = $invoice->fresh();
        $freshInvoice->update(['settled_minor' => 100000, 'outstanding_minor' => 399900, 'collection_status' => 'partial']);
        try {
            app(SubscriptionInvoiceService::class)->supersedeForLateReanchor(
                $freshInvoice->fresh(),
                CarbonImmutable::parse('2026-10-26 14:00:00 UTC'),
                CarbonImmutable::parse('2026-11-26 14:00:00 UTC'),
                $admin->id,
                CarbonImmutable::parse('2026-10-26 14:00:00 UTC')
            );
            $this->fail('Superseding settled invoice must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SETTLED_CANNOT_SUPERSEDE', $e->getMessage());
        }
    }

    public function test_v1_subscription_does_not_reanchor_on_late_payment(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('v1-late-journey', 'Asia/Karachi');
        $version = $this->version($this->plan('BasicV1Late'), 499900);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        $paymentService = app(SubscriptionPaymentService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        $payment = $paymentService->submit($business->id, [
            'amount_minor' => $invoice->final_payable_minor,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], $user->id);

        $this->attachProof($business, $payment->id, $user->id);

        // Paid late on Oct 26
        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-10-26 14:00:00 Asia/Karachi'));
        $paymentService->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => $invoice->final_payable_minor]], $admin->id);

        // For v1: Original invoice is settled as-is; no supersession or reanchoring
        $freshInvoice = $invoice->fresh();
        $this->assertSame('finalized', $freshInvoice->invoice_status);
        $this->assertSame('paid', $freshInvoice->collection_status);
        $this->assertSame(10, $sub->fresh()->billing_anchor_day); // v1 retains signup anchor day 10
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_d104_authoritative_billing_status_dto_across_all_lifecycle_states(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('dto-lifecycle', 'Asia/Karachi');
        $plan = $this->plan('DTOPlan');
        $version = $this->version($plan, 499900);

        $readService = app(\App\Domain\SubscriptionBilling\SubscriptionBillingReadService::class);
        $paymentService = app(SubscriptionPaymentService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        // State 1: FREE_TRIAL (Day 1: Oct 10, trial active, initial invoice issued for Oct 24 due date)
        $trialStart = CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi');
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, $trialStart);
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        // During free trial on Day 5 (Oct 15):
        // Note: the invoice is upcoming for Oct 24, so due_today is 0, upcoming is 499900
        $tOct15 = CarbonImmutable::parse('2026-10-15 12:00:00 Asia/Karachi');
        $statusOct15 = $readService->resolveBillingStatus($business, $tOct15);
        $this->assertSame(\App\Domain\SubscriptionBilling\MonthlyBillingStatusDto::STATE_UPCOMING, $statusOct15->state);
        $this->assertFalse($statusOct15->isRestricted);
        $this->assertSame(0, $statusOct15->dueTodayMinor);
        $this->assertSame(499900, $statusOct15->upcomingMinor);
        $this->assertSame(499900, $statusOct15->outstandingMinor);
        $this->assertSame(0, $statusOct15->collectedMinor);
        $this->assertStringContainsString('Next payment: PKR 4,999 due 24 Oct', $statusOct15->stateLabel);

        // State 2: AWAITING_VERIFICATION (Day 10: Oct 20, owner submits payment receipt)
        $tOct20 = CarbonImmutable::parse('2026-10-20 12:00:00 Asia/Karachi');
        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 499900,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'TXN-DTO-1',
        ], $user->id);
        $this->attachProof($business, $payment->id, $user->id);

        $statusOct20 = $readService->resolveBillingStatus($business, $tOct20);
        $this->assertSame(\App\Domain\SubscriptionBilling\MonthlyBillingStatusDto::STATE_AWAITING_VERIFICATION, $statusOct20->state);
        $this->assertSame(0, $statusOct20->collectedMinor); // Pending proof is NEVER counted as collected!
        $this->assertSame(499900, $statusOct20->outstandingMinor);
        $this->assertNotNull($statusOct20->pendingPayment);
        $this->assertSame($payment->id, $statusOct20->pendingPayment['id']);

        // State 3: PAID (Day 10: Oct 20, SuperAdmin confirms funds before trial end)
        \Carbon\Carbon::setTestNow($tOct20);
        $paymentService->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => 499900]], $admin->id);
        \Carbon\Carbon::setTestNow(null);

        // When verified before trial end: paid through Nov 24
        $statusPaid = $readService->resolveBillingStatus($business, $tOct20);
        $this->assertSame(\App\Domain\SubscriptionBilling\MonthlyBillingStatusDto::STATE_PAID, $statusPaid->state);
        $this->assertSame(499900, $statusPaid->collectedMinor);
        $this->assertSame(0, $statusPaid->outstandingMinor);
        $this->assertSame(0, $statusPaid->dueTodayMinor);
        $this->assertSame(0, $statusPaid->upcomingMinor);
        $this->assertNull($statusPaid->pendingPayment);

        // Active throughout paid period (Nov 10)
        $tNov10 = CarbonImmutable::parse('2026-11-10 12:00:00 Asia/Karachi');
        $statusNov10 = $readService->resolveBillingStatus($business, $tNov10);
        $this->assertSame(\App\Domain\SubscriptionBilling\MonthlyBillingStatusDto::STATE_PAID, $statusNov10->state);
        $this->assertFalse($statusNov10->isRestricted);

        // State 4: RESTRICTED / OVERDUE after paid period expires without renewal settlement (Nov 25)
        $tNov25 = CarbonImmutable::parse('2026-11-25 12:00:00 Asia/Karachi');
        $statusNov25 = $readService->resolveBillingStatus($business, $tNov25);
        $this->assertTrue($statusNov25->isRestricted);
        $this->assertSame(\App\Domain\SubscriptionBilling\MonthlyBillingStatusDto::STATE_RESTRICTED, $statusNov25->state);

        // State 5: Payment Reversal reopens outstanding balance and updates DTO immediately
        \Carbon\Carbon::setTestNow($tOct20);
        $paymentService->reverse($payment->id, 'Bounced payment', $admin->id);
        \Carbon\Carbon::setTestNow(null);

        $statusReversed = $readService->resolveBillingStatus($business, $tNov10);
        $this->assertTrue($statusReversed->isRestricted);
        $this->assertSame(\App\Domain\SubscriptionBilling\MonthlyBillingStatusDto::STATE_RESTRICTED, $statusReversed->state);
        $this->assertSame(0, $statusReversed->collectedMinor);
        $this->assertSame(499900, $statusReversed->outstandingMinor);
        $this->assertSame(499900, $statusReversed->dueTodayMinor);

        // State 6: Check tenantOverview endpoint returns enriched billing_status
        $overview = $readService->tenantOverview($business, $tNov10);
        $this->assertArrayHasKey('billing_status', $overview);
        $this->assertSame(\App\Domain\SubscriptionBilling\MonthlyBillingStatusDto::STATE_RESTRICTED, $overview['billing_status']['state']);
        $this->assertSame(499900, $overview['billing_status']['outstanding_minor']);
    }

    public function test_late_renewal_after_real_access_gap_reanchors_dates_and_renewal_schedule(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('late-renewal-gap', 'Asia/Karachi');
        $version = $this->version($this->plan('RenewalPlan'), 499900);
        $invoiceService = app(SubscriptionInvoiceService::class);
        $paymentService = app(SubscriptionPaymentService::class);
        $accessPolicy = app(BusinessServiceAccessPolicy::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        // 1. Initial trial and payment settled on time (Oct 10 - Nov 24)
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $initInvoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();
        $pay1 = $paymentService->submit($business->id, ['amount_minor' => 499900, 'currency' => 'PKR', 'payment_method' => 'bank_transfer'], $user->id);
        $this->attachProof($business, $pay1->id, $user->id);
        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-10-20 12:00:00 Asia/Karachi'));
        $paymentService->verify($pay1->id, [['invoice_id' => $initInvoice->id, 'amount_minor' => 499900]], $admin->id);

        // 2. Renewal scheduler issues renewal invoice 5 days before Nov 24
        $dueAt = CarbonImmutable::parse('2026-11-24 00:00:00 Asia/Karachi');
        $periodEnd = CarbonImmutable::parse('2026-12-24 00:00:00 Asia/Karachi');
        $renewalInvoice = $invoiceService->issueRenewal($sub->fresh(), $dueAt->subDays(5), $periodEnd, $admin->id);
        $this->assertSame('2026-11-24 00:00:00', $renewalInvoice->period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame(499900, $renewalInvoice->outstanding_minor);

        // 3. Gap: Nov 24 passes unpaid -> access is blocked on Nov 26
        $gapTime = CarbonImmutable::parse('2026-11-26 12:00:00 Asia/Karachi');
        $this->assertFalse($accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $gapTime)['allowed']);

        // 4. Owner pays late on Nov 28 14:00:00
        $pay2 = $paymentService->submit($business->id, ['amount_minor' => 499900, 'currency' => 'PKR', 'payment_method' => 'bank_transfer'], $user->id);
        $this->attachProof($business, $pay2->id, $user->id);
        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-11-28 14:00:00 Asia/Karachi'));
        $paymentService->verify($pay2->id, [['invoice_id' => $renewalInvoice->id, 'amount_minor' => 499900]], $admin->id);

        // 5. Original renewal invoice superseded; replacement issued for Nov 28 - Dec 28
        $this->assertSame('superseded', $renewalInvoice->fresh()->invoice_status);
        $this->assertSame(0, $renewalInvoice->fresh()->outstanding_minor);

        $replacement = SubscriptionInvoice::query()
            ->where('subscription_id', $sub->id)
            ->where('invoice_status', 'finalized')
            ->where('id', '!=', $initInvoice->id)
            ->sole();

        $this->assertSame('2026-11-28 14:00:00', $replacement->period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-28 14:00:00', $replacement->period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('paid', $replacement->collection_status);

        // Subscription reanchored to 28
        $freshSub = $sub->fresh();
        $this->assertSame(28, $freshSub->billing_anchor_day);
        $this->assertSame('2026-11-28 14:00:00', $freshSub->current_period_start->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-28 14:00:00', $freshSub->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        // Access restored for covered time (Nov 29)
        $this->assertTrue($accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, CarbonImmutable::parse('2026-11-29 10:00:00 Asia/Karachi'))['allowed']);
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_superseded_or_void_invoices_never_authorize_lifecycle_activation_advancement_or_access(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $business = $this->monthlyBusiness('negative-lifecycle', 'Asia/Karachi');
        $version = $this->version($this->plan('NegPlan'), 499900);
        $lifecycle = app(\App\Domain\SubscriptionBilling\SubscriptionLifecycleService::class);
        $accessPolicy = app(BusinessServiceAccessPolicy::class);

        // 1. Trial started Oct 10 -> ends Oct 24
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        // Simulate invoice being marked superseded (outstanding_minor = 0, but settled_minor = 0 and invoice_status = 'superseded')
        $invoice->update([
            'invoice_status' => 'superseded',
            'collection_status' => 'superseded',
            'outstanding_minor' => 0,
            'settled_minor' => 0,
        ]);

        // At Oct 24 00:00:01: evaluate lifecycle
        $at = CarbonImmutable::parse('2026-10-24 00:00:01 Asia/Karachi');
        $evaluated = $lifecycle->evaluate($sub->id, $at);

        // Must NOT transition to active; must enter grace_period / suspended because superseded invoice has zero paid settlement!
        $this->assertNotSame('active', $evaluated->status);
        $this->assertSame('grace_period', $evaluated->status);

        // Access policy must strictly deny operational access
        $this->assertFalse($accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $at)['allowed']);
    }

    public function test_full_transaction_rollback_when_allocation_or_verification_fails(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('rollback-journey', 'Asia/Karachi');
        $version = $this->version($this->plan('RollbackPlan'), 499900);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        $paymentService = app(SubscriptionPaymentService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Submit USD payment (mismatched with PKR invoice)
        $payment = $paymentService->submit($business->id, ['amount_minor' => 499900, 'currency' => 'USD', 'payment_method' => 'bank_transfer'], $user->id);
        $this->attachProof($business, $payment->id, $user->id);

        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-10-26 14:00:00 Asia/Karachi'));

        try {
            $paymentService->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => 499900]], $admin->id);
            $this->fail('Mismatched currency verification must fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('CURRENCY_MISMATCH', $e->getMessage());
        }

        // Entire transaction rolled back: original invoice is still finalized and unpaid, no replacement invoice created
        $this->assertSame('finalized', $invoice->fresh()->invoice_status);
        $this->assertSame('unpaid', $invoice->fresh()->collection_status);
        $this->assertSame(499900, $invoice->fresh()->outstanding_minor);
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame(24, $sub->fresh()->billing_anchor_day);
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_superseded_invoices_cannot_be_allocated_or_counted_in_receivables(): void
    {
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $this->receivingAccount();

        $business = $this->monthlyBusiness('guard-superseded', 'Asia/Karachi');
        $version = $this->version($this->plan('GuardPlan'), 499900);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-10-10 00:00:00 Asia/Karachi'));
        $originalInvoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();

        $paymentService = app(SubscriptionPaymentService::class);
        $readService = app(\App\Domain\SubscriptionBilling\SubscriptionBillingReadService::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Reanchor payment on Oct 26
        $payment1 = $paymentService->submit($business->id, ['amount_minor' => 499900, 'currency' => 'PKR', 'payment_method' => 'bank_transfer'], $user->id);
        $this->attachProof($business, $payment1->id, $user->id);
        \Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-10-26 14:00:00 Asia/Karachi'));
        $paymentService->verify($payment1->id, [['invoice_id' => $originalInvoice->id, 'amount_minor' => 499900]], $admin->id);

        $freshOriginal = $originalInvoice->fresh();
        $this->assertSame('superseded', $freshOriginal->invoice_status);
        $this->assertSame(0, $freshOriginal->outstanding_minor);

        // Attempting to verify a new payment pointing directly to the superseded invoice must fail
        $payment2 = $paymentService->submit($business->id, ['amount_minor' => 499900, 'currency' => 'PKR', 'payment_method' => 'bank_transfer'], $user->id);
        $this->attachProof($business, $payment2->id, $user->id);

        try {
            $paymentService->verify($payment2->id, [['invoice_id' => $originalInvoice->id, 'amount_minor' => 499900]], $admin->id);
            $this->fail('Allocating to superseded invoice must throw LogicException');
        } catch (LogicException $e) {
            $this->assertTrue(
                str_contains($e->getMessage(), 'Target invoice is not finalized') ||
                str_contains($e->getMessage(), 'SUBSCRIPTION_PAYMENT_REQUIRES_FINALIZED')
            );
        }

        // Admin overview receivables excludes superseded invoices
        $overview = $readService->adminOverview();
        $this->assertSame(0, $overview['unpaid_invoices']);
        \Carbon\Carbon::setTestNow(null);
    }

    public function test_legacy_v1_non_midnight_signup_anchors_to_local_midnight_while_v2_preserves_time(): void
    {
        $plan = $this->plan('ComparePlan');
        $version = $this->version($plan, 499900);
        $service = app(BusinessSubscriptionService::class);

        // 1. V1 Policy: non-midnight signup (March 10 14:30:00 PKT)
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR]);
        $b1 = $this->monthlyBusiness('legacy-v1-compare', 'Asia/Karachi');
        $sub1 = $service->startTrial($b1->id, $version->id, CarbonImmutable::parse('2026-03-10 14:30:00 Asia/Karachi'));

        // V1 trial ends exactly 14 days later at 14:30:00 PKT
        $this->assertSame('2026-03-24 14:30:00', $sub1->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        // V1 anchor day is signup day (10)
        $this->assertSame(10, $sub1->billing_anchor_day);
        // V1 period end anchors to local MIDNIGHT (00:00:00 PKT)
        $this->assertSame('2026-04-10 00:00:00', $sub1->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        $inv1 = SubscriptionInvoice::query()->where('subscription_id', $sub1->id)->sole();
        // V1 invoice is prorated
        $this->assertLessThan(499900, $inv1->amount_minor);
        $this->assertSame('anchored_cycle_seconds_half_up', $inv1->plan_snapshot['proration']['policy']);

        // 2. V2 Policy: non-midnight signup (March 10 14:30:00 PKT)
        config(['subscription_billing.policy_version' => BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR]);
        $b2 = $this->monthlyBusiness('v2-compare', 'Asia/Karachi');
        $sub2 = $service->startTrial($b2->id, $version->id, CarbonImmutable::parse('2026-03-10 14:30:00 Asia/Karachi'));

        // V2 trial ends at 14:30:00 PKT
        $this->assertSame('2026-03-24 14:30:00', $sub2->trial_ends_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));
        // V2 anchor day is trial end day (24)
        $this->assertSame(24, $sub2->billing_anchor_day);
        // V2 period end preserves full-month time of day (14:30:00 PKT)
        $this->assertSame('2026-04-24 14:30:00', $sub2->current_period_end->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'));

        $inv2 = SubscriptionInvoice::query()->where('subscription_id', $sub2->id)->sole();
        // V2 invoice is exact full price
        $this->assertSame(499900, $inv2->amount_minor);
        $this->assertSame('full_calendar_month', $inv2->plan_snapshot['proration']['policy']);
    }

    public function test_v2_dst_boundary_and_month_end_anchor_preservation(): void
    {
        $anchor = app(CalendarBillingAnchor::class);

        // Test DST boundary transition in America/New_York (Spring forward March 2026, Fall back Nov 2026)
        $tz = 'America/New_York';
        $start = CarbonImmutable::parse('2026-02-15 14:00:00 America/New_York');
        $boundaryMarch = $anchor->nextBoundary($start, 15, $tz, true);
        $this->assertSame('2026-03-15 14:00:00', $boundaryMarch->setTimezone($tz)->format('Y-m-d H:i:s'));

        $boundaryApril = $anchor->nextBoundary($boundaryMarch, 15, $tz, true);
        $this->assertSame('2026-04-15 14:00:00', $boundaryApril->setTimezone($tz)->format('Y-m-d H:i:s'));

        // Test month-end clipping across leap and non-leap years
        $jan31 = CarbonImmutable::parse('2026-01-31 15:45:00 UTC');
        $febEnd = $anchor->nextBoundary($jan31, 31, 'UTC', true);
        $this->assertSame('2026-02-28 15:45:00', $febEnd->format('Y-m-d H:i:s'));

        // Subsequent anchor returns to 31st in March without cumulative loss
        $marchEnd = $anchor->nextBoundary($febEnd, 31, 'UTC', true);
        $this->assertSame('2026-03-31 15:45:00', $marchEnd->format('Y-m-d H:i:s'));
    }

    private function attachProof(Business $business, string $paymentId, string $userId): void
    {
        Storage::fake('private_proofs');
        $file = UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
        app(SubscriptionPaymentProofService::class)->upload($business, $paymentId, $file, $userId);
    }

    private function plan(string $name): Plan
    {
        return Plan::create([
            'id' => 'plan-'.uniqid(),
            'name' => $name,
            'slug' => 'slug-'.uniqid(),
            'price_monthly' => 0,
            'price_yearly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => ['orders' => true],
        ]);
    }

    private function terms(int $price): array
    {
        return [
            'price_minor' => $price,
            'currency' => 'PKR',
            'staff_limit' => 5,
            'features_snapshot' => ['orders' => true, 'ai' => true],
        ];
    }

    private function version(Plan $plan, int $price, ?CarbonImmutable $effectiveFrom = null): \App\Models\SubscriptionPlanVersion
    {
        return app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            $this->terms($price),
            $effectiveFrom ?: CarbonImmutable::parse('2026-01-01 UTC'),
            'Test version'
        );
    }

    private function business(string $suffix, string $timezone = 'Asia/Karachi'): Business
    {
        return Business::create([
            'name' => 'Monthly '.$suffix,
            'slug' => 'monthly-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => $timezone,
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
    }

    private function monthlyBusiness(string $suffix, string $timezone = 'Asia/Karachi'): Business
    {
        $b = $this->business($suffix, $timezone);
        $this->monthlyContract($b, CarbonImmutable::parse('2026-01-01 UTC'));
        return $b;
    }

    private function monthlyContract(Business $business, CarbonImmutable $from): void
    {
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            $from,
            'Monthly test fixture'
        );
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
