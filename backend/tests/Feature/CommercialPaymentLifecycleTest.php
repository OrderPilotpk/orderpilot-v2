<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentAllocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class CommercialPaymentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private int $periodOffset = 1;

    public function test_submission_is_pending_idempotent_audited_and_does_not_settle_statement(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 1000);
        $attributes = [
            'amount_minor' => 400,
            'currency' => 'pkr',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'BANK-100',
            'notes' => 'Submitted by restaurant',
            'idempotency_key' => 'payment-submit-1',
        ];

        $first = $this->payments()->submit($business->id, $attributes, 'owner-1');
        $again = $this->payments()->submit($business->id, $attributes, 'owner-1');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(CommercialPayment::STATUS_PENDING, $first->status);
        $this->assertSame('PKR', $first->currency);
        $this->assertSame(0, CommercialPaymentAllocation::withoutGlobalScopes()->count());
        $this->assertSame(1000, $statement->fresh()->outstanding_minor);
        $this->assertDatabaseCount('commercial_payments', 1);
        $this->assertDatabaseHas('commercial_audit_records', [
            'business_id' => $business->id,
            'action' => 'payment_submitted',
            'actor_type' => 'user',
            'actor_id' => 'owner-1',
        ]);
    }

    public function test_submission_idempotency_key_is_bound_to_normalized_payment_intent(): void
    {
        $business = $this->business();
        $attributes = [
            'amount_minor' => 400,
            'currency' => 'pkr',
            'payment_method' => 'BANK_TRANSFER',
            'external_reference' => '  BANK-100  ',
            'idempotency_key' => 'payment-intent-1',
        ];
        $payment = $this->payments()->submit($business->id, $attributes, 'owner-1');

        $same = $this->payments()->submit($business->id, array_merge($attributes, [
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'BANK-100',
            'notes' => 'Retry metadata is descriptive only',
        ]), 'owner-2');
        $this->assertSame($payment->id, $same->id);

        foreach ([
            ['amount_minor' => 401],
            ['currency' => 'USD'],
            ['payment_method' => 'cash'],
            ['external_reference' => 'BANK-101'],
        ] as $differentIntent) {
            $this->assertDomainFailure(
                fn () => $this->payments()->submit($business->id, array_merge($attributes, $differentIntent), 'owner-1'),
                'IDEMPOTENCY_CONFLICT',
            );
        }
        $this->assertDatabaseCount('commercial_payments', 1);
    }

    public function test_second_business_can_reuse_payment_idempotency_key(): void
    {
        $firstBusiness = $this->business();
        $secondBusiness = $this->business();
        $attributes = [
            'amount_minor' => 400,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'BANK-100',
            'idempotency_key' => 'shared-payment-key',
        ];

        $first = $this->payments()->submit($firstBusiness->id, $attributes, 'owner-1');
        $second = $this->payments()->submit($secondBusiness->id, $attributes, 'owner-2');

        $this->assertNotSame($first->id, $second->id);
        $this->assertDatabaseCount('commercial_payments', 2);
    }

    public function test_verified_partial_payment_reduces_outstanding_and_retry_cannot_duplicate_allocation(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 1000);
        $payment = $this->submit($business, 400);
        $allocations = [['statement_id' => $statement->id, 'amount_minor' => 400]];

        $verified = $this->payments()->verify($payment->id, $allocations, 'admin-1');
        $retried = $this->payments()->verify($payment->id, $allocations, 'admin-2');

        $this->assertSame(CommercialPayment::STATUS_VERIFIED, $verified->status);
        $this->assertSame($verified->id, $retried->id);
        $this->assertSame(1, CommercialPaymentAllocation::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->count());
        $this->assertSame(400, $statement->fresh()->settled_minor);
        $this->assertSame(600, $statement->fresh()->outstanding_minor);
        $this->assertSame(BusinessBillingStatement::COLLECTION_PARTIAL, $statement->fresh()->collection_status);
        $this->assertDatabaseHas('commercial_audit_records', ['action' => 'payment_verified', 'actor_id' => 'admin-1']);
    }

    public function test_verified_payment_replay_requires_the_original_allocation_set(): void
    {
        $business = $this->business();
        $first = $this->finalizedStatement($business, 500);
        $second = $this->finalizedStatement($business, 400);
        $third = $this->finalizedStatement($business, 700);
        $payment = $this->submit($business, 700);
        $original = [
            ['statement_id' => $first->id, 'amount_minor' => 500],
            ['statement_id' => $second->id, 'amount_minor' => 200],
        ];

        $verified = $this->payments()->verify($payment->id, $original, 'admin-1');
        $replayed = $this->payments()->verify($payment->id, array_reverse($original), 'admin-2');

        $this->assertSame($verified->id, $replayed->id);
        $this->assertSame(2, CommercialPaymentAllocation::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->count());
        $this->assertSame(1, $this->auditCount('payment_verified', $payment->id));
        $this->assertDomainFailure(
            fn () => $this->payments()->verify($payment->id, [
                ['statement_id' => $first->id, 'amount_minor' => 400],
                ['statement_id' => $second->id, 'amount_minor' => 300],
            ], 'admin-3'),
            'VERIFICATION_CONFLICT',
        );
        $this->assertDomainFailure(
            fn () => $this->payments()->verify($payment->id, [
                ['statement_id' => $third->id, 'amount_minor' => 700],
            ], 'admin-4'),
            'VERIFICATION_CONFLICT',
        );
        $this->assertSame(2, CommercialPaymentAllocation::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->count());
        $this->assertSame(1, $this->auditCount('payment_verified', $payment->id));
    }

    public function test_one_payment_can_be_allocated_across_multiple_finalized_statements(): void
    {
        $business = $this->business();
        $first = $this->finalizedStatement($business, 500);
        $second = $this->finalizedStatement($business, 400);
        $payment = $this->submit($business, 700);

        $this->payments()->verify($payment->id, [
            ['statement_id' => $first->id, 'amount_minor' => 500],
            ['statement_id' => $second->id, 'amount_minor' => 200],
        ], 'admin-1');

        $this->assertSame(0, $first->fresh()->outstanding_minor);
        $this->assertSame(200, $second->fresh()->outstanding_minor);
        $this->assertSame(2, $payment->allocations()->count());
    }

    public function test_one_statement_can_receive_multiple_verified_payments(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 500);
        $first = $this->submit($business, 200);
        $second = $this->submit($business, 200);

        $this->payments()->verify($first->id, [['statement_id' => $statement->id, 'amount_minor' => 200]], 'admin-1');
        $this->payments()->verify($second->id, [['statement_id' => $statement->id, 'amount_minor' => 200]], 'admin-1');

        $this->assertSame(400, $statement->fresh()->settled_minor);
        $this->assertSame(100, $statement->fresh()->outstanding_minor);
        $this->assertSame(2, CommercialPaymentAllocation::withoutGlobalScopes()->where('business_billing_statement_id', $statement->id)->count());
    }

    public function test_verification_rejects_invalid_totals_duplicate_statements_and_overallocation(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 500);

        $this->assertDomainFailure(
            fn () => $this->payments()->verify($this->submit($business, 400)->id, [['statement_id' => $statement->id, 'amount_minor' => 300]], 'admin-1'),
            'ALLOCATION_TOTAL_MISMATCH',
        );
        $this->assertDomainFailure(
            fn () => $this->payments()->verify($this->submit($business, 600)->id, [['statement_id' => $statement->id, 'amount_minor' => 600]], 'admin-1'),
            'OVERALLOCATION',
        );

        $payment = $this->submit($business, 400);
        try {
            $this->payments()->verify($payment->id, [
                ['statement_id' => $statement->id, 'amount_minor' => 200],
                ['statement_id' => $statement->id, 'amount_minor' => 200],
            ], 'admin-1');
            $this->fail('Duplicate statement allocation should fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('DUPLICATE_STATEMENT', $exception->getMessage());
        }
    }

    public function test_verification_rejects_cross_business_open_and_currency_mismatched_statements(): void
    {
        $business = $this->business();
        $otherBusiness = $this->business();
        $crossBusiness = $this->finalizedStatement($otherBusiness, 300);
        $open = $this->openStatement($business, 300);
        $usdBusiness = $this->business('USD');
        $usdStatement = $this->finalizedStatement($usdBusiness, 300);

        $this->assertDomainFailure(
            fn () => $this->payments()->verify($this->submit($business, 300)->id, [['statement_id' => $crossBusiness->id, 'amount_minor' => 300]], 'admin-1'),
            'CROSS_TENANT',
        );
        $this->assertDomainFailure(
            fn () => $this->payments()->verify($this->submit($business, 300)->id, [['statement_id' => $open->id, 'amount_minor' => 300]], 'admin-1'),
            'REQUIRES_FINALIZED',
        );

        $payment = $this->payments()->submit($usdBusiness->id, [
            'amount_minor' => 300,
            'currency' => 'PKR',
            'payment_method' => 'cash',
        ], 'owner-1');
        $this->assertDomainFailure(
            fn () => $this->payments()->verify($payment->id, [['statement_id' => $usdStatement->id, 'amount_minor' => 300]], 'admin-1'),
            'CURRENCY_MISMATCH',
        );
    }

    public function test_rejection_requires_reason_preserves_statement_and_cannot_later_verify(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 500);
        $payment = $this->submit($business, 500);

        $this->expectException(InvalidArgumentException::class);
        $this->payments()->reject($payment->id, '', 'admin-1');
    }

    public function test_rejected_payment_has_no_allocations_and_cannot_be_verified(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 500);
        $payment = $this->submit($business, 500);

        $rejected = $this->payments()->reject($payment->id, 'Reference not found', 'admin-1');

        $this->assertSame(CommercialPayment::STATUS_REJECTED, $rejected->status);
        $this->assertSame(500, $statement->fresh()->outstanding_minor);
        $this->assertSame(0, $payment->allocations()->count());
        $this->assertDomainFailure(
            fn () => $this->payments()->verify($payment->id, [['statement_id' => $statement->id, 'amount_minor' => 500]], 'admin-2'),
            'NOT_PENDING',
        );
        $this->assertDatabaseHas('commercial_audit_records', ['action' => 'payment_rejected', 'reason' => 'Reference not found']);
    }

    public function test_reversal_restores_outstanding_preserves_allocations_and_is_idempotent(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 500);
        $payment = $this->submit($business, 500);
        $this->payments()->verify($payment->id, [['statement_id' => $statement->id, 'amount_minor' => 500]], 'admin-1');

        $reversed = $this->payments()->reverse($payment->id, 'Verification mistake', 'admin-2');
        $retried = $this->payments()->reverse($payment->id, 'Repeated request', 'admin-3');

        $this->assertSame(CommercialPayment::STATUS_REVERSED, $reversed->status);
        $this->assertSame($reversed->id, $retried->id);
        $this->assertSame(500, $statement->fresh()->outstanding_minor);
        $this->assertSame(0, $statement->fresh()->settled_minor);
        $this->assertSame(1, CommercialPaymentAllocation::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->count());
        $this->assertDatabaseHas('commercial_audit_records', ['action' => 'payment_reversed', 'reason' => 'Verification mistake']);

        $pending = $this->submit($business, 100);
        $this->assertDomainFailure(fn () => $this->payments()->reverse($pending->id, 'Invalid', 'admin-1'), 'NOT_VERIFIED');
    }

    public function test_payment_allocations_are_append_only_and_reversal_preserves_them(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 500);
        $otherBusiness = $this->business();
        $otherStatement = $this->finalizedStatement($business, 100);
        $payment = $this->submit($business, 500);
        $otherPayment = $this->submit($otherBusiness, 100);
        $this->payments()->verify($payment->id, [['statement_id' => $statement->id, 'amount_minor' => 500]], 'admin-1');
        $allocation = CommercialPaymentAllocation::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->firstOrFail();

        $this->assertAllocationImmutable(function () use ($allocation): void {
            $allocation->amount_minor = 499;
            $allocation->save();
        });
        $this->assertAllocationImmutable(function () use ($allocation, $otherStatement): void {
            $allocation->business_billing_statement_id = $otherStatement->id;
            $allocation->save();
        });
        $this->assertAllocationImmutable(function () use ($allocation, $otherPayment): void {
            $allocation->commercial_payment_id = $otherPayment->id;
            $allocation->save();
        });
        $this->assertAllocationImmutable(function () use ($allocation, $otherBusiness): void {
            $allocation->business_id = $otherBusiness->id;
            $allocation->save();
        });
        $this->assertAllocationImmutable(fn () => $allocation->delete());

        $this->payments()->reverse($payment->id, 'Verification mistake', 'admin-2');
        $this->assertSame(1, CommercialPaymentAllocation::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->count());
    }

    public function test_legacy_collection_and_verified_payment_are_combined_without_double_counting(): void
    {
        $business = $this->business();
        $statement = $this->finalizedStatement($business, 1000);
        app(CommercialCollectionService::class)->record($business->id, $statement->id, 200, ['idempotency_key' => 'legacy-1']);
        $payment = $this->submit($business, 300);

        $this->payments()->verify($payment->id, [['statement_id' => $statement->id, 'amount_minor' => 300]], 'admin-1');

        $this->assertSame(500, $statement->fresh()->settled_minor);
        $this->assertSame(500, $statement->fresh()->outstanding_minor);
        app(CommercialStatementService::class)->recalculateCollectionTotals($statement->fresh());
        $this->assertSame(500, $statement->fresh()->settled_minor);
    }

    private function business(string $currency = 'PKR'): Business
    {
        $business = Business::create([
            'name' => 'Payment Lifecycle '.uniqid(),
            'slug' => 'payment-lifecycle-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => $currency,
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business);

        return $business;
    }

    private function finalizedStatement(Business $business, int $amountMinor): BusinessBillingStatement
    {
        $statement = $this->openStatement($business, $amountMinor);

        return app(CommercialStatementService::class)->finalize($statement, 'admin-setup', 'Test close');
    }

    private function openStatement(Business $business, int $amountMinor): BusinessBillingStatement
    {
        $end = now()->subDays($this->periodOffset++ * 3)->startOfDay();
        $start = $end->copy()->subDay();
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end, 'admin-setup');
        app(CommercialAdjustmentService::class)->add($business->id, [
            'business_billing_statement_id' => $statement->id,
            'amount_minor' => $amountMinor,
            'adjustment_type' => 'correction',
            'currency' => $business->currency,
            'reason' => 'Payment lifecycle fixture',
        ]);

        return $statement->fresh();
    }

    private function submit(Business $business, int $amountMinor): CommercialPayment
    {
        return $this->payments()->submit($business->id, [
            'amount_minor' => $amountMinor,
            'currency' => $business->currency,
            'payment_method' => 'bank_transfer',
            'external_reference' => 'PAY-'.uniqid(),
        ], 'owner-1');
    }

    private function payments(): CommercialPaymentService
    {
        return app(CommercialPaymentService::class);
    }

    private function assertDomainFailure(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail('Expected a commercial payment domain failure.');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function assertAllocationImmutable(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected allocation mutation to fail.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('ALLOCATION_IMMUTABLE', $exception->getMessage());
        }
    }

    private function auditCount(string $action, string $paymentId): int
    {
        return CommercialAuditRecord::withoutGlobalScopes()
            ->where('action', $action)
            ->where('auditable_type', CommercialPayment::class)
            ->where('auditable_id', $paymentId)
            ->count();
    }
}
