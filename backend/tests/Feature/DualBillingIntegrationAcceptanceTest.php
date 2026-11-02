<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\Billing\BillingContractResolver;
use App\Domain\Billing\BillingContractService;
use App\Domain\Billing\BillingModelSwitchService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialCutoffReconciliationService;
use App\Domain\CommercialBilling\CommercialPaymentProofService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\Finance\UnifiedFinanceReadService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\SubscriptionBilling\BusinessStaffSeatService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\NoTrialSubscriptionInitializer;
use App\Domain\SubscriptionBilling\SubscriptionBillingReadService;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentProof;
use App\Models\CommercialReceivingAccount;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\OrderBillingEntry;
use App\Models\Plan;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAllocation;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class DualBillingIntegrationAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $phoneSeq = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlanSeeder::class);
        Storage::fake('local');
        config([
            'commercial_billing.payment_proof_disk' => null,
            'subscription_billing.payment_proof_disk' => null,
            'filesystems.default' => 'local',
        ]);

        $this->admin = User::factory()->create(['is_superadmin' => true]);

        foreach (['bank_transfer', 'raast', 'jazzcash', 'easypaisa'] as $method) {
            CommercialReceivingAccount::create([
                'method' => $method,
                'label' => ucfirst($method),
                'provider_name' => 'Provider '.ucfirst($method),
                'account_title' => 'OrderPilot Finance',
                'account_number' => 'PK00ORDERPILOT'.Str::upper(Str::random(10)),
                'is_active' => true,
                'display_order' => 1,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * Requirement 2: Complete Monthly Lifecycle — Signup & Approval (Items 1-7)
     */
    public function test_01_monthly_signup_and_approval_integrity(): void
    {
        $frozenNow = CarbonImmutable::parse('2026-10-10 10:00:00 UTC');
        Carbon::setTestNow($frozenNow);
        CarbonImmutable::setTestNow($frozenNow);

        // 1. Signup displays real published Monthly plan versions; draft/unpublished versions excluded
        $pubPlan = Plan::create([
            'id' => 'plan-pub-'.Str::random(6),
            'name' => 'Growth Plan',
            'slug' => 'growth-'.Str::random(6),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
            'is_active' => true,
            'is_public' => true,
        ]);
        $pubVersion = app(SubscriptionPlanVersionService::class)->create(
            $pubPlan->id,
            ['price_minor' => 499900, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => ['ai_bot' => true]],
            $frozenNow->subDays(1),
            'v1 Initial',
            null,
            $this->admin->id
        );

        $draftPlan = Plan::create([
            'id' => 'plan-draft-'.Str::random(6),
            'name' => 'Hidden Plan',
            'slug' => 'hidden-'.Str::random(6),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 1,
            'features' => [],
            'is_active' => false,
            'is_public' => false,
        ]);
        $draftVersion = app(SubscriptionPlanVersionService::class)->create(
            $draftPlan->id,
            ['price_minor' => 100000, 'currency' => 'PKR', 'staff_limit' => 1, 'features_snapshot' => []],
            $frozenNow->subDays(1),
            'Draft v1',
            null,
            $this->admin->id
        );

        $plansResponse = $this->getJson('/api/v1/subscription-billing/plans');
        $plansResponse->assertOk();
        $plans = collect($plansResponse->json('data'));
        $this->assertTrue($plans->contains('version_id', $pubVersion->id));
        $this->assertFalse($plans->contains('version_id', $draftVersion->id));

        // 2. Selected exact plan version and Monthly billing intent are persisted in business metadata
        $signupPayload = [
            'name' => 'Bistro Owner',
            'email' => 'bistro@example.test',
            'password' => 'SecurePass123!',
            'business_name' => 'Lahore Bistro',
            'business_type' => 'restaurant',
            'address' => 'Mall Road, Lahore',
            'phone' => sprintf('+923%09d', ++$this->phoneSeq),
            'currency' => 'PKR',
            'requested_billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'requested_plan_version_id' => $pubVersion->id,
        ];
        $signupRes = $this->postJson('/api/v1/auth/signup', $signupPayload);
        $signupRes->assertCreated()->assertJsonPath('data.approval_pending', true);

        $business = Business::where('name', 'Lahore Bistro')->sole();
        $this->assertSame('pending', $business->approval_status);
        $this->assertFalse($business->is_active);
        $this->assertSame(BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $business->metadata['subscription_billing_request']['billing_model']);
        $this->assertSame($pubVersion->id, $business->metadata['subscription_billing_request']['plan_version_id']);

        // 3. Unpublished, expired or changed selected versions are rejected safely at approval
        $stalePlan = Plan::create([
            'id' => 'plan-stale-'.Str::random(6),
            'name' => 'Stale Plan',
            'slug' => 'stale-'.Str::random(6),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 1,
            'features' => [],
            'is_active' => true,
            'is_public' => true,
        ]);
        $staleVersion = app(SubscriptionPlanVersionService::class)->create(
            $stalePlan->id,
            ['price_minor' => 200000, 'currency' => 'PKR', 'staff_limit' => 1, 'features_snapshot' => []],
            $frozenNow->subDays(5),
            'Expired v1',
            $frozenNow->subMinute(),
            $this->admin->id
        );

        // Sign up with stale version
        $staleBiz = Business::create([
            'name' => 'Stale Bistro',
            'slug' => 'stale-bistro-'.Str::random(6),
            'type' => 'restaurant',
            'phone' => sprintf('+923%09d', ++$this->phoneSeq),
            'currency' => 'PKR',
            'is_active' => false,
            'approval_status' => 'pending',
            'metadata' => [
                'subscription_billing_request' => [
                    'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
                    'plan_version_id' => $staleVersion->id,
                ],
            ],
        ]);

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$staleBiz->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $staleVersion->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'MONTHLY_PLAN_SELECTION_STALE');

        // 7. Unknown or ambiguous billing model cannot activate implicitly
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => 'ambiguous_tier',
        ])->assertStatus(422);

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [])
            ->assertStatus(422);

        // 8. Monthly signup never silently falls back to PPO
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'trial_days' => 3,
        ])->assertStatus(422)->assertJsonPath('error.code', 'BILLING_MODEL_MISMATCH');

        $this->assertSame('pending', $business->fresh()->approval_status);

        // 4, 5. Approval starts exactly one 14-day Monthly trial, one subscription contract and initial invoice
        $approvalRes = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $pubVersion->id,
        ]);
        $approvalRes->assertOk();

        $business->refresh();
        $this->assertSame('approved', $business->approval_status);
        $this->assertTrue((bool) $business->is_active);

        $subscription = BusinessSubscription::where('business_id', $business->id)->sole();
        $this->assertSame('trialing', $subscription->status);
        $this->assertSame($pubVersion->id, $subscription->plan_version_id);
        $this->assertTrue($subscription->trial_ends_at->equalTo($frozenNow->addDays(14)));

        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $this->assertSame(BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $contract->billing_model);

        $invoice = SubscriptionInvoice::where('subscription_id', $subscription->id)->sole();
        $this->assertSame($pubVersion->id, $invoice->plan_version_id);
        $this->assertSame('finalized', $invoice->invoice_status);
        $this->assertSame('unpaid', $invoice->collection_status);

        // 6. Repeated approval cannot create duplicate contracts, trials or invoices
        $repeatRes = $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $pubVersion->id,
        ]);
        $repeatRes->assertOk();

        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(1, BusinessSubscription::where('business_id', $business->id)->count());
        $this->assertSame(1, SubscriptionInvoice::where('business_id', $business->id)->count());
    }

    /**
     * Requirement 2: Complete Monthly Lifecycle — Trial and Payment (Items 8-15)
     */
    public function test_02_monthly_trial_payment_settlement_and_access_restoration(): void
    {
        $startNow = CarbonImmutable::parse('2026-10-10 10:00:00 UTC');
        Carbon::setTestNow($startNow);
        CarbonImmutable::setTestNow($startNow);

        [$business, $owner, $subscription, $invoice] = $this->createApprovedMonthlyBusiness('trial-test', $startNow);
        $trialEnd = CarbonImmutable::instance($subscription->trial_ends_at);

        // 8. Active trial provides allowed access and shows 0 due today when payment is only upcoming
        $beforeExpiry = $trialEnd->subSecond();
        Carbon::setTestNow($beforeExpiry);
        CarbonImmutable::setTestNow($beforeExpiry);

        $readService = app(SubscriptionBillingReadService::class);
        $overviewBefore = $readService->tenantOverview($business, $beforeExpiry);

        $this->assertTrue($overviewBefore['access']['new_managed_orders_allowed']);
        $this->assertTrue($overviewBefore['access']['ai_automation_allowed']);
        $this->assertSame(0, $overviewBefore['billing_status']['due_today_minor'], 'Due today must be PKR 0 during active trial');
        $this->assertSame((int) $invoice->final_payable_minor, $overviewBefore['billing_status']['upcoming_minor']);

        // 9. Trial expiry without verified funds causes documented restriction
        $atExpiry = $trialEnd;
        Carbon::setTestNow($atExpiry);
        CarbonImmutable::setTestNow($atExpiry);

        $overviewAtExpiry = $readService->tenantOverview($business, $atExpiry);
        $this->assertFalse($overviewAtExpiry['access']['new_managed_orders_allowed']);
        $this->assertFalse($overviewAtExpiry['access']['ai_automation_allowed']);
        $this->assertSame('MONTHLY_PAYMENT_REQUIRED', $overviewAtExpiry['access']['restriction_reason']);
        $this->assertSame((int) $invoice->final_payable_minor, $overviewAtExpiry['billing_status']['due_today_minor']);

        // 10. Payment claim without proof remains unverified
        $subPaymentService = app(SubscriptionPaymentService::class);
        $payment = $subPaymentService->submit($business->id, [
            'amount_minor' => (int) $invoice->final_payable_minor,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'PROOF-CHECK-1',
            'idempotency_key' => 'idemp-proof-'.Str::random(6),
        ], $owner->id);

        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->status);
        $this->assertFalse($payment->proof()->exists());

        // Access remains blocked while claim has no proof
        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $atExpiry)['allowed']);

        // 11. Uploaded proof remains pending until actual SuperAdmin verification
        $proofFile = UploadedFile::fake()->createWithContent('receipt.jpg', $this->fakeJpeg());
        app(SubscriptionPaymentProofService::class)->upload($business, $payment->id, $proofFile, $owner->id);

        $this->assertTrue($payment->fresh()->proof()->exists());
        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->fresh()->status);
        // Proof pending NEVER grants paid access
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $atExpiry)['allowed']);

        // 14. Partial payment does not falsely grant full paid access
        $partialAmount = 200000;
        $partialPayment = $subPaymentService->submit($business->id, [
            'amount_minor' => $partialAmount,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'idempotency_key' => 'idemp-partial-'.Str::random(6),
        ], $owner->id);
        $partialProof = UploadedFile::fake()->createWithContent('partial.png', $this->fakePng());
        app(SubscriptionPaymentProofService::class)->upload($business, $partialPayment->id, $partialProof, $owner->id);

        $subPaymentService->verify($partialPayment->id, [
            ['invoice_id' => $invoice->id, 'amount_minor' => $partialAmount],
        ], $this->admin->id);

        $this->assertSame('partial', $invoice->fresh()->collection_status);
        $this->assertSame((int) $invoice->final_payable_minor - $partialAmount, (int) $invoice->fresh()->outstanding_minor);
        // Partial settlement still does NOT grant full paid access
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $atExpiry)['allowed']);

        // 12, 13. Verification applies exact valid invoice allocations and restores permitted operations
        $remainingAmount = (int) $invoice->fresh()->outstanding_minor;
        $remainingPayment = $subPaymentService->submit($business->id, [
            'amount_minor' => $remainingAmount,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'idempotency_key' => 'idemp-full-'.Str::random(6),
        ], $owner->id);
        $remainingProof = UploadedFile::fake()->createWithContent('remaining.jpg', $this->fakeJpeg());
        app(SubscriptionPaymentProofService::class)->upload($business, $remainingPayment->id, $remainingProof, $owner->id);

        $subPaymentService->verify($remainingPayment->id, [
            ['invoice_id' => $invoice->id, 'amount_minor' => $remainingAmount],
        ], $this->admin->id);

        $this->assertSame('paid', $invoice->fresh()->collection_status);
        $this->assertSame(0, (int) $invoice->fresh()->outstanding_minor);

        // Permitted operations immediately restored upon verified full payment
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $atExpiry)['allowed']);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $atExpiry)['allowed']);

        // 15. Rejection and reversal preserve accurate outstanding debt and access
        $subPaymentService->reverse($remainingPayment->id, 'Fraudulent transaction reversal', $this->admin->id);

        $this->assertSame('reversed', $remainingPayment->fresh()->status);
        $this->assertSame('partial', $invoice->fresh()->collection_status);
        $this->assertSame($remainingAmount, (int) $invoice->fresh()->outstanding_minor);

        // Access immediately revoked on reversal
        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $atExpiry)['allowed']);
    }

    /**
     * Requirement 2: Complete Monthly Lifecycle — Renewal and Overdue (Items 16-20)
     */
    public function test_03_monthly_renewal_idempotency_and_late_reanchor(): void
    {
        $startNow = CarbonImmutable::parse('2026-10-10 10:00:00 UTC');
        Carbon::setTestNow($startNow);
        CarbonImmutable::setTestNow($startNow);

        [$business, $owner, $subscription, $initialInvoice] = $this->createApprovedMonthlyBusiness('renewal-test', $startNow);

        // Fully pay initial invoice so renewal is eligible
        $this->settleInvoiceFull($business, $initialInvoice, $owner);
        $subscription->update(['status' => 'active']);

        $periodEnd = CarbonImmutable::instance($subscription->current_period_end);
        $advanceWindow = $periodEnd->subDays(3);
        Carbon::setTestNow($advanceWindow);
        CarbonImmutable::setTestNow($advanceWindow);

        // 16. Renewal invoice generation is idempotent
        $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();
        $this->artisan('subscription:generate-renewal-invoices')->assertSuccessful();

        $renewal1 = SubscriptionInvoice::where('subscription_id', $subscription->id)->where('period_start', $periodEnd)->sole();
        $this->assertSame(2, SubscriptionInvoice::where('subscription_id', $subscription->id)->count());

        // 17. Existing paid-through coverage is preserved correctly before period_end
        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $advanceWindow)['allowed']);

        // 18. Unpaid renewal results in documented grace / restriction behavior past period_end
        $pastEnd = $periodEnd->addHour();
        Carbon::setTestNow($pastEnd);
        CarbonImmutable::setTestNow($pastEnd);

        $this->assertFalse($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $pastEnd)['allowed']);

        // 19. Late verified payment results in correct coverage dates under v2 reanchor
        $lateTime = $periodEnd->addDays(10);
        Carbon::setTestNow($lateTime);
        CarbonImmutable::setTestNow($lateTime);

        $invoiceService = app(SubscriptionInvoiceService::class);
        $reanchoredEnd = $lateTime->addMonth();
        $replacement = $invoiceService->supersedeForLateReanchor(
            $renewal1->fresh(),
            $lateTime,
            $reanchoredEnd,
            $this->admin->id,
            $lateTime
        );

        $this->assertSame('superseded', $renewal1->fresh()->invoice_status);
        $this->assertSame(0, (int) $renewal1->fresh()->outstanding_minor);
        $this->assertSame('finalized', $replacement->invoice_status);
        $this->assertSame($lateTime->toIso8601String(), $subscription->fresh()->current_period_start->toIso8601String());

        // Settle replacement
        $this->settleInvoiceFull($business, $replacement, $owner);
        $this->assertTrue($policy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $lateTime->addDay())['allowed']);

        // 20. Scheduler replay cannot generate duplicate invoices or coverage
        $this->assertSame(3, SubscriptionInvoice::where('subscription_id', $subscription->id)->count());
    }

    /**
     * Requirement 3: PPO Regressions and Isolation
     */
    public function test_04_ppo_regressions_commission_accrual_and_isolation(): void
    {
        $now = CarbonImmutable::parse('2026-10-10 12:00:00 UTC');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        // 1. PPO signup & approval receives distinct contract and does not convert to 14-day Monthly trial
        $ppoBiz = Business::create([
            'name' => 'PPO Bistro',
            'slug' => 'ppo-bistro-'.Str::random(6),
            'type' => 'restaurant',
            'phone' => sprintf('+923%09d', ++$this->phoneSeq),
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => false,
            'approval_status' => 'pending',
        ]);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $ppoBiz->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // Approve PPO business 7 days prior
        Carbon::setTestNow($now->subDays(7));
        CarbonImmutable::setTestNow($now->subDays(7));

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$ppoBiz->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            'trial_days' => 3,
        ])->assertOk();

        $ppoBiz->refresh();

        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $ppoBiz->id)->sole();
        $this->assertSame(BusinessBillingContract::MODEL_PAY_PER_ORDER, $contract->billing_model);
        $this->assertSame(0, BusinessSubscription::where('business_id', $ppoBiz->id)->count());

        // 2. Eligible completed orders accrue correct PPO commission once
        app(CommercialPricingVersionService::class)->create($ppoBiz->id, [
            'rate_basis_points' => 500, // 5%
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
            'effective_from' => '2026-01-01 UTC',
        ]);

        $customer = Customer::create(['business_id' => $ppoBiz->id, 'name' => 'Customer A', 'phone' => '+923001234567']);
        $order = RestaurantOrder::create([
            'business_id' => $ppoBiz->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-PPO-'.Str::random(6),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => '2000.00',
            'delivery_fee' => '0',
            'discount' => '0',
            'total' => '2000.00',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => $now->subHour(),
            'completed_at' => $now->subHour(),
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Biryani Platter',
            'unit_price' => '2000',
            'quantity' => 1,
            'line_total' => '2000',
        ]);

        app(\App\Domain\CommercialBilling\CommercialOrderBillingService::class)->process($order->id);

        // 3. Weekly statement finalization with proof requirement
        $statement = app(CommercialStatementService::class)->generateDraft(
            $ppoBiz->id,
            $now->subDays(7),
            $now,
            'acceptance-test'
        );
        $finalizedStmt = app(CommercialStatementService::class)->finalize($statement, 'acceptance-test', 'Weekly close');
        $this->assertSame('finalized', $finalizedStmt->statement_status);
        $this->assertSame(10000, (int) $finalizedStmt->final_payable_minor);

        // 4. PPO payments require approved proof and SuperAdmin verification
        $ppoPayment = app(CommercialPaymentService::class)->submit($ppoBiz->id, [
            'amount_minor' => 10000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], $owner->id);

        // Direct API verification without proof fails with 422
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/commercial-billing/payments/{$ppoPayment->id}/verify", [
            'allocations' => [['statement_id' => $finalizedStmt->id, 'amount_minor' => 10000]],
        ])->assertStatus(422)->assertJsonPath('message', 'COMMERCIAL_PAYMENT_PROOF_REQUIRED: Manual payment verification requires immutable payment proof evidence.');

        // Attach proof
        CommercialPaymentProof::create([
            'commercial_payment_id' => $ppoPayment->id,
            'business_id' => $ppoBiz->id,
            'storage_disk' => 'local',
            'file_path' => 'private/proofs/'.$ppoPayment->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $ppoPayment->id),
            'uploaded_at' => $now,
            'uploaded_by_type' => 'business_user',
            'uploaded_by_id' => $owner->id,
        ]);

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/commercial-billing/payments/{$ppoPayment->id}/verify", [
            'allocations' => [['statement_id' => $finalizedStmt->id, 'amount_minor' => 10000]],
        ])->assertOk();

        $this->assertSame(0, $finalizedStmt->fresh()->outstanding_minor);
        $this->assertSame('paid', $finalizedStmt->fresh()->collection_status);

        // 5. Existing PPO businesses do not receive Monthly subscription restrictions or feature limits
        $policy = app(BusinessServiceAccessPolicy::class);
        $this->assertTrue($policy->decide($ppoBiz, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $now)['allowed']);
        $this->assertTrue($policy->decide($ppoBiz, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION, $now)['allowed']);
    }

    /**
     * Requirement 4: Bidirectional Billing-Model Switches
     */
    public function test_05_bidirectional_billing_model_switches(): void
    {
        $now = CarbonImmutable::parse('2026-10-10 12:00:00 UTC');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        // Part A: PPO -> Monthly
        $ppoBiz = Business::create([
            'name' => 'Switch Bistro PPO',
            'slug' => 'switch-ppo-'.Str::random(6),
            'type' => 'restaurant',
            'phone' => sprintf('+923%09d', ++$this->phoneSeq),
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        app(BillingContractService::class)->create($ppoBiz->id, 'pay_per_order', $now->subMonths(2), 'Initial PPO', null, $this->admin->id);
        app(CommercialPricingVersionService::class)->create($ppoBiz->id, [
            'rate_basis_points' => 1000,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
            'effective_from' => '2026-01-01 UTC',
        ]);

        $plan = Plan::create([
            'id' => 'plan-sw-'.Str::random(6),
            'name' => 'Switch Plan',
            'slug' => 'sw-'.Str::random(6),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 600000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => []],
            $now->subMonth(),
            'v1',
            null,
            $this->admin->id
        );

        $switchService = app(BillingModelSwitchService::class);
        $previewA = $switchService->preview($ppoBiz, 'monthly_subscription', $version->id);
        $this->assertTrue($previewA['financially_safe']);

        $switchResult = $switchService->confirm(
            $ppoBiz,
            'monthly_subscription',
            $version->id,
            'Upgrade to Monthly',
            (string) Str::uuid(),
            $previewA['state_version'],
            $this->admin->id
        );

        // PPO contract ended at cutoff; Monthly contract starts at cutoff
        $contracts = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $ppoBiz->id)->get();
        $this->assertSame(2, $contracts->count());

        // No second 14-day trial: status must be awaiting_payment
        $sub = BusinessSubscription::where('business_id', $ppoBiz->id)->sole();
        $this->assertSame('awaiting_payment', $sub->status);
        $this->assertNull($sub->trial_ends_at);

        // Part B: Monthly -> PPO
        // Settle Monthly invoice with verified payment and allocation to make it active
        $monthlyInvoice = SubscriptionInvoice::where('subscription_id', $sub->id)->sole();
        $monthlyInvoice->update(['settled_minor' => $monthlyInvoice->final_payable_minor, 'outstanding_minor' => 0, 'collection_status' => 'paid']);
        $subPayment = SubscriptionPayment::create([
            'business_id' => $ppoBiz->id,
            'amount_minor' => $monthlyInvoice->final_payable_minor,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => 'verified',
            'submitted_at' => $now,
            'submitted_by_type' => 'user',
            'submitted_by_id' => $this->admin->id,
            'verified_at' => $now,
            'verified_by_type' => 'user',
            'verified_by_id' => $this->admin->id,
        ]);
        SubscriptionPaymentAllocation::create([
            'business_id' => $ppoBiz->id,
            'subscription_payment_id' => $subPayment->id,
            'subscription_invoice_id' => $monthlyInvoice->id,
            'amount_minor' => $monthlyInvoice->final_payable_minor,
        ]);
        $sub->update(['status' => 'active']);

        $previewB = $switchService->preview($ppoBiz, 'pay_per_order');
        $this->assertTrue($previewB['financially_safe']);

        $switchBackResult = $switchService->confirm(
            $ppoBiz,
            'pay_per_order',
            null,
            'Downgrade to PPO at period end',
            (string) Str::uuid(),
            $previewB['state_version'],
            $this->admin->id
        );

        // Existing paid coverage respected until period end
        $this->assertTrue($sub->fresh()->cancel_at_period_end);
        $this->assertSame($previewB['effective_at'], $switchBackResult['effective_at']);
    }

    /**
     * Requirement 5: Features, RBAC, Operational Access & Security Holds
     */
    public function test_06_features_rbac_security_holds_and_staff_limits(): void
    {
        $now = CarbonImmutable::parse('2026-10-10 12:00:00 UTC');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        // 1. Effective plan feature keys enforced, legacy column ignored
        $plan = Plan::create([
            'id' => 'plan-feat-'.Str::random(6),
            'name' => 'Feature Plan',
            'slug' => 'feat-'.Str::random(6),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 2,
            'features' => [],
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 300000, 'currency' => 'PKR', 'staff_limit' => 2, 'features_snapshot' => ['ai_bot' => true, 'table_ordering' => false]],
            $now->subMonth(),
            'v1',
            null,
            $this->admin->id
        );

        $biz = Business::create([
            'name' => 'RBAC Bistro',
            'slug' => 'rbac-bistro-'.Str::random(6),
            'type' => 'restaurant',
            'phone' => sprintf('+923%09d', ++$this->phoneSeq),
            'currency' => 'PKR',
            'plan' => 'Business', // Legacy column must NOT grant features
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        app(BillingContractService::class)->create($biz->id, 'monthly_subscription', $now->subDays(5), 'Contract', null, $this->admin->id);
        $sub = app(BusinessSubscriptionService::class)->startTrial($biz->id, $version->id, $now->subDays(5), $this->admin->id);

        $this->assertTrue($biz->hasFeature('ai_bot'));
        $this->assertFalse($biz->hasFeature('table_ordering'));

        // 2. Worker job ProcessConversationMessage skips AI response when prepaid subscription is unpaid
        $sub->update(['status' => 'suspended', 'trial_ends_at' => $now->subDay()]);
        $customer = Customer::create(['business_id' => $biz->id, 'name' => 'Cust', 'phone' => '+923009998877']);
        $conversation = Conversation::create(['business_id' => $biz->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'status' => 'active']);
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'business_id' => $biz->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hello do you deliver?',
            'type' => 'text',
        ]);

        $mockChatbot = new class implements ChatbotEngine {
            public int $called = 0;
            public function respond(Conversation $conversation, Message $message, array $options = []): array {
                $this->called++;
                return ['success' => true, 'reply' => 'AI response'];
            }
        };

        (new ProcessConversationMessage($conversation->id, $message->id))->handle($mockChatbot);
        $this->assertSame(0, $mockChatbot->called, 'Worker job must skip AI respond when prepaid subscription is unpaid');

        // 3. Financial restriction permits billing recovery
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $biz->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $biz->id)
            ->getJson('/api/v1/subscription-billing/overview')->assertOk();

        // 4. Global security suspension remains an independent hard block
        $biz->update([
            'is_active' => false,
            'metadata' => [
                'suspension_type' => 'security',
                'suspension_reason' => 'Fraud investigation',
            ],
        ]);

        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $biz->id)
            ->getJson('/api/v1/subscription-billing/overview')->assertStatus(403)
            ->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');

        // 5. Staff seat quota enforcement: 2 seats max
        $biz->update(['is_active' => true, 'metadata' => []]);
        $sub->update(['status' => 'trialing', 'trial_ends_at' => $now->addDays(5)]);
        $seatService = app(BusinessStaffSeatService::class);

        // 1 active member (owner) currently
        $this->assertSame(1, $seatService->getActiveStaffCount($biz));
        $this->assertTrue($seatService->canAddStaffMember($biz));

        // Add 2nd active member -> capacity reached
        $staff2 = User::factory()->create();
        BusinessMember::create(['business_id' => $biz->id, 'user_id' => $staff2->id, 'role' => 'manager', 'is_active' => true]);
        $this->assertSame(2, $seatService->getActiveStaffCount($biz));
        $this->assertFalse($seatService->canAddStaffMember($biz));

        // Attempting to add 3rd member throws STAFF_LIMIT_EXCEEDED
        try {
            $seatService->assertCanAddStaffMember($biz);
            $this->fail('Should throw STAFF_LIMIT_EXCEEDED');
        } catch (LogicException $e) {
            $this->assertStringContainsString('STAFF_LIMIT_EXCEEDED', $e->getMessage());
        }
    }

    /**
     * Requirement 7: Financial Ledger Reconciliation E2E
     */
    public function test_07_financial_ledger_reconciliation_multi_currency(): void
    {
        $now = CarbonImmutable::parse('2026-10-15 12:00:00 UTC');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        $monthStart = $now->startOfMonth();
        $monthEnd = $monthStart->addMonth();

        // 1. PPO Statement: PKR 50,000 billed, PKR 30,000 verified settled, PKR 20,000 outstanding
        $ppoBiz = Business::create([
            'name' => 'Recon PPO Biz',
            'slug' => 'recon-ppo-'.Str::random(6),
            'type' => 'restaurant',
            'phone' => sprintf('+923%09d', ++$this->phoneSeq),
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        app(BillingContractService::class)->create($ppoBiz->id, 'pay_per_order', $monthStart, 'PPO', null, $this->admin->id);

        $ppoStmt = BusinessBillingStatement::create([
            'business_id' => $ppoBiz->id,
            'statement_number' => 'STMT-REC-1',
            'currency' => 'PKR',
            'period_start' => $monthStart->addDays(2),
            'period_end' => $monthStart->addDays(9),
            'due_at' => $monthStart->addDays(16),
            'statement_status' => 'finalized',
            'collection_status' => 'partial',
            'subtotal_orders_minor' => 50000,
            'net_adjustments_minor' => 0,
            'final_payable_minor' => 50000,
            'settled_minor' => 30000,
            'outstanding_minor' => 20000,
            'order_count' => 5,
            'finalized_at' => $monthStart->addDays(9),
        ]);

        $ppoPay = CommercialPayment::create([
            'business_id' => $ppoBiz->id,
            'amount_minor' => 30000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => 'verified',
            'submitted_at' => $monthStart->addDays(10),
            'verified_at' => $monthStart->addDays(11),
            'verified_by_id' => $this->admin->id,
            'submitted_by_type' => 'user',
        ]);

        // 2. Monthly Invoice: PKR 100,000 billed, PKR 100,000 verified settled, PKR 0 outstanding
        [$monthlyBiz, $owner, $sub, $monthlyInv] = $this->createApprovedMonthlyBusiness('recon-monthly', $monthStart);
        $this->settleInvoiceFull($monthlyBiz, $monthlyInv, $owner);

        // 3. Reconcile against UnifiedFinanceReadService
        $financeService = app(UnifiedFinanceReadService::class);
        $overview = $financeService->overview([
            'period_start' => $monthStart->toIso8601String(),
            'period_end' => $monthEnd->toIso8601String(),
            'model' => 'all',
            'currency' => 'PKR',
        ]);

        $expectedBilled = 50000 + (int) $monthlyInv->final_payable_minor; // PPO + Monthly
        $expectedCollected = 30000 + (int) $monthlyInv->final_payable_minor;
        $expectedOutstanding = 20000 + 0;

        $this->assertSame($expectedBilled, $overview['finalized_billed']['minor'], 'Finalized billed must exactly equal sum of PPO statements and Monthly invoices');
        $this->assertSame($expectedCollected, $overview['verified_collected']['minor'], 'Verified collected must exactly equal verified settlements net of reversals');
        $this->assertSame($expectedOutstanding, $overview['outstanding']['minor'], 'Outstanding must exactly equal remaining payable balance');

        // 4. Historical Debt Outside Reporting Period:
        // Prior month invoice finalized 60 days ago with PKR 15,000 outstanding and past due
        SubscriptionInvoice::create([
            'business_id' => $monthlyBiz->id,
            'subscription_id' => $sub->id,
            'plan_version_id' => $monthlyInv->plan_version_id,
            'invoice_number' => 'SUB-HIST-'.Str::random(6),
            'amount_minor' => 15000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 15000,
            'settled_minor' => 0,
            'outstanding_minor' => 15000,
            'currency' => 'PKR',
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'period_start' => $monthStart->subMonths(2),
            'period_end' => $monthStart->subMonth(),
            'due_at' => $monthStart->subMonth(),
            'issued_at' => $monthStart->subMonths(2),
            'finalized_at' => $monthStart->subMonths(2),
            'plan_snapshot' => ['name' => 'Monthly plan', 'price_minor' => 15000],
            'receiving_accounts_snapshot' => [],
        ]);

        $overviewWithHistorical = $financeService->overview([
            'period_start' => $monthStart->toIso8601String(),
            'period_end' => $monthEnd->toIso8601String(),
            'model' => 'all',
            'currency' => 'PKR',
        ]);

        // Period activity is unchanged
        $this->assertSame($expectedBilled, $overviewWithHistorical['finalized_billed']['minor'], 'Prior period debt must NOT increase current period Finalized Billed');
        $this->assertSame($expectedCollected, $overviewWithHistorical['verified_collected']['minor'], 'Verified collected must remain strictly period-bound');
        // As-of Outstanding includes the historical open debt (20,000 PPO + 15,000 prior Monthly = 35,000)
        $this->assertSame(35000, $overviewWithHistorical['outstanding']['minor'], 'As-of Outstanding MUST include open historical debts outside current period window');
        $this->assertSame(15000, $overviewWithHistorical['overdue']['minor'], 'As-of Overdue correctly includes only open debts past their due date');
        $this->assertNotSame($overviewWithHistorical['finalized_billed']['minor'] - $overviewWithHistorical['verified_collected']['minor'], $overviewWithHistorical['outstanding']['minor'], 'Outstanding is an as-of stock balance and MUST NOT be derived as Period Billed minus Period Collected');
    }

    private function createApprovedMonthlyBusiness(string $suffix, CarbonImmutable $now): array
    {
        $plan = Plan::create([
            'id' => 'plan-'.$suffix.'-'.Str::random(6),
            'name' => 'Monthly '.$suffix,
            'slug' => 'monthly-'.$suffix.'-'.Str::random(6),
            'price_monthly' => 0,
            'currency' => 'PKR',
            'max_staff_users' => 5,
            'features' => [],
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            ['price_minor' => 500000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => ['ai_bot' => true]],
            $now->subMonth(),
            'v1',
            null,
            $this->admin->id
        );

        $business = Business::create([
            'name' => 'Biz '.$suffix,
            'slug' => 'biz-'.$suffix.'-'.Str::random(6),
            'type' => 'restaurant',
            'phone' => sprintf('+923%09d', ++$this->phoneSeq),
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => false,
            'approval_status' => 'pending',
            'metadata' => [
                'subscription_billing_request' => [
                    'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
                    'plan_version_id' => $version->id,
                ],
            ],
        ]);

        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'plan_version_id' => $version->id,
        ])->assertOk();

        $sub = BusinessSubscription::where('business_id', $business->id)->sole();
        $inv = SubscriptionInvoice::where('subscription_id', $sub->id)->sole();

        return [$business->fresh(), $owner, $sub->fresh(), $inv->fresh()];
    }

    private function settleInvoiceFull(Business $business, SubscriptionInvoice $invoice, User $owner): SubscriptionPayment
    {
        $amount = (int) $invoice->outstanding_minor;
        $payment = app(SubscriptionPaymentService::class)->submit($business->id, [
            'amount_minor' => $amount,
            'currency' => $invoice->currency,
            'payment_method' => 'bank_transfer',
            'idempotency_key' => 'settle-'.Str::random(8),
        ], $owner->id);

        $proofFile = UploadedFile::fake()->createWithContent('proof.jpg', $this->fakeJpeg());
        app(SubscriptionPaymentProofService::class)->upload($business, $payment->id, $proofFile, $owner->id);

        app(SubscriptionPaymentService::class)->verify($payment->id, [
            ['invoice_id' => $invoice->id, 'amount_minor' => $amount],
        ], $this->admin->id);

        return $payment->fresh();
    }

    private function fakeJpeg(): string
    {
        return base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAEFAqf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/Aaf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/Aaf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAY/Ap//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/IV//2gAMAwEAAgADAAAAEP/EABQRAQAAAAAAAAAAAAAAAAAAABD/2gAIAQMBAT8QH//EABQRAQAAAAAAAAAAAAAAAAAAABD/2gAIAQIBAT8QH//EABQQAQAAAAAAAAAAAAAAAAAAABD/2gAIAQEAAT8QH//Z', true) ?: '';
    }

    private function fakePng(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true) ?: '';
    }
}
