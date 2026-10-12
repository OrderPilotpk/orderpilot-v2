<?php

namespace App\Domain\CommercialBilling;

use App\Models\BusinessBillingStatement;
use App\Models\CommercialBillingCollection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CommercialCollectionService
{
    public function __construct(private readonly CommercialAuditService $audit, private readonly CommercialStatementService $statements) {}

    public function record(string $businessId, string $statementId, int $amountMinor, array $attributes = []): CommercialBillingCollection
    {
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('COMMERCIAL_COLLECTION_AMOUNT_INVALID: Collection amount must be positive minor units.');
        }

        return DB::transaction(function () use ($businessId, $statementId, $amountMinor, $attributes): CommercialBillingCollection {
            $statement = BusinessBillingStatement::withoutGlobalScopes()->lockForUpdate()->findOrFail($statementId);
            $this->assertStatementBusiness($statement, $businessId);
            if ($statement->statement_status !== BusinessBillingStatement::STATUS_FINALIZED) {
                throw new CommercialAccountingException('COMMERCIAL_COLLECTION_REQUIRES_FINALIZED: Collections require a finalized statement.');
            }
            $key = $attributes['idempotency_key'] ?? null;
            if ($key) {
                $existing = CommercialBillingCollection::withoutGlobalScopes()->where('business_id', $businessId)->where('idempotency_key', $key)->first();
                if ($existing) {
                    return $existing;
                }
            }
            $outstanding = (int) $statement->final_payable_minor - (int) $statement->settled_minor;
            if ($amountMinor > $outstanding) {
                throw new CommercialAccountingException('COMMERCIAL_COLLECTION_OVERPAYMENT: Collection exceeds statement outstanding amount.');
            }
            try {
                $collection = CommercialBillingCollection::withoutGlobalScopes()->create([
                    'business_id' => $businessId,
                    'business_billing_statement_id' => $statement->id,
                    'amount_minor' => $amountMinor,
                    'currency' => strtoupper((string) ($attributes['currency'] ?? $statement->currency)),
                    'status' => CommercialBillingCollection::STATUS_RECORDED,
                    'collected_at' => $attributes['collected_at'] ?? now(),
                    'reference' => $attributes['reference'] ?? null,
                    'notes' => $attributes['notes'] ?? null,
                    'recorded_by_type' => $attributes['recorded_by_type'] ?? 'user',
                    'recorded_by_id' => $attributes['recorded_by_id'] ?? null,
                    'idempotency_key' => $key,
                ]);
            } catch (QueryException $exception) {
                if (! $key || ! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                return CommercialBillingCollection::withoutGlobalScopes()->where('business_id', $businessId)->where('idempotency_key', $key)->firstOrFail();
            }
            $this->statements->recalculateCollectionTotals($statement);
            $this->audit->record($businessId, 'collection_recorded', $collection, $collection->recorded_by_type, $collection->recorded_by_id, $collection->notes, $collection->reference, null, ['amount_minor' => $amountMinor], $key);

            return $collection;
        });
    }

    public function reverse(string $businessId, string $collectionId, string $reason, array $attributes = []): CommercialBillingCollection
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('COMMERCIAL_COLLECTION_REVERSAL_REASON_REQUIRED: Reversal reason is required.');
        }

        return DB::transaction(function () use ($businessId, $collectionId, $reason, $attributes): CommercialBillingCollection {
            $original = CommercialBillingCollection::withoutGlobalScopes()->lockForUpdate()->findOrFail($collectionId);
            if ($original->business_id !== $businessId || $original->status !== CommercialBillingCollection::STATUS_RECORDED || $original->amount_minor <= 0) {
                throw new CommercialAccountingException('COMMERCIAL_COLLECTION_INVALID_REVERSAL: Collection is not reversible for this business.');
            }
            $statement = BusinessBillingStatement::withoutGlobalScopes()->lockForUpdate()->findOrFail($original->business_billing_statement_id);
            if ($statement->business_id !== $businessId) {
                throw new CommercialAccountingException('COMMERCIAL_CROSS_TENANT_REFERENCE: Statement belongs to another business.');
            }
            $existing = CommercialBillingCollection::withoutGlobalScopes()->where('reversal_of_id', $original->id)->first();
            if ($existing) {
                return $existing;
            }
            $reversal = CommercialBillingCollection::withoutGlobalScopes()->create([
                'business_id' => $businessId,
                'business_billing_statement_id' => $statement->id,
                'reversal_of_id' => $original->id,
                'amount_minor' => -((int) $original->amount_minor),
                'currency' => $original->currency,
                'status' => CommercialBillingCollection::STATUS_REVERSAL,
                'collected_at' => now(),
                'reference' => $attributes['reference'] ?? null,
                'notes' => $reason,
                'recorded_by_type' => $attributes['recorded_by_type'] ?? 'user',
                'recorded_by_id' => $attributes['recorded_by_id'] ?? null,
                'idempotency_key' => $attributes['idempotency_key'] ?? null,
                'reversal_reason' => $reason,
            ]);
            $this->statements->recalculateCollectionTotals($statement);
            $this->audit->record($businessId, 'collection_reversed', $reversal, $reversal->recorded_by_type, $reversal->recorded_by_id, $reason, $reversal->reference, ['original_collection_id' => $original->id], ['amount_minor' => $reversal->amount_minor]);

            return $reversal;
        });
    }

    private function assertStatementBusiness(BusinessBillingStatement $statement, string $businessId): void
    {
        if ($statement->business_id !== $businessId) {
            throw new CommercialAccountingException('COMMERCIAL_CROSS_TENANT_REFERENCE: Statement belongs to another business.');
        }
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
