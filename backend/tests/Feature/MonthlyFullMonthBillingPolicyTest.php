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
        $paymentService->verify(
            $payment->id,
            [['invoice_id' => $invoice->id, 'amount_minor' => 499900]],
            $admin->id
        );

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
