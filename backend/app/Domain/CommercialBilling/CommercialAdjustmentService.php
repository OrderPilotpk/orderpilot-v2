<?php

namespace App\Domain\CommercialBilling;

use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\OrderBillingEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CommercialAdjustmentService
{
    public function __construct(private readonly CommercialAuditService $audit, private readonly CommercialStatementService $statements) {}

    public function add(string $businessId, array $attributes): BillingAdjustment
    {
        $amount = $attributes['amount_minor'] ?? null;
        $reason = trim((string) ($attributes['reason'] ?? ''));
        if (! is_int($amount) || $amount === 0) {
            throw new InvalidArgumentException('COMMERCIAL_ADJUSTMENT_AMOUNT_INVALID: A non-zero integer minor amount is required.');
        }
        if ($reason === '') {
            throw new InvalidArgumentException('COMMERCIAL_ADJUSTMENT_REASON_REQUIRED: Adjustment reason is required.');
        }

        return DB::transaction(function () use ($businessId, $attributes, $amount, $reason): BillingAdjustment {
            $idempotency = $attributes['idempotency_key'] ?? null;
            if ($idempotency) {
                $existing = BillingAdjustment::withoutGlobalScopes()->where('business_id', $businessId)->where('idempotency_key', $idempotency)->first();
                if ($existing) {
                    return $existing;
                }
            }
            Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $statement = null;
            if (! empty($attributes['business_billing_statement_id'])) {
                $statement = BusinessBillingStatement::withoutGlobalScopes()->lockForUpdate()->findOrFail($attributes['business_billing_statement_id']);
                if ($statement->business_id !== $businessId) {
                    throw new CommercialAccountingException('COMMERCIAL_CROSS_TENANT_REFERENCE: Statement belongs to another business.');
                }
                if ($statement->statement_status !== BusinessBillingStatement::STATUS_OPEN) {
                    throw new CommercialAccountingException('COMMERCIAL_STATEMENT_FROZEN: Finalized statements require an explicit future-period accounting event.');
                }
            }
            $entry = null;
            if (! empty($attributes['order_billing_entry_id'])) {
                $entry = OrderBillingEntry::withoutGlobalScopes()->lockForUpdate()->findOrFail($attributes['order_billing_entry_id']);
                if ($entry->business_id !== $businessId) {
                    throw new CommercialAccountingException('COMMERCIAL_CROSS_TENANT_REFERENCE: Billing entry belongs to another business.');
                }
                $isClaimed = BusinessBillingStatementItem::withoutGlobalScopes()
                    ->where('order_billing_entry_id', $entry->id)
                    ->exists();
                if ($isClaimed) {
                    throw new CommercialAccountingException('COMMERCIAL_STATEMENT_FROZEN: Finalized statement entries cannot receive in-place adjustments.');
                }
            }

            try {
                $adjustment = BillingAdjustment::withoutGlobalScopes()->create([
                    'business_id' => $businessId,
                    'order_billing_entry_id' => $entry?->id,
                    'business_billing_statement_id' => $statement?->id,
                    'adjustment_type' => (string) ($attributes['adjustment_type'] ?? BillingAdjustment::TYPE_MANUAL),
                    'amount_minor' => $amount,
                    'currency' => strtoupper((string) ($attributes['currency'] ?? 'PKR')),
                    'reason' => $reason,
                    'reference' => $attributes['reference'] ?? null,
                    'recorded_by_type' => $attributes['recorded_by_type'] ?? 'user',
                    'recorded_by_id' => $attributes['recorded_by_id'] ?? null,
                    'idempotency_key' => $idempotency,
                    'metadata' => $attributes['metadata'] ?? null,
                ]);
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception) || ! $idempotency) {
                    throw $exception;
                }

                return BillingAdjustment::withoutGlobalScopes()->where('business_id', $businessId)->where('idempotency_key', $idempotency)->firstOrFail();
            }

            $this->audit->record($businessId, 'adjustment_added', $adjustment, $adjustment->recorded_by_type, $adjustment->recorded_by_id, $reason, $adjustment->reference, null, ['amount_minor' => $amount, 'type' => $adjustment->adjustment_type], $idempotency);
            if ($statement) {
                $this->statements->refreshOpen($statement);
            }

            return $adjustment;
        });
    }

    public function reverse(string $businessId, string $adjustmentId, string $reason, array $actor = []): BillingAdjustment
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('COMMERCIAL_ADJUSTMENT_REVERSAL_REASON_REQUIRED: Reversal reason is required.');
        }

        return DB::transaction(function () use ($businessId, $adjustmentId, $reason, $actor): BillingAdjustment {
            $original = BillingAdjustment::withoutGlobalScopes()->lockForUpdate()->findOrFail($adjustmentId);
            if ($original->business_id !== $businessId) {
                throw new CommercialAccountingException('COMMERCIAL_CROSS_TENANT_REFERENCE: Adjustment belongs to another business.');
            }
            if ($original->adjustment_type === BillingAdjustment::TYPE_REVERSAL) {
                throw new CommercialAccountingException('COMMERCIAL_ADJUSTMENT_INVALID: A reversal cannot be reversed directly.');
            }
            $existing = BillingAdjustment::withoutGlobalScopes()->where('reversal_of_id', $original->id)->first();
            if ($existing) {
                return $existing;
            }
            $statement = $original->statement()->withoutGlobalScopes()->lockForUpdate()->first();
            if ($statement && $statement->statement_status !== BusinessBillingStatement::STATUS_OPEN) {
                throw new CommercialAccountingException('COMMERCIAL_STATEMENT_FROZEN: Finalized statement adjustment cannot be reversed in place.');
            }
            $reversal = BillingAdjustment::withoutGlobalScopes()->create([
                'business_id' => $businessId,
                'order_billing_entry_id' => $original->order_billing_entry_id,
                'business_billing_statement_id' => $original->business_billing_statement_id,
                'reversal_of_id' => $original->id,
                'adjustment_type' => BillingAdjustment::TYPE_REVERSAL,
                'amount_minor' => -((int) $original->amount_minor),
                'currency' => $original->currency,
                'reason' => $reason,
                'reference' => $actor['reference'] ?? null,
                'recorded_by_type' => $actor['recorded_by_type'] ?? 'user',
                'recorded_by_id' => $actor['recorded_by_id'] ?? null,
                'idempotency_key' => $actor['idempotency_key'] ?? null,
                'metadata' => ['reversal_of_id' => $original->id],
            ]);
            $this->audit->record($businessId, 'adjustment_reversed', $reversal, $reversal->recorded_by_type, $reversal->recorded_by_id, $reason, $reversal->reference, ['original_adjustment_id' => $original->id], ['amount_minor' => $reversal->amount_minor]);
            if ($statement) {
                $this->statements->refreshOpen($statement);
            }

            return $reversal;
        });
    }

    public function waive(string $businessId, int $amountMinor, string $reason, array $actor = []): BillingAdjustment
    {
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('COMMERCIAL_WAIVER_AMOUNT_INVALID: Waiver amount must be positive minor units.');
        }

        return $this->add($businessId, [
            'adjustment_type' => BillingAdjustment::TYPE_WAIVER,
            'amount_minor' => -$amountMinor,
            'business_billing_statement_id' => $actor['statement_id'] ?? null,
            'reason' => $reason,
            'currency' => $actor['currency'] ?? 'PKR',
            'recorded_by_type' => $actor['recorded_by_type'] ?? 'user',
            'recorded_by_id' => $actor['recorded_by_id'] ?? null,
            'idempotency_key' => $actor['idempotency_key'] ?? null,
            'reference' => $actor['reference'] ?? null,
        ]);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
