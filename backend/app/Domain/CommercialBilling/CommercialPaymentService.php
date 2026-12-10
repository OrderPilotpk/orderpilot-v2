<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentAllocation;
use App\Models\WalletTopUp;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CommercialPaymentService
{
    public function __construct(
        private readonly CommercialAuditService $audit,
        private readonly CommercialStatementService $statements,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function submit(string $businessId, array $attributes, string $actorId): CommercialPayment
    {
        $amountMinor = (int) ($attributes['amount_minor'] ?? 0);
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_AMOUNT_INVALID: Payment amount must be positive minor units.');
        }
        $currency = strtoupper(trim((string) ($attributes['currency'] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_CURRENCY_INVALID: Currency must be a three-letter code.');
        }
        $method = strtolower(trim((string) ($attributes['payment_method'] ?? '')));
        if (! in_array($method, CommercialPayment::METHODS, true)) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_METHOD_INVALID: Unsupported commercial payment method.');
        }
        $key = $this->normalizedNullableString($attributes['idempotency_key'] ?? null);
        $externalReference = $this->normalizedNullableString($attributes['external_reference'] ?? null);

        try {
            return DB::transaction(function () use ($businessId, $attributes, $actorId, $amountMinor, $currency, $method, $key, $externalReference): CommercialPayment {
                Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
                if ($key) {
                    $existing = CommercialPayment::withoutGlobalScopes()
                        ->where('business_id', $businessId)
                        ->where('idempotency_key', $key)
                        ->first();
                    if ($existing) {
                        return $this->assertSameSubmissionIntent($existing, $amountMinor, $currency, $method, $externalReference);
                    }
                }

                // Decided here, after the business row is locked: a switch to prepaid takes the same lock, so a claim can
                // never slip in beside it. A weekly-statement payment belongs to the old billing only.
                app(BillingModeService::class)->assertLegacyBilling($businessId, 'COMMERCIAL_PAYG_NO_STATEMENT_PAYMENTS', 'This restaurant pays from its prepaid wallet. Add funds with a wallet top-up instead.');

                // One bank transaction, one claim, across restaurants and across both payment paths: take the shared lock, then
                // look at the wallet top-ups. (Prepaid restaurants cannot submit here, so this is the only cross-path exposure.)
                if ($externalReference !== null) {
                    $referenceKey = app(ReferenceClaimLock::class)->acquire($method, $externalReference);
                    if (WalletTopUp::withoutGlobalScopes()->where('reference_key', $referenceKey)->exists()
                        // Monthly billing: a transfer behind a subscription payment, refund or payment exception cannot fund a statement payment.
                        || app(\App\Domain\CommercialBilling\Subscriptions\Payments\ReferenceClaims::class)->claimedBySubscriptionSide($referenceKey)) {
                        throw new CommercialAccountingException('COMMERCIAL_PAYMENT_REFERENCE_ALREADY_CLAIMED: This payment reference was already submitted.');
                    }
                }

                $payment = CommercialPayment::withoutGlobalScopes()->create([
                    'business_id' => $businessId,
                    'amount_minor' => $amountMinor,
                    'currency' => $currency,
                    'payment_method' => $method,
                    'external_reference' => $externalReference,
                    'status' => CommercialPayment::STATUS_PENDING,
                    'submitted_at' => now(),
                    'submitted_by_type' => 'user',
                    'submitted_by_id' => $actorId,
                    'idempotency_key' => $key,
                    'notes' => $attributes['notes'] ?? null,
                ]);

                $this->audit->record(
                    $businessId,
                    'payment_submitted',
                    $payment,
                    'user',
                    $actorId,
                    $payment->notes,
                    $payment->external_reference,
                    null,
                    ['amount_minor' => $amountMinor, 'currency' => $currency, 'payment_method' => $method, 'status' => $payment->status],
                    $key,
                );

                return $payment;
            });
        } catch (QueryException $exception) {
            if (! $key || ! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = CommercialPayment::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('idempotency_key', $key)
                ->firstOrFail();

            return $this->assertSameSubmissionIntent($existing, $amountMinor, $currency, $method, $externalReference);
        }
    }

    /** @param array<int, array{statement_id: string, amount_minor: int}> $allocations */
    public function verify(string $paymentId, array $allocations, string $actorId): CommercialPayment
    {
        $normalized = $this->validateAllocations($allocations);

        return DB::transaction(function () use ($paymentId, $normalized, $actorId): CommercialPayment {
            // Business row first (the same lock a billing-mode switch takes), then the payment and its statements.
            Business::query()->whereKey(CommercialPayment::withoutGlobalScopes()->findOrFail($paymentId)->business_id)->lockForUpdate()->firstOrFail();
            $payment = CommercialPayment::withoutGlobalScopes()->lockForUpdate()->findOrFail($paymentId);
            if ($payment->status === CommercialPayment::STATUS_VERIFIED) {
                $stored = CommercialPaymentAllocation::withoutGlobalScopes()
                    ->where('commercial_payment_id', $payment->id)
                    ->get(['business_billing_statement_id', 'amount_minor'])
                    ->map(fn (CommercialPaymentAllocation $allocation): array => [
                        'statement_id' => $allocation->business_billing_statement_id,
                        'amount_minor' => (int) $allocation->amount_minor,
                    ]);
                if ($this->canonicalAllocations($normalized)->all() !== $this->canonicalAllocations($stored)->all()) {
                    throw new CommercialAccountingException('COMMERCIAL_PAYMENT_VERIFICATION_CONFLICT: Verified payment allocations do not match the original verification intent.');
                }

                return $payment->fresh(['allocations.statement']);
            }
            if ($payment->status !== CommercialPayment::STATUS_PENDING) {
                throw new CommercialAccountingException('COMMERCIAL_PAYMENT_NOT_PENDING: Only pending payments can be verified.');
            }
            app(BillingModeService::class)->assertLegacyBilling((string) $payment->business_id, 'COMMERCIAL_PAYG_NO_STATEMENT_PAYMENTS', 'This restaurant pays from its prepaid wallet; a statement payment cannot be verified.');
            if ($normalized->sum('amount_minor') !== (int) $payment->amount_minor) {
                throw new CommercialAccountingException('COMMERCIAL_PAYMENT_ALLOCATION_TOTAL_MISMATCH: Allocations must equal the payment amount.');
            }

            $statementIds = $normalized->pluck('statement_id')->sort()->values();
            $statements = BusinessBillingStatement::withoutGlobalScopes()
                ->whereIn('id', $statementIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            if ($statements->count() !== $statementIds->count()) {
                throw new CommercialAccountingException('COMMERCIAL_PAYMENT_STATEMENT_INVALID: One or more target statements do not exist.');
            }

            foreach ($statementIds as $statementId) {
                $statement = $statements[$statementId];
                if ($statement->business_id !== $payment->business_id) {
                    throw new CommercialAccountingException('COMMERCIAL_CROSS_TENANT_REFERENCE: Statement belongs to another business.');
                }
                if ($statement->statement_status !== BusinessBillingStatement::STATUS_FINALIZED) {
                    throw new CommercialAccountingException('COMMERCIAL_PAYMENT_REQUIRES_FINALIZED: Payments can only be allocated to finalized statements.');
                }
                if (strtoupper((string) $statement->currency) !== $payment->currency) {
                    throw new CommercialAccountingException('COMMERCIAL_PAYMENT_CURRENCY_MISMATCH: Statement and payment currencies must match.');
                }

                $this->statements->recalculateCollectionTotals($statement);
                $amountMinor = (int) $normalized->firstWhere('statement_id', $statementId)['amount_minor'];
                if ($amountMinor > (int) $statement->fresh()->outstanding_minor) {
                    throw new CommercialAccountingException('COMMERCIAL_PAYMENT_OVERALLOCATION: Allocation exceeds statement outstanding amount.');
                }
            }

            foreach ($normalized as $allocation) {
                CommercialPaymentAllocation::withoutGlobalScopes()->create([
                    'commercial_payment_id' => $payment->id,
                    'business_billing_statement_id' => $allocation['statement_id'],
                    'business_id' => $payment->business_id,
                    'amount_minor' => $allocation['amount_minor'],
                ]);
            }

            $payment->update([
                'status' => CommercialPayment::STATUS_VERIFIED,
                'verified_at' => now(),
                'verified_by_type' => 'user',
                'verified_by_id' => $actorId,
            ]);
            foreach ($statements as $statement) {
                $this->statements->recalculateCollectionTotals($statement);
            }
            $this->audit->record(
                $payment->business_id,
                'payment_verified',
                $payment,
                'user',
                $actorId,
                null,
                $payment->external_reference,
                ['status' => CommercialPayment::STATUS_PENDING],
                ['status' => CommercialPayment::STATUS_VERIFIED, 'allocations' => $normalized->all()],
            );

            return $payment->fresh(['allocations.statement']);
        });
    }

    public function reject(string $paymentId, string $reason, string $actorId): CommercialPayment
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_REJECTION_REASON_REQUIRED: Rejection reason is required.');
        }

        return DB::transaction(function () use ($paymentId, $reason, $actorId): CommercialPayment {
            $payment = CommercialPayment::withoutGlobalScopes()->lockForUpdate()->findOrFail($paymentId);
            if ($payment->status !== CommercialPayment::STATUS_PENDING) {
                throw new CommercialAccountingException('COMMERCIAL_PAYMENT_NOT_PENDING: Only pending payments can be rejected.');
            }
            if ($payment->allocations()->exists()) {
                throw new CommercialAccountingException('COMMERCIAL_PAYMENT_HAS_ALLOCATIONS: A payment with allocations cannot be rejected.');
            }

            $payment->update([
                'status' => CommercialPayment::STATUS_REJECTED,
                'rejected_at' => now(),
                'rejected_by_type' => 'user',
                'rejected_by_id' => $actorId,
                'rejection_reason' => $reason,
            ]);
            $this->audit->record($payment->business_id, 'payment_rejected', $payment, 'user', $actorId, $reason, $payment->external_reference, ['status' => CommercialPayment::STATUS_PENDING], ['status' => CommercialPayment::STATUS_REJECTED]);

            return $payment->fresh();
        });
    }

    public function reverse(string $paymentId, string $reason, string $actorId): CommercialPayment
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_REVERSAL_REASON_REQUIRED: Reversal reason is required.');
        }

        return DB::transaction(function () use ($paymentId, $reason, $actorId): CommercialPayment {
            $payment = CommercialPayment::withoutGlobalScopes()->lockForUpdate()->findOrFail($paymentId);
            if ($payment->status === CommercialPayment::STATUS_REVERSED) {
                return $payment->fresh(['allocations.statement']);
            }
            if ($payment->status !== CommercialPayment::STATUS_VERIFIED) {
                throw new CommercialAccountingException('COMMERCIAL_PAYMENT_NOT_VERIFIED: Only verified payments can be reversed.');
            }

            $statementIds = $payment->allocations()->pluck('business_billing_statement_id')->sort()->values();
            $statements = BusinessBillingStatement::withoutGlobalScopes()
                ->whereIn('id', $statementIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $payment->update([
                'status' => CommercialPayment::STATUS_REVERSED,
                'reversed_at' => now(),
                'reversed_by_type' => 'user',
                'reversed_by_id' => $actorId,
                'reversal_reason' => $reason,
            ]);
            foreach ($statements as $statement) {
                $this->statements->recalculateCollectionTotals($statement);
            }
            $this->audit->record($payment->business_id, 'payment_reversed', $payment, 'user', $actorId, $reason, $payment->external_reference, ['status' => CommercialPayment::STATUS_VERIFIED], ['status' => CommercialPayment::STATUS_REVERSED]);

            return $payment->fresh(['allocations.statement']);
        });
    }

    /** @param array<int, array{statement_id: string, amount_minor: int}> $allocations */
    private function validateAllocations(array $allocations): Collection
    {
        if ($allocations === []) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_ALLOCATIONS_REQUIRED: At least one allocation is required.');
        }

        $normalized = collect($allocations)->map(function (array $allocation): array {
            $statementId = trim((string) ($allocation['statement_id'] ?? ''));
            $amountMinor = (int) ($allocation['amount_minor'] ?? 0);
            if ($statementId === '' || $amountMinor <= 0) {
                throw new InvalidArgumentException('COMMERCIAL_PAYMENT_ALLOCATION_INVALID: Statement and positive amount are required.');
            }

            return ['statement_id' => $statementId, 'amount_minor' => $amountMinor];
        });
        if ($normalized->pluck('statement_id')->unique()->count() !== $normalized->count()) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_DUPLICATE_STATEMENT: A statement may only appear once per verification.');
        }

        return $normalized;
    }

    private function assertSameSubmissionIntent(CommercialPayment $payment, int $amountMinor, string $currency, string $method, ?string $externalReference): CommercialPayment
    {
        $existingIntent = [
            'amount_minor' => (int) $payment->amount_minor,
            'currency' => strtoupper(trim((string) $payment->currency)),
            'payment_method' => strtolower(trim((string) $payment->payment_method)),
            'external_reference' => $this->normalizedNullableString($payment->external_reference),
        ];
        $requestedIntent = [
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'payment_method' => $method,
            'external_reference' => $externalReference,
        ];
        if ($existingIntent !== $requestedIntent) {
            throw new CommercialAccountingException('COMMERCIAL_PAYMENT_IDEMPOTENCY_CONFLICT: Idempotency key has already been used for a different payment intent.');
        }

        return $payment;
    }

    /** @param Collection<int, array{statement_id: string, amount_minor: int}> $allocations */
    private function canonicalAllocations(Collection $allocations): Collection
    {
        return $allocations
            ->map(fn (array $allocation): array => [
                'statement_id' => (string) $allocation['statement_id'],
                'amount_minor' => (int) $allocation['amount_minor'],
            ])
            ->sortBy('statement_id')
            ->values();
    }

    private function normalizedNullableString(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
