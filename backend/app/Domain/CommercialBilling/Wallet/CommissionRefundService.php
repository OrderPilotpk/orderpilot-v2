<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\CommercialAuditService;
use App\Models\Business;
use App\Models\CommercialAuditRecord;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * SuperAdmin-only FULL reversal of the wallet commission of one order (billing contract §8, decision D6).
 *
 * - Only a SuperAdmin; never the restaurant (it may ask support for a review, it never credits itself).
 * - Full refund of the commission that was debited for the order; partial refunds are out of scope. Food or order money is
 *   never refunded here, and the order's status is not changed.
 * - Exactly once: the wallet allows one reversal per debit; all refunds of a restaurant are serialized on its row; the
 *   request's idempotency key is unique per restaurant (application check under that lock, backed by a partial unique index),
 *   so a retry returns the first result and the same key can never refund a second, different order.
 * - Recorded twice, both append-only: the wallet `reversal` row (references the original debit) and a commercial audit record
 *   (actor, reason code, reason, original debit, amount, order status), which cannot be updated.
 * - Reporting: wallet commission totals are already net of reversals at the time the reversal is posted
 *   (CommercialAdminReadService::walletLedgerNets); the overview also reports the reversed amount separately.
 */
final class CommissionRefundService
{
    public const AUDIT_ACTION = 'wallet_commission_refunded';

    public const REASON_CODES = ['dispute_upheld', 'incorrect_charge', 'duplicate_charge', 'administrative_correction'];

    public function __construct(
        private readonly WalletOrderLifecycle $lifecycle,
        private readonly WalletService $wallet,
        private readonly CommercialAuditService $audit,
    ) {}

    /** @throws CommissionRefundException */
    public function refund(string $businessId, string $orderId, string $reasonCode, string $reason, string $idempotencyKey, string $actorId): CommissionRefundResult
    {
        $actor = User::query()->find($actorId);
        if (! $actor || ! $actor->is_superadmin) {
            throw new CommissionRefundException('COMMISSION_REFUND_FORBIDDEN', 'Only a SuperAdmin can refund a commission.', 403);
        }
        if (! in_array($reasonCode, self::REASON_CODES, true)) {
            throw new CommissionRefundException('COMMISSION_REFUND_REASON_INVALID', 'Choose one of: '.implode(', ', self::REASON_CODES).'.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new CommissionRefundException('COMMISSION_REFUND_REASON_REQUIRED', 'Describe the reason for the refund in 3 to 500 characters.');
        }
        $idempotencyKey = trim($idempotencyKey);
        if (mb_strlen($idempotencyKey) < 8 || mb_strlen($idempotencyKey) > 160) {
            throw new CommissionRefundException('COMMISSION_REFUND_KEY_INVALID', 'An idempotency key of 8 to 160 characters is required.');
        }

        try {
            return DB::transaction(fn (): CommissionRefundResult => $this->refundLocked($businessId, $orderId, $reasonCode, $reason, $idempotencyKey, $actorId));
        } catch (QueryException $exception) {
            // The partial unique index (business, key) on refund audit rows caught a second refund under the same key that got
            // past the business lock. The whole transaction (including its wallet reversal) was rolled back.
            if (str_contains(strtolower($exception->getMessage()), 'unique') || in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new CommissionRefundException('COMMISSION_REFUND_KEY_REUSED', 'This idempotency key was already used for another refund. Nothing was changed.', 409);
            }

            throw $exception;
        }
    }

    /** The refund itself, inside the transaction. */
    private function refundLocked(string $businessId, string $orderId, string $reasonCode, string $reason, string $idempotencyKey, string $actorId): CommissionRefundResult
    {
        // All refunds of one restaurant are serialized on its row, so the idempotency check below cannot race with a refund
        // of ANOTHER order under the same key. Lock order business → order → wallet, as order creation and listing do.
        // A plain SELECT ... FOR UPDATE (not wrapped in EXISTS), so the row lock is taken on every database.
        if (Business::query()->whereKey($businessId)->lockForUpdate()->value('id') === null) {
            throw new CommissionRefundException('COMMISSION_REFUND_ORDER_NOT_FOUND', 'No such order for this restaurant.', 404);
        }
        // The order belongs to this restaurant, or it does not exist for this request (no cross-tenant probing).
        $order = RestaurantOrder::withoutGlobalScopes()->where('business_id', $businessId)->whereKey($orderId)->lockForUpdate()->first();
        if (! $order) {
            throw new CommissionRefundException('COMMISSION_REFUND_ORDER_NOT_FOUND', 'No such order for this restaurant.', 404);
        }

        $prior = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $businessId)->where('action', self::AUDIT_ACTION)
            ->where('idempotency_key', $idempotencyKey)->first();
        if ($prior) {
            if ((string) $prior->auditable_id !== (string) $order->id) {
                throw new CommissionRefundException('COMMISSION_REFUND_KEY_REUSED', 'This idempotency key was already used for another order.', 409);
            }

            return $this->resultFrom($prior, true);
        }

        $debit = WalletTransaction::withoutGlobalScopes()->where('business_id', $businessId)->where('type', WalletTransaction::TYPE_DEBIT)
            ->where('source_type', WalletService::SOURCE_ORDER)->where('source_id', (string) $order->id)->first();
        if (! $debit || (int) $debit->amount_minor <= 0) {
            throw new CommissionRefundException('COMMISSION_REFUND_NOT_ELIGIBLE', 'This order has no wallet commission to refund (it was not charged, or it cost nothing).');
        }
        if (WalletTransaction::withoutGlobalScopes()->where('reverses_transaction_id', $debit->id)->exists()) {
            throw new CommissionRefundException('COMMISSION_ALREADY_REFUNDED', 'The commission of this order was already refunded.', 409);
        }

        $out = $this->lifecycle->reverseSettlement($order, "Commission refund ({$reasonCode}): {$reason}", 'user', $actorId);
        $reversal = $out['transaction'];

        $record = $this->audit->record(
            $businessId, self::AUDIT_ACTION, $order, 'user', $actorId, $reason, (string) $debit->id,
            ['debit_transaction_id' => (string) $debit->id, 'commission_minor' => (int) $debit->amount_minor, 'order_status' => (string) $order->status],
            ['reversal_transaction_id' => (string) $reversal->id, 'refunded_minor' => (int) $reversal->amount_minor, 'reason_code' => $reasonCode, 'order_status' => (string) $order->status],
            $idempotencyKey,
        );

        return $this->resultFrom($record, false);
    }

    private function resultFrom(CommercialAuditRecord $record, bool $replayed): CommissionRefundResult
    {
        $new = (array) $record->new_values;

        return new CommissionRefundResult(
            (string) $record->business_id, (string) $record->auditable_id, (string) ($new['reversal_transaction_id'] ?? ''),
            (int) ($new['refunded_minor'] ?? 0), (string) ($new['reason_code'] ?? ''), $replayed,
            $this->wallet->summary((string) $record->business_id),
        );
    }
}
