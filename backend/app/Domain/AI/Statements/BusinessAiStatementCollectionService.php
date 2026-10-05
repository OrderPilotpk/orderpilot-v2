<?php

namespace App\Domain\AI\Statements;

use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiStatementCollection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class BusinessAiStatementCollectionService
{
    public function recordCollection(string $statementId, int $amountMinor, ?string $paymentMethod = null, ?string $reference = null, ?string $notes = null, string $recordedByType = 'super_admin', ?string $recordedById = null): BusinessAiBillingStatement
    {
        if ($amountMinor <= 0) {
            throw new BillingStatementException('Collection amount must be positive.');
        }

        $ref = $reference !== null ? trim($reference) : null;
        if ($ref === null || $ref === '') {
            throw new BillingStatementException('An idempotency reference is required for recording a collection.');
        }

        try {
            return DB::transaction(function () use ($statementId, $amountMinor, $paymentMethod, $ref, $notes, $recordedByType, $recordedById) {
                $statement = BusinessAiBillingStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();
                $this->assertCollectible($statement);

                $existing = BusinessAiStatementCollection::query()
                    ->where('billing_statement_id', $statement->id)
                    ->where('idempotency_key', $ref)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return $statement;
                }

                if ($amountMinor > $statement->outstanding_amount_minor) {
                    throw new BillingStatementException('Collection cannot exceed the outstanding statement amount.');
                }
                BusinessAiStatementCollection::query()->create([
                    'billing_statement_id' => $statement->id,
                    'amount_minor' => $amountMinor,
                    'currency' => $statement->currency,
                    'payment_method' => $paymentMethod,
                    'reference' => $ref,
                    'idempotency_key' => $ref,
                    'notes' => $notes,
                    'collected_at' => now(),
                    'recorded_by_type' => $recordedByType,
                    'recorded_by_id' => $recordedById,
                    'status' => BusinessAiStatementCollection::STATUS_RECORDED,
                ]);

                return $this->recompute($statement);
            });
        } catch (\Throwable $e) {
            if ($this->isUniqueViolation($e)) {
                return BusinessAiBillingStatement::query()->whereKey($statementId)->firstOrFail();
            }
            throw $e;
        }
    }

    private function isUniqueViolation(\Throwable $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return true;
        }
        if ($e instanceof QueryException) {
            $code = (string) $e->getCode();
            $msg = $e->getMessage();

            return $code === '23505'
                || $code === '23000'
                || str_contains($msg, '23505')
                || str_contains($msg, 'UNIQUE constraint failed')
                || str_contains($msg, 'duplicate key value');
        }

        return false;
    }

    public function reverseCollection(string $collectionId, string $reason): BusinessAiBillingStatement
    {
        if (trim($reason) === '') {
            throw new BillingStatementException('Collection reversal requires a reason.');
        }

        return DB::transaction(function () use ($collectionId, $reason) {
            $collection = BusinessAiStatementCollection::query()->whereKey($collectionId)->lockForUpdate()->firstOrFail();
            if ($collection->status !== BusinessAiStatementCollection::STATUS_RECORDED) {
                throw new BillingStatementException('Only recorded collections may be reversed.');
            }
            $statement = BusinessAiBillingStatement::query()->whereKey($collection->billing_statement_id)->lockForUpdate()->firstOrFail();
            $collection->forceFill(['status' => BusinessAiStatementCollection::STATUS_REVERSED, 'reversed_at' => now(), 'reversal_reason' => $reason])->save();

            return $this->recompute($statement);
        });
    }

    public function waiveOutstanding(string $statementId, string $reason, string $waivedByType = 'super_admin', ?string $waivedById = null): BusinessAiBillingStatement
    {
        if (trim($reason) === '') {
            throw new BillingStatementException('Waiver requires a reason.');
        }

        return DB::transaction(function () use ($statementId, $reason, $waivedByType, $waivedById) {
            $statement = BusinessAiBillingStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();
            if ($statement->statement_status !== BusinessAiBillingStatement::STATUS_FINALIZED) {
                throw new BillingStatementException('Only finalized statements may be waived.');
            }
            if ($statement->collection_status === BusinessAiBillingStatement::COLLECTION_PAID || $statement->collection_status === BusinessAiBillingStatement::COLLECTION_WAIVED) {
                throw new BillingStatementException('This statement has no outstanding receivable to waive.');
            }
            $statement->forceFill([
                'collection_status' => BusinessAiBillingStatement::COLLECTION_WAIVED,
                'outstanding_amount_minor' => 0, 'waived_at' => now(),
                'waived_by_type' => $waivedByType, 'waived_by_id' => $waivedById, 'waiver_reason' => $reason,
            ])->save();

            return $statement->refresh();
        });
    }

    public function voidStatement(string $statementId, string $reason, string $voidedByType = 'super_admin', ?string $voidedById = null): BusinessAiBillingStatement
    {
        if (trim($reason) === '') {
            throw new BillingStatementException('Voiding requires a reason.');
        }

        return DB::transaction(function () use ($statementId, $reason, $voidedByType, $voidedById) {
            $statement = BusinessAiBillingStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();
            if ($statement->statement_status === BusinessAiBillingStatement::STATUS_VOID) {
                return $statement;
            }
            $activeCollections = $statement->collections()->where('status', BusinessAiStatementCollection::STATUS_RECORDED)->exists();
            if ($activeCollections) {
                throw new BillingStatementException('Reverse active collections before voiding a statement.');
            }
            $statement->forceFill([
                'statement_status' => BusinessAiBillingStatement::STATUS_VOID,
                'active_period_key' => null, 'voided_at' => now(),
                'voided_by_type' => $voidedByType, 'voided_by_id' => $voidedById, 'void_reason' => $reason,
            ])->save();

            return $statement->refresh();
        });
    }

    private function assertCollectible(BusinessAiBillingStatement $statement): void
    {
        if ($statement->statement_status !== BusinessAiBillingStatement::STATUS_FINALIZED) {
            throw new BillingStatementException('Collections require a finalized statement.');
        }
        if ($statement->statement_type !== BusinessAiBillingStatement::TYPE_POSTPAID_STATEMENT) {
            throw new BillingStatementException('Prepaid summaries are not receivables.');
        }
        if (in_array($statement->collection_status, [BusinessAiBillingStatement::COLLECTION_WAIVED, BusinessAiBillingStatement::COLLECTION_PAID], true)) {
            throw new BillingStatementException('This statement cannot accept another collection.');
        }
    }

    private function recompute(BusinessAiBillingStatement $statement): BusinessAiBillingStatement
    {
        $settled = (int) $statement->collections()->where('status', BusinessAiStatementCollection::STATUS_RECORDED)->sum('amount_minor');
        $due = (int) $statement->final_payable_amount_minor;
        $outstanding = max(0, $due - $settled);
        $status = $settled === 0 ? BusinessAiBillingStatement::COLLECTION_UNPAID
            : ($outstanding === 0 ? BusinessAiBillingStatement::COLLECTION_PAID : BusinessAiBillingStatement::COLLECTION_PARTIALLY_PAID);
        $statement->forceFill(['settled_amount_minor' => $settled, 'outstanding_amount_minor' => $outstanding, 'collection_status' => $status])->save();

        return $statement->refresh();
    }
}
