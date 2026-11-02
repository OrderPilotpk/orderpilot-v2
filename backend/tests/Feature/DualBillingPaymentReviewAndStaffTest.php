<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialPaymentProofService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\SubscriptionBilling\BusinessStaffSeatService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentAllocation;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAllocation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class DualBillingPaymentReviewAndStaffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'commercial_billing.payment_proof_disk' => null,
            'subscription_billing.payment_proof_disk' => null,
            'filesystems.default' => 'local',
        ]);

        foreach (['bank_transfer', 'raast', 'jazzcash', 'easypaisa'] as $method) {
            CommercialReceivingAccount::create([
                'method' => $method,
                'label' => ucfirst($method),
                'provider_name' => 'Provider '.ucfirst($method),
                'account_title' => 'OrderPilot Ltd',
                'account_number' => '1234567890',
                'is_active' => true,
                'display_order' => 1,
            ]);
        }
    }

    public function test_payment_verification_requires_proof_for_both_monthly_and_ppo_direct_api(): void
    {
        $now = CarbonImmutable::now();
        $admin = User::factory()->create(['is_superadmin' => true]);

        // 1. Monthly Business & Payment
        $monthlyBiz = $this->createMonthlyBusiness('MonthlyProofTest', 5, $now);
        $invoice = $this->createFinalizedMonthlyInvoice($monthlyBiz, 100000, 'PKR', $now);
        $subPaymentService = app(SubscriptionPaymentService::class);

        $monthlyPayment = $subPaymentService->submit($monthlyBiz->id, [
            'amount_minor' => 100000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'idempotency_key' => 'idemp-monthly-'.Str::random(8),
        ], $admin->id);

        // Monthly verification without proof must fail with explicit proof required exception
        try {
            $subPaymentService->verify($monthlyPayment->id, [
                ['invoice_id' => $invoice->id, 'amount_minor' => 100000],
            ], $admin->id);
            $this->fail('Monthly payment verification without proof must fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_PROOF_REQUIRED', $e->getMessage());
        }

        // Direct API for Monthly verification without proof must also reject
        $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/subscription-billing/payments/{$monthlyPayment->id}/verify", [
                'allocations' => [['invoice_id' => $invoice->id, 'amount_minor' => 100000]],
            ])
            ->assertStatus(422);

        // Upload proof and verify again -> must succeed
        $proofFile = UploadedFile::fake()->createWithContent('receipt.jpg', $this->jpeg());
        app(SubscriptionPaymentProofService::class)->upload($monthlyBiz, $monthlyPayment->id, $proofFile, $admin->id);

        $verifiedMonthly = $subPaymentService->verify($monthlyPayment->id, [
            ['invoice_id' => $invoice->id, 'amount_minor' => 100000],
        ], $admin->id);

        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $verifiedMonthly->status);
        $this->assertSame(0, $invoice->fresh()->outstanding_minor);
        $this->assertSame('paid', $invoice->fresh()->collection_status);

        // 2. PPO Business & Payment with Proof Guard
        $ppoBiz = $this->createPpoBusiness('PpoProofTest');
        $statement = $this->createFinalizedPpoStatement($ppoBiz, 50000, 'PKR', $now);
        $ppoPaymentService = app(CommercialPaymentService::class);

        $ppoPayment = $ppoPaymentService->submit($ppoBiz->id, [
            'amount_minor' => 50000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'idempotency_key' => 'idemp-ppo-'.Str::random(8),
        ], $admin->id);

        // PPO service verify with requireProof=true must fail
        try {
            $ppoPaymentService->verify($ppoPayment->id, [
                ['statement_id' => $statement->id, 'amount_minor' => 50000],
            ], $admin->id, true);
            $this->fail('PPO payment verification without proof must fail when requireProof is true');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_PAYMENT_PROOF_REQUIRED', $e->getMessage());
        }

        // Direct API endpoint for PPO must reject verification without proof with HTTP 422
        $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/commercial-billing/payments/{$ppoPayment->id}/verify", [
                'allocations' => [['statement_id' => $statement->id, 'amount_minor' => 50000]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'COMMERCIAL_PAYMENT_PROOF_REQUIRED: Manual payment verification requires immutable payment proof evidence.');

        // Upload proof and verify via direct API
        $ppoProofFile = UploadedFile::fake()->createWithContent('ppo-receipt.png', $this->png());
        app(CommercialPaymentProofService::class)->upload($ppoBiz, $ppoPayment->id, $ppoProofFile, $admin->id);

        $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/commercial-billing/payments/{$ppoPayment->id}/verify", [
                'allocations' => [['statement_id' => $statement->id, 'amount_minor' => 50000]],
            ])
            ->assertOk();

        $this->assertSame(CommercialPayment::STATUS_VERIFIED, $ppoPayment->fresh()->status);
        $this->assertSame(0, $statement->fresh()->outstanding_minor);
        $this->assertSame('paid', $statement->fresh()->collection_status);
        $this->assertTrue($ppoPayment->fresh()->proof()->exists());

        // Idempotency: re-verifying already-verified payment returns 200 OK without re-failing
        $this->actingAs($admin)
            ->postJson("/api/v1/superadmin/commercial-billing/payments/{$ppoPayment->id}/verify", [
                'allocations' => [['statement_id' => $statement->id, 'amount_minor' => 50000]],
            ])
            ->assertOk();
    }

    public function test_cross_model_allocations_are_strictly_rejected(): void
    {
        $now = CarbonImmutable::now();
        $admin = User::factory()->create(['is_superadmin' => true]);

        $monthlyBiz = $this->createMonthlyBusiness('CrossModelMonthly', 5, $now);
        $ppoBiz = $this->createPpoBusiness('CrossModelPpo');

        $invoice = $this->createFinalizedMonthlyInvoice($monthlyBiz, 50000, 'PKR', $now);
        $statement = $this->createFinalizedPpoStatement($ppoBiz, 50000, 'PKR', $now);

        $subPayment = app(SubscriptionPaymentService::class)->submit($monthlyBiz->id, [
            'amount_minor' => 50000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'idempotency_key' => 'idemp-cm-sub-'.Str::random(8),
        ], $admin->id);
        app(SubscriptionPaymentProofService::class)->upload($monthlyBiz, $subPayment->id, UploadedFile::fake()->createWithContent('receipt.jpg', $this->jpeg()), $admin->id);

        $ppoPayment = app(CommercialPaymentService::class)->submit($ppoBiz->id, [
            'amount_minor' => 50000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'idempotency_key' => 'idemp-cm-ppo-'.Str::random(8),
        ], $admin->id);

        // Monthly payment attempting to allocate to PPO statement ID must fail
        try {
            app(SubscriptionPaymentService::class)->verify($subPayment->id, [
                ['invoice_id' => $statement->id, 'amount_minor' => 50000],
            ], $admin->id);
            $this->fail('Allocating Monthly payment to PPO statement must throw exception');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_INVOICE_INVALID', $e->getMessage());
        }

        // PPO payment attempting to allocate to Monthly invoice ID must fail
        try {
            app(CommercialPaymentService::class)->verify($ppoPayment->id, [
                ['statement_id' => $invoice->id, 'amount_minor' => 50000],
            ], $admin->id);
            $this->fail('Allocating PPO payment to Monthly invoice must throw exception');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_PAYMENT_STATEMENT_INVALID', $e->getMessage());
        }
    }

    public function test_allocation_integrity_guards_across_both_ledgers(): void
    {
        $now = CarbonImmutable::now();
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Monthly tests
        $mBiz1 = $this->createMonthlyBusiness('Mbiz1', 5, $now);
        $mBiz2 = $this->createMonthlyBusiness('Mbiz2', 5, $now);

        $inv1 = $this->createFinalizedMonthlyInvoice($mBiz1, 100000, 'PKR', $now);
        $inv2Cross = $this->createFinalizedMonthlyInvoice($mBiz2, 100000, 'PKR', $now);

        $mPay = app(SubscriptionPaymentService::class)->submit($mBiz1->id, [
            'amount_minor' => 100000,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'idempotency_key' => 'idemp-m-guard-'.Str::random(8),
        ], $admin->id);
        app(SubscriptionPaymentProofService::class)->upload($mBiz1, $mPay->id, UploadedFile::fake()->createWithContent('r.jpg', $this->jpeg()), $admin->id);

        // 1. Allocation sum mismatch
        try {
            app(SubscriptionPaymentService::class)->verify($mPay->id, [
                ['invoice_id' => $inv1->id, 'amount_minor' => 60000],
            ], $admin->id);
            $this->fail('Allocation total mismatch should fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_ALLOCATION_TOTAL_MISMATCH', $e->getMessage());
        }

        // 2. Cross-tenant allocation
        try {
            app(SubscriptionPaymentService::class)->verify($mPay->id, [
                ['invoice_id' => $inv2Cross->id, 'amount_minor' => 100000],
            ], $admin->id);
            $this->fail('Cross tenant allocation should fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_CROSS_TENANT_REFERENCE', $e->getMessage());
        }

        // 3. Overallocation beyond outstanding
        $mBizOver = $this->createMonthlyBusiness('MbizOver', 5, $now);
        $invSmall = $this->createFinalizedMonthlyInvoice($mBizOver, 40000, 'PKR', $now);
        $mPayOver = app(SubscriptionPaymentService::class)->submit($mBizOver->id, [
            'amount_minor' => 100000,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'idempotency_key' => 'idemp-m-over-'.Str::random(8),
        ], $admin->id);
        app(SubscriptionPaymentProofService::class)->upload($mBizOver, $mPayOver->id, UploadedFile::fake()->createWithContent('r.jpg', $this->jpeg()), $admin->id);

        try {
            app(SubscriptionPaymentService::class)->verify($mPayOver->id, [
                ['invoice_id' => $invSmall->id, 'amount_minor' => 100000],
            ], $admin->id);
            $this->fail('Overallocation should fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_OVERALLOCATION', $e->getMessage());
        }

        // 4. Currency mismatch
        $mBizUsd = $this->createMonthlyBusiness('MbizUsd', 5, $now);
        $invUsd = $this->createFinalizedMonthlyInvoice($mBizUsd, 100000, 'USD', $now);
        $mPayUsd = app(SubscriptionPaymentService::class)->submit($mBizUsd->id, [
            'amount_minor' => 100000,
            'currency' => 'PKR',
            'payment_method' => 'raast',
            'idempotency_key' => 'idemp-m-curr-'.Str::random(8),
        ], $admin->id);
        app(SubscriptionPaymentProofService::class)->upload($mBizUsd, $mPayUsd->id, UploadedFile::fake()->createWithContent('r.jpg', $this->jpeg()), $admin->id);

        try {
            app(SubscriptionPaymentService::class)->verify($mPayUsd->id, [
                ['invoice_id' => $invUsd->id, 'amount_minor' => 100000],
            ], $admin->id);
            $this->fail('Currency mismatch should fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_CURRENCY_MISMATCH', $e->getMessage());
        }

        // PPO tests
        $pBiz1 = $this->createPpoBusiness('Pbiz1');
        $pBiz2 = $this->createPpoBusiness('Pbiz2');

        $stmt1 = $this->createFinalizedPpoStatement($pBiz1, 80000, 'PKR', $now);
        $stmt2Cross = $this->createFinalizedPpoStatement($pBiz2, 80000, 'PKR', $now);

        $pPay = app(CommercialPaymentService::class)->submit($pBiz1->id, [
            'amount_minor' => 80000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'idempotency_key' => 'idemp-p-guard-'.Str::random(8),
        ], $admin->id);

        // 5. PPO sum mismatch
        try {
            app(CommercialPaymentService::class)->verify($pPay->id, [
                ['statement_id' => $stmt1->id, 'amount_minor' => 50000],
            ], $admin->id);
            $this->fail('PPO sum mismatch should fail');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_PAYMENT_ALLOCATION_TOTAL_MISMATCH', $e->getMessage());
        }

        // 6. PPO cross-tenant
        try {
            app(CommercialPaymentService::class)->verify($pPay->id, [
                ['statement_id' => $stmt2Cross->id, 'amount_minor' => 80000],
            ], $admin->id);
            $this->fail('PPO cross-tenant should fail');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_CROSS_TENANT_REFERENCE', $e->getMessage());
        }

        // 7. PPO overallocation
        $pBizOver = $this->createPpoBusiness('PbizOver');
        $stmtSmall = $this->createFinalizedPpoStatement($pBizOver, 30000, 'PKR', $now);
        $pPayOver = app(CommercialPaymentService::class)->submit($pBizOver->id, [
            'amount_minor' => 80000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'idempotency_key' => 'idemp-p-over-'.Str::random(8),
        ], $admin->id);

        try {
            app(CommercialPaymentService::class)->verify($pPayOver->id, [
                ['statement_id' => $stmtSmall->id, 'amount_minor' => 80000],
            ], $admin->id);
            $this->fail('PPO overallocation should fail');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_PAYMENT_OVERALLOCATION', $e->getMessage());
        }
    }

    public function test_rejection_and_reversal_lifecycle_and_audit_logging(): void
    {
        $now = CarbonImmutable::now();
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Monthly Rejection
        $mBiz = $this->createMonthlyBusiness('RejectReverseMonthly', 5, $now);
        $inv = $this->createFinalizedMonthlyInvoice($mBiz, 60000, 'PKR', $now);

        $mPay = app(SubscriptionPaymentService::class)->submit($mBiz->id, [
            'amount_minor' => 60000,
            'currency' => 'PKR',
            'payment_method' => 'jazzcash',
            'idempotency_key' => 'idemp-m-rej-'.Str::random(8),
        ], $admin->id);

        // Empty reason rejected
        try {
            app(SubscriptionPaymentService::class)->reject($mPay->id, '   ', $admin->id);
            $this->fail('Rejection without reason must fail');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_REASON_REQUIRED', $e->getMessage());
        }

        // Successful rejection
        $rejected = app(SubscriptionPaymentService::class)->reject($mPay->id, 'Duplicate transaction ID', $admin->id);
        $this->assertSame(SubscriptionPayment::STATUS_REJECTED, $rejected->status);
        $this->assertSame('Duplicate transaction ID', $rejected->rejection_reason);
        $this->assertDatabaseHas('subscription_audit_records', [
            'event_type' => 'subscription_payment_rejected',
            'actor_id' => $admin->id,
        ]);

        // Cannot verify a rejected payment
        try {
            app(SubscriptionPaymentService::class)->verify($mPay->id, [
                ['invoice_id' => $inv->id, 'amount_minor' => 60000],
            ], $admin->id);
            $this->fail('Verifying rejected payment must fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_NOT_PENDING', $e->getMessage());
        }

        // Monthly Verification then Reversal
        $mPay2 = app(SubscriptionPaymentService::class)->submit($mBiz->id, [
            'amount_minor' => 60000,
            'currency' => 'PKR',
            'payment_method' => 'jazzcash',
            'idempotency_key' => 'idemp-m-rev-'.Str::random(8),
        ], $admin->id);
        app(SubscriptionPaymentProofService::class)->upload($mBiz, $mPay2->id, UploadedFile::fake()->createWithContent('r2.jpg', $this->jpeg()), $admin->id);

        $verified = app(SubscriptionPaymentService::class)->verify($mPay2->id, [
            ['invoice_id' => $inv->id, 'amount_minor' => 60000],
        ], $admin->id);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $verified->status);
        $this->assertSame(0, $inv->fresh()->outstanding_minor);

        // Reversal without reason fails
        try {
            app(SubscriptionPaymentService::class)->reverse($mPay2->id, '', $admin->id);
            $this->fail('Reversal without reason must fail');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_REASON_REQUIRED', $e->getMessage());
        }

        // Successful reversal
        $reversed = app(SubscriptionPaymentService::class)->reverse($mPay2->id, 'Bank chargeback issued', $admin->id);
        $this->assertSame(SubscriptionPayment::STATUS_REVERSED, $reversed->status);
        $this->assertSame('Bank chargeback issued', $reversed->reversal_reason);
        $this->assertSame(60000, $inv->fresh()->outstanding_minor);
        $this->assertSame('unpaid', $inv->fresh()->collection_status);
        $this->assertDatabaseHas('subscription_audit_records', [
            'event_type' => 'subscription_payment_reversed',
            'actor_id' => $admin->id,
        ]);

        // Idempotent retry of reversal returns safely
        $retriedReversal = app(SubscriptionPaymentService::class)->reverse($mPay2->id, 'Bank chargeback issued', $admin->id);
        $this->assertSame(SubscriptionPayment::STATUS_REVERSED, $retriedReversal->status);

        // PPO Rejection and Reversal
        $pBiz = $this->createPpoBusiness('PpoRejRev');
        $stmt = $this->createFinalizedPpoStatement($pBiz, 40000, 'PKR', $now);

        $pPay = app(CommercialPaymentService::class)->submit($pBiz->id, [
            'amount_minor' => 40000,
            'currency' => 'PKR',
            'payment_method' => 'easypaisa',
            'idempotency_key' => 'idemp-p-rev-'.Str::random(8),
        ], $admin->id);

        // PPO Reversal on pending payment must fail
        try {
            app(CommercialPaymentService::class)->reverse($pPay->id, 'Cannot reverse pending', $admin->id);
            $this->fail('Reversing pending PPO payment must fail');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_PAYMENT_NOT_VERIFIED', $e->getMessage());
        }

        // Verify and then reverse PPO payment
        app(CommercialPaymentService::class)->verify($pPay->id, [
            ['statement_id' => $stmt->id, 'amount_minor' => 40000],
        ], $admin->id);
        $this->assertSame(0, $stmt->fresh()->outstanding_minor);

        $pReversed = app(CommercialPaymentService::class)->reverse($pPay->id, 'Reversal correction', $admin->id);
        $this->assertSame(CommercialPayment::STATUS_REVERSED, $pReversed->status);
        $this->assertSame(40000, $stmt->fresh()->outstanding_minor);
        $this->assertDatabaseHas('commercial_audit_records', [
            'action' => 'payment_reversed',
            'actor_id' => $admin->id,
        ]);
    }

    public function test_staff_seat_quota_enforcement_downgrade_and_ppo_isolation(): void
    {
        $now = CarbonImmutable::now();
        $seatService = app(BusinessStaffSeatService::class);

        // 1. Monthly Business with 3 seats
        $mBiz = $this->createMonthlyBusiness('StaffQuotaBiz', 3, $now);

        // Initial Owner bootstrap
        $owner = User::factory()->create(['name' => 'Owner']);
        $seatService->addMember($mBiz, $owner, 'owner', true);
        $this->assertSame(1, $seatService->getActiveStaffCount($mBiz));
        $this->assertSame(3, $seatService->getStaffLimit($mBiz));
        $this->assertTrue($seatService->canAddStaffMember($mBiz));

        // Add 2 operators -> reaches capacity (3/3)
        $op1 = User::factory()->create();
        $op2 = User::factory()->create();
        $seatService->addMember($mBiz, $op1, 'operator', true);
        $seatService->addMember($mBiz, $op2, 'operator', true);

        $this->assertSame(3, $seatService->getActiveStaffCount($mBiz));
        $this->assertFalse($seatService->canAddStaffMember($mBiz));

        // 4th addition throws STAFF_LIMIT_EXCEEDED
        $op3 = User::factory()->create();
        try {
            $seatService->addMember($mBiz, $op3, 'operator', true);
            $this->fail('Adding member beyond seat limit must throw exception');
        } catch (LogicException $e) {
            $this->assertStringContainsString('STAFF_LIMIT_EXCEEDED', $e->getMessage());
        }

        // Adding as INACTIVE succeeds
        $inactiveOp = $seatService->addMember($mBiz, $op3, 'operator', false);
        $this->assertFalse($inactiveOp->is_active);
        $this->assertSame(3, $seatService->getActiveStaffCount($mBiz));

        // Activating while at capacity fails
        try {
            $seatService->activateMember($inactiveOp);
            $this->fail('Activating member beyond limit must throw exception');
        } catch (LogicException $e) {
            $this->assertStringContainsString('STAFF_LIMIT_EXCEEDED', $e->getMessage());
        }

        // Deactivating op1 allows activating op3
        BusinessMember::where('business_id', $mBiz->id)->where('user_id', $op1->id)->update(['is_active' => false]);
        $this->assertSame(2, $seatService->getActiveStaffCount($mBiz));
        $seatService->activateMember($inactiveOp);
        $this->assertTrue($inactiveOp->fresh()->is_active);
        $this->assertSame(3, $seatService->getActiveStaffCount($mBiz));

        // 2. Plan downgrade semantics:
        // Downgrade to plan with limit = 1. Existing 3 members are preserved, but new additions are blocked.
        $planVersionService = app(SubscriptionPlanVersionService::class);
        $sub = $mBiz->monthlySubscriptions()->first();
        $vLow = $planVersionService->supersedeOpenEnded($sub->plan_id, [
            'price_minor' => 300000,
            'currency' => 'PKR',
            'staff_limit' => 1,
            'features_snapshot' => ['orders' => true],
        ], $now, 'Low limit version');

        $sub->update(['plan_version_id' => $vLow->id]);

        $this->assertSame(1, $seatService->getStaffLimit($mBiz));
        $this->assertSame(3, $seatService->getActiveStaffCount($mBiz));
        $this->assertFalse($seatService->canAddStaffMember($mBiz));

        $op4 = User::factory()->create();
        try {
            $seatService->addMember($mBiz, $op4, 'operator', true);
            $this->fail('Adding member to over-limit downgraded business must fail');
        } catch (LogicException $e) {
            $this->assertStringContainsString('STAFF_LIMIT_EXCEEDED', $e->getMessage());
        }

        // 3. PPO Business isolation: Monthly limit is NOT applied
        $pBiz = $this->createPpoBusiness('PpoStaffBiz');
        $this->assertSame(5, $seatService->getStaffLimit($pBiz)); // Falls back to default 5
    }

    public function test_staff_invitation_endpoints_are_explicitly_not_delivered(): void
    {
        $owner = User::factory()->create();
        $biz = $this->createMonthlyBusiness('NoInviteBiz', 3, CarbonImmutable::now());
        BusinessMember::create(['business_id' => $biz->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // Verifies tenant invitation endpoints do NOT exist (fail closed with 404 / route not found)
        $this->actingAs($owner)->withHeader('X-Business-Id', $biz->id)
            ->postJson('/api/v1/staff/invite', ['email' => 'new@example.com', 'role' => 'operator'])
            ->assertNotFound();

        $this->actingAs($owner)->withHeader('X-Business-Id', $biz->id)
            ->postJson('/api/v1/business/members/invite', ['email' => 'new@example.com'])
            ->assertNotFound();
    }

    private function createMonthlyBusiness(string $name, int $staffLimit, CarbonImmutable $now): Business
    {
        $business = Business::create([
            'name' => $name.' '.Str::random(5),
            'slug' => Str::slug($name).'-'.Str::random(5),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);

        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            $now->subMonth(),
            'Monthly contract'
        );

        $plan = Plan::create([
            'id' => 'plan-'.Str::random(8),
            'name' => 'Monthly Plan '.$name,
            'slug' => 'plan-'.Str::slug($name).'-'.Str::random(5),
            'price_monthly' => 1000,
            'currency' => 'PKR',
            'max_staff_users' => $staffLimit,
            'features' => [],
        ]);

        $version = app(SubscriptionPlanVersionService::class)->create(
            $plan->id,
            [
                'price_minor' => 100000,
                'currency' => 'PKR',
                'staff_limit' => $staffLimit,
                'features_snapshot' => ['orders' => true],
            ],
            $now->subMonth(),
            'Version 1'
        );

        app(BusinessSubscriptionService::class)->startTrial(
            $business->id,
            $version->id,
            $now
        );

        return $business;
    }

    private function createPpoBusiness(string $name): Business
    {
        $business = Business::create([
            'name' => $name.' '.Str::random(5),
            'slug' => Str::slug($name).'-'.Str::random(5),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);

        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            CarbonImmutable::now()->subMonth(),
            'PPO contract'
        );

        return $business;
    }

    private function createFinalizedMonthlyInvoice(Business $business, int $amountMinor, string $currency, CarbonImmutable $now): SubscriptionInvoice
    {
        $sub = $business->monthlySubscriptions()->first();

        return SubscriptionInvoice::create([
            'business_id' => $business->id,
            'subscription_id' => $sub?->id,
            'plan_version_id' => $sub?->plan_version_id,
            'invoice_number' => 'INV-'.Str::random(8),
            'currency' => $currency,
            'amount_minor' => $amountMinor,
            'adjustments_minor' => 0,
            'final_payable_minor' => $amountMinor,
            'settled_minor' => 0,
            'outstanding_minor' => $amountMinor,
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'period_start' => $now,
            'period_end' => $now->addMonth(),
            'issued_at' => $now,
            'due_at' => $now->addDays(7),
            'finalized_at' => $now,
            'plan_snapshot' => ['plan_id' => $sub?->plan_id, 'price_minor' => $amountMinor],
            'receiving_accounts_snapshot' => [],
        ]);
    }

    private function createFinalizedPpoStatement(Business $business, int $amountMinor, string $currency, CarbonImmutable $now): BusinessBillingStatement
    {
        $statement = app(CommercialStatementService::class)->generateDraft(
            $business->id,
            $now->subDays(7),
            $now,
            'admin-test'
        );

        app(CommercialAdjustmentService::class)->add($business->id, [
            'business_billing_statement_id' => $statement->id,
            'amount_minor' => $amountMinor,
            'adjustment_type' => 'correction',
            'currency' => $currency,
            'reason' => 'Fixture adjustment',
        ]);

        return app(CommercialStatementService::class)->finalize($statement, 'admin-test', 'Statement close');
    }

    private function jpeg(): string
    {
        return base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAEFAqf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/Aaf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/Aaf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAY/Ap//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/IV//2gAMAwEAAgADAAAAEP/EABQRAQAAAAAAAAAAAAAAAAAAABD/2gAIAQMBAT8QH//EABQRAQAAAAAAAAAAAAAAAAAAABD/2gAIAQIBAT8QH//EABQQAQAAAAAAAAAAAAAAAAAAABD/2gAIAQEAAT8QH//Z', true) ?: '';
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true) ?: '';
    }
}
