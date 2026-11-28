<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The prepaid PKR wallet: an append-only ledger plus a locked running balance.
 *
 *  - credit      verified money in (only from a top-up a SuperAdmin verified; see creditVerifiedTopUp)
 *  - reservation funds held for an open order (reduces what is available, not the balance); the hold records the
 *                pricing version the fee is calculated with, and can be resized (adjustment) if the order changes
 *  - debit       the real fee when the order completes; the held funds are released in the same step. A fee larger
 *                than the hold is refused, never charged: the hold must be resized first, which needs available funds
 *  - release     funds held for an order that will not be charged
 *  - reversal    an explicit, audited undo of one credit or one debit
 *
 * Every operation takes an idempotency key, works on one restaurant that the caller names explicitly, and runs under
 * a row lock on that restaurant's wallet. Repeating a call with the same key and the same intent returns the first
 * result; the same key with a different intent is refused. Rows in the ledger are never changed or deleted.
 *
 * A reversal is a financial fact and is always posted, even if it takes the balance below zero. A negative available
 * balance simply stops new reservations until the wallet is topped up. No other operation can overspend: holds need
 * available funds, and a settlement can never exceed its own hold.
 *
 * Nothing here is wired to signup, trial rules, order creation or the bot. It is the accounting foundation only. After each
 * committed change it notifies the commercial access lifecycle (Phase 7), which never changes money.
 */
final class WalletService
{
    public const CURRENCY = 'PKR';

    public const SOURCE_TOPUP = 'wallet_topup';

    public const SOURCE_ORDER = 'restaurant_order';

    /** A paid add-on period (Phase 6). Only ever written by AddonPurchaseService, and only while add-on purchases are enabled. */
    public const SOURCE_ADDON = 'addon_purchase';

    /** @return array{currency: string, balance_minor: int, reserved_minor: int, available_minor: int} */
    public function summary(string $businessId): array
    {
        $wallet = BusinessWallet::withoutGlobalScopes()->where('business_id', $businessId)->first();

        return [
            'currency' => self::CURRENCY,
            'balance_minor' => (int) ($wallet?->balance_minor ?? 0),
            'reserved_minor' => (int) ($wallet?->reserved_minor ?? 0),
            'available_minor' => (int) ($wallet?->availableMinor() ?? 0),
        ];
    }

    /**
     * Holds funds for one open order. Refused when the available balance is too small. The pricing version the fee is
     * calculated with is recorded on the hold. A zero hold is allowed: it holds no money but still fixes that pricing
     * version for the order (for example an order accepted during the free trial).
     */
    public function reserve(string $businessId, int $amountMinor, string $sourceType, string $sourceId, string $idempotencyKey, ?string $pricingVersionId = null): array
    {
        $this->assertNonNegative($amountMinor);
        $this->assertSource($sourceType, $sourceId);

        return $this->execute($businessId, $idempotencyKey, [
            'type' => WalletTransaction::TYPE_RESERVATION, 'amount_minor' => $amountMinor, 'source_type' => $sourceType, 'source_id' => $sourceId,
        ], function (BusinessWallet $wallet) use ($businessId, $amountMinor, $sourceType, $sourceId, $idempotencyKey, $pricingVersionId) {
            $existing = WalletReservation::withoutGlobalScopes()
                ->where('business_id', $businessId)->where('source_type', $sourceType)->where('source_id', $sourceId)
                ->lockForUpdate()->first();
            if ($existing) {
                throw new CommercialAccountingException('WALLET_RESERVATION_EXISTS: Funds are already held (or were held) for this order.');
            }
            // A zero hold moves no money, so a negative wallet (after a reversed top-up) never blocks a 0% trial order (D5).
            // Any positive hold still needs that much available.
            if ($amountMinor > 0 && $amountMinor > $wallet->availableMinor()) {
                throw new WalletInsufficientFundsException($amountMinor, $wallet->availableMinor());
            }

            $reservation = WalletReservation::withoutGlobalScopes()->create([
                'business_id' => $businessId, 'wallet_id' => $wallet->id, 'source_type' => $sourceType, 'source_id' => $sourceId,
                'amount_minor' => $amountMinor, 'pricing_version_id' => $pricingVersionId, 'revision' => 0,
                'status' => WalletReservation::STATUS_ACTIVE, 'reserved_at' => now(),
            ]);
            $transaction = $this->append(
                $wallet, WalletTransaction::TYPE_RESERVATION, $amountMinor, 0, $amountMinor, $sourceType, $sourceId, $idempotencyKey,
                $reservation->id, null, null, null, null, $pricingVersionId ? ['pricing_version_id' => $pricingVersionId] : [],
            );

            return $this->outcome($transaction, $reservation, false);
        });
    }

    /**
     * Changes the amount held for an open order to a new total (the order's value changed). Growing the hold needs the
     * extra amount to be available; shrinking it frees funds. Recorded as a ledger adjustment. The idempotency key
     * should name the target and the revision, so a repeat is a replay and a different target is a different request.
     */
    public function resize(string $businessId, string $sourceType, string $sourceId, int $newAmountMinor, string $idempotencyKey): array
    {
        $this->assertNonNegative($newAmountMinor);
        $this->assertSource($sourceType, $sourceId);

        return $this->execute($businessId, $idempotencyKey, [
            'type' => WalletTransaction::TYPE_ADJUSTMENT, 'amount_minor' => $newAmountMinor, 'source_type' => $sourceType, 'source_id' => $sourceId,
        ], function (BusinessWallet $wallet) use ($businessId, $sourceType, $sourceId, $newAmountMinor, $idempotencyKey) {
            $reservation = $this->activeReservation($businessId, $sourceType, $sourceId);
            $held = (int) $reservation->amount_minor;
            $delta = $newAmountMinor - $held;
            if ($delta === 0) {
                throw new CommercialAccountingException('WALLET_RESIZE_UNCHANGED: The hold already has that amount.');
            }
            if ($delta > $wallet->availableMinor()) {
                throw new WalletInsufficientFundsException($delta, $wallet->availableMinor());
            }

            $revision = (int) $reservation->revision + 1;
            $reservation->update(['amount_minor' => $newAmountMinor, 'revision' => $revision]);
            $transaction = $this->append(
                $wallet, WalletTransaction::TYPE_ADJUSTMENT, $newAmountMinor, 0, $delta, $sourceType, $sourceId, $idempotencyKey,
                $reservation->id, null, null, null, null, ['previous_amount_minor' => $held], $revision,
            );

            return $this->outcome($transaction, $reservation->refresh(), false);
        });
    }

    /**
     * Charges the real fee against the funds held for the order and releases the rest of the hold. A fee larger than the
     * hold is refused (WalletFeeExceedsReservationException) and nothing changes: it would spend funds promised to other
     * orders. The caller resizes the hold first (which needs available funds) or reviews the order.
     */
    public function settle(string $businessId, string $sourceType, string $sourceId, int $feeMinor, string $idempotencyKey): array
    {
        $this->assertNonNegative($feeMinor);
        $this->assertSource($sourceType, $sourceId);

        return $this->execute($businessId, $idempotencyKey, [
            'type' => WalletTransaction::TYPE_DEBIT, 'amount_minor' => $feeMinor, 'source_type' => $sourceType, 'source_id' => $sourceId,
        ], function (BusinessWallet $wallet) use ($businessId, $feeMinor, $sourceType, $sourceId, $idempotencyKey) {
            $reservation = $this->activeReservation($businessId, $sourceType, $sourceId);
            $held = (int) $reservation->amount_minor;
            if ($feeMinor > $held) {
                throw new WalletFeeExceedsReservationException($feeMinor, $held);
            }

            $reservation->update(['status' => WalletReservation::STATUS_SETTLED, 'settled_amount_minor' => $feeMinor, 'closed_at' => now()]);
            $transaction = $this->append(
                $wallet, WalletTransaction::TYPE_DEBIT, $feeMinor, -$feeMinor, -$held, $sourceType, $sourceId, $idempotencyKey,
                $reservation->id, null, null, null, null, ['reserved_released_minor' => $held], (int) $reservation->revision,
            );

            return $this->outcome($transaction, $reservation->refresh(), false);
        });
    }

    /** Gives back the funds held for an order that will not be charged (cancelled or rejected before completion). */
    public function release(string $businessId, string $sourceType, string $sourceId, string $idempotencyKey): array
    {
        $this->assertSource($sourceType, $sourceId);

        return $this->execute($businessId, $idempotencyKey, [
            'type' => WalletTransaction::TYPE_RELEASE, 'source_type' => $sourceType, 'source_id' => $sourceId,
        ], function (BusinessWallet $wallet) use ($businessId, $sourceType, $sourceId, $idempotencyKey) {
            $reservation = $this->activeReservation($businessId, $sourceType, $sourceId);
            $held = (int) $reservation->amount_minor;

            $reservation->update(['status' => WalletReservation::STATUS_RELEASED, 'closed_at' => now()]);
            $transaction = $this->append($wallet, WalletTransaction::TYPE_RELEASE, $held, 0, -$held, $sourceType, $sourceId, $idempotencyKey, $reservation->id);

            return $this->outcome($transaction, $reservation->refresh(), false);
        });
    }

    /**
     * Adds a verified top-up to the wallet. Only a top-up that a SuperAdmin verified (and who is not the person who submitted
     * it) can be credited, never an uploaded receipt on its own. Statement payments (CommercialPayment) have no way in.
     * Call this in the same database transaction that marks the top-up verified, so the two cannot disagree.
     */
    public function creditVerifiedTopUp(string $businessId, WalletTopUp $topUp): array
    {
        $current = $this->topUpFor($businessId, $topUp);

        return $this->execute($businessId, 'wallet_topup:'.$current->id.':credit', [
            'type' => WalletTransaction::TYPE_CREDIT, 'amount_minor' => (int) $current->amount_minor,
            'source_type' => self::SOURCE_TOPUP, 'source_id' => (string) $current->id,
        ], function (BusinessWallet $wallet) use ($businessId, $current) {
            $locked = WalletTopUp::withoutGlobalScopes()->lockForUpdate()->find($current->id);
            if (! $locked || (string) $locked->business_id !== $businessId) {
                throw new CommercialAccountingException('WALLET_CROSS_TENANT_REFERENCE: The top-up does not belong to this restaurant.');
            }
            if ($locked->status !== WalletTopUp::STATUS_VERIFIED || $locked->verified_at === null || empty($locked->verified_by_id)) {
                throw new CommercialAccountingException('WALLET_TOPUP_NOT_VERIFIED: Only a verified top-up can be credited to the wallet.');
            }
            $verifier = User::query()->find($locked->verified_by_id);
            if (! $verifier || ! $verifier->is_superadmin) {
                throw new CommercialAccountingException('WALLET_TOPUP_NOT_VERIFIED: The top-up was not verified by a SuperAdmin.');
            }
            if ((string) $locked->verified_by_id === (string) $locked->submitted_by_id) {
                throw new CommercialAccountingException('WALLET_TOPUP_SELF_VERIFIED: A top-up cannot be verified by the person who submitted it.');
            }
            if ((int) $locked->amount_minor <= 0) {
                throw new CommercialAccountingException('WALLET_AMOUNT_INVALID: The top-up amount must be positive.');
            }
            if (strtoupper((string) $locked->currency) !== self::CURRENCY) {
                throw new CommercialAccountingException('WALLET_CURRENCY_MISMATCH: The wallet only holds PKR.');
            }

            $transaction = $this->append(
                $wallet, WalletTransaction::TYPE_CREDIT, (int) $locked->amount_minor, (int) $locked->amount_minor, 0,
                self::SOURCE_TOPUP, (string) $locked->id, 'wallet_topup:'.$locked->id.':credit', null, null,
                'Verified top-up', 'user', (string) $locked->verified_by_id,
            );

            return $this->outcome($transaction, null, false);
        });
    }

    /** Undoes the wallet credit of a top-up that a SuperAdmin reversed after verifying it (for example a bank recall). */
    public function reverseTopUpCredit(string $businessId, WalletTopUp $topUp, string $reason, ?string $actorId = null): array
    {
        $current = $this->topUpFor($businessId, $topUp);

        $credit = WalletTransaction::withoutGlobalScopes()
            ->where('business_id', $businessId)->where('type', WalletTransaction::TYPE_CREDIT)
            ->where('source_type', self::SOURCE_TOPUP)->where('source_id', (string) $current->id)->first();
        if (! $credit) {
            throw new CommercialAccountingException('WALLET_TRANSACTION_NOT_FOUND: This top-up was never credited to the wallet.');
        }

        return $this->reverse($businessId, (string) $credit->id, $reason, 'wallet_topup:'.$current->id.':credit-reversal', 'user', $actorId);
    }

    /** Explicitly undoes one credit or one debit with a new ledger row. A transaction can be reversed only once. */
    public function reverse(string $businessId, string $transactionId, string $reason, string $idempotencyKey, ?string $actorType = null, ?string $actorId = null): array
    {
        if (trim($reason) === '') {
            throw new CommercialAccountingException('WALLET_REASON_REQUIRED: A reversal needs a reason.');
        }

        return $this->execute($businessId, $idempotencyKey, [
            'type' => WalletTransaction::TYPE_REVERSAL, 'reverses_transaction_id' => $transactionId,
        ], function (BusinessWallet $wallet) use ($businessId, $transactionId, $reason, $idempotencyKey, $actorType, $actorId) {
            $original = WalletTransaction::withoutGlobalScopes()->where('business_id', $businessId)->whereKey($transactionId)->first();
            if (! $original) {
                throw new CommercialAccountingException('WALLET_TRANSACTION_NOT_FOUND: No such transaction for this restaurant.');
            }
            if (! in_array($original->type, [WalletTransaction::TYPE_CREDIT, WalletTransaction::TYPE_DEBIT], true)) {
                throw new CommercialAccountingException('WALLET_NOT_REVERSIBLE: Only a credit or a debit can be reversed.');
            }
            if (WalletTransaction::withoutGlobalScopes()->where('reverses_transaction_id', $original->id)->exists()) {
                throw new CommercialAccountingException('WALLET_ALREADY_REVERSED: This transaction was already reversed.');
            }

            $amount = (int) $original->amount_minor;
            $delta = $original->type === WalletTransaction::TYPE_CREDIT ? -$amount : $amount;
            $transaction = $this->append(
                $wallet, WalletTransaction::TYPE_REVERSAL, $amount, $delta, 0, $original->source_type, $original->source_id,
                $idempotencyKey, $original->reservation_id, (string) $original->id, $reason, $actorType, $actorId,
            );

            return $this->outcome($transaction, null, false);
        });
    }

    /**
     * True when this order is on the prepaid wallet path: funds were held for it at acceptance. Such an order is charged
     * to the wallet and only the wallet. A weekly statement must never carry it, whatever happened afterwards (settled,
     * released, refunded or reversed): a refunded order is not owed again through a statement. CommercialStatementService
     * excludes these orders with the same rule.
     */
    public function orderIsOnWalletPath(string $businessId, string $orderId): bool
    {
        return WalletReservation::withoutGlobalScopes()
            ->where('business_id', $businessId)->where('source_type', self::SOURCE_ORDER)->where('source_id', $orderId)
            ->exists();
    }

    /** True when the order has a wallet debit that has not been reversed (it is currently charged to the wallet). */
    public function orderIsChargedToWallet(string $businessId, string $orderId): bool
    {
        return WalletTransaction::withoutGlobalScopes()
            ->where('business_id', $businessId)->where('type', WalletTransaction::TYPE_DEBIT)
            ->where('source_type', self::SOURCE_ORDER)->where('source_id', $orderId)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))->from('wallet_transactions as r')
                    ->whereColumn('r.reverses_transaction_id', 'wallet_transactions.id');
            })
            ->exists();
    }

    /** The hold already recorded for a source, as the outcome of its first reservation (null when there is none). */
    public function existingHold(string $businessId, string $sourceType, string $sourceId): ?array
    {
        $transaction = WalletTransaction::withoutGlobalScopes()
            ->where('business_id', $businessId)->where('type', WalletTransaction::TYPE_RESERVATION)
            ->where('source_type', $sourceType)->where('source_id', $sourceId)->first();

        return $transaction ? $this->replay($transaction, []) : null;
    }

    /**
     * Re-derives the wallet from its ledger and reports any difference. An audit tool: it changes nothing.
     *
     * @return array{ok: bool, issues: array<int, string>}
     */
    public function verifyIntegrity(string $businessId): array
    {
        $wallet = BusinessWallet::withoutGlobalScopes()->where('business_id', $businessId)->first();
        if (! $wallet) {
            return ['ok' => true, 'issues' => []];
        }

        $sums = WalletTransaction::withoutGlobalScopes()->where('wallet_id', $wallet->id)
            ->selectRaw('COALESCE(SUM(balance_delta_minor), 0) as b, COALESCE(SUM(reserved_delta_minor), 0) as r')->first();
        $active = (int) WalletReservation::withoutGlobalScopes()->where('wallet_id', $wallet->id)
            ->where('status', WalletReservation::STATUS_ACTIVE)->sum('amount_minor');

        $issues = [];
        if ((int) $sums->b !== (int) $wallet->balance_minor) {
            $issues[] = "Balance {$wallet->balance_minor} differs from the ledger total {$sums->b}.";
        }
        if ((int) $sums->r !== (int) $wallet->reserved_minor) {
            $issues[] = "Reserved {$wallet->reserved_minor} differs from the ledger total {$sums->r}.";
        }
        if ($active !== (int) $wallet->reserved_minor) {
            $issues[] = "Reserved {$wallet->reserved_minor} differs from the active reservations {$active}.";
        }

        return ['ok' => $issues === [], 'issues' => $issues];
    }

    // --------------------------------------------------------------------------------------------------------------

    /**
     * Runs one financial operation exactly once: replays the first result for a repeated key, otherwise applies the
     * change under a row lock on this restaurant's wallet.
     *
     * @param  array<string, mixed>  $intent
     * @param  callable(BusinessWallet): array  $apply
     */
    private function execute(string $businessId, string $idempotencyKey, array $intent, callable $apply): array
    {
        $this->assertBusiness($businessId);
        $this->assertKey($idempotencyKey);

        if ($existing = $this->transactionByKey($businessId, $idempotencyKey)) {
            return $this->replay($existing, $intent);
        }

        $this->ensureWallet($businessId);

        try {
            return DB::transaction(function () use ($businessId, $idempotencyKey, $intent, $apply) {
                $wallet = BusinessWallet::withoutGlobalScopes()->where('business_id', $businessId)->lockForUpdate()->firstOrFail();

                // Checked again under the lock: another request may have finished this key while we waited.
                if ($existing = $this->transactionByKey($businessId, $idempotencyKey)) {
                    return $this->replay($existing, $intent);
                }

                $result = $apply($wallet);
                // Phase 7: once this change has COMMITTED (never for a replay or a rollback), the commercial access lifecycle
                // re-evaluates the restaurant. It never throws and does nothing while the lifecycle is off.
                $transactionId = (string) $result['transaction']->id;
                DB::afterCommit(static fn () => app(CommercialAccessLifecycle::class)->walletChanged($businessId, $transactionId));

                return $result;
            });
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }
            // Lost a race with an identical request, or hit the one-per-source backstop.
            if ($existing = $this->transactionByKey($businessId, $idempotencyKey)) {
                return $this->replay($existing, $intent);
            }

            throw new CommercialAccountingException('WALLET_DUPLICATE_OPERATION: This operation was already recorded for this source.');
        }
    }

    private function append(
        BusinessWallet $wallet, string $type, int $amountMinor, int $balanceDelta, int $reservedDelta, string $sourceType, string $sourceId,
        string $idempotencyKey, ?string $reservationId = null, ?string $reversesId = null, ?string $reason = null,
        ?string $actorType = null, ?string $actorId = null, array $metadata = [], int $revision = 0,
    ): WalletTransaction {
        $reserved = (int) $wallet->reserved_minor + $reservedDelta;
        if ($reserved < 0) {
            throw new CommercialAccountingException('WALLET_RESERVED_NEGATIVE: Reserved funds cannot go below zero.');
        }

        $wallet->balance_minor = (int) $wallet->balance_minor + $balanceDelta;
        $wallet->reserved_minor = $reserved;
        $wallet->save();

        return WalletTransaction::withoutGlobalScopes()->create([
            'business_id' => $wallet->business_id, 'wallet_id' => $wallet->id, 'type' => $type, 'amount_minor' => $amountMinor,
            'balance_delta_minor' => $balanceDelta, 'reserved_delta_minor' => $reservedDelta,
            'balance_after_minor' => (int) $wallet->balance_minor, 'reserved_after_minor' => (int) $wallet->reserved_minor,
            'currency' => self::CURRENCY, 'source_type' => $sourceType, 'source_id' => $sourceId, 'reservation_id' => $reservationId,
            'revision' => $revision, 'reverses_transaction_id' => $reversesId, 'idempotency_key' => $idempotencyKey, 'reason' => $reason,
            'actor_type' => $actorType, 'actor_id' => $actorId, 'metadata' => $metadata === [] ? null : $metadata, 'created_at' => now(),
        ]);
    }

    private function activeReservation(string $businessId, string $sourceType, string $sourceId): WalletReservation
    {
        $reservation = WalletReservation::withoutGlobalScopes()
            ->where('business_id', $businessId)->where('source_type', $sourceType)->where('source_id', $sourceId)
            ->lockForUpdate()->first();
        if (! $reservation) {
            throw new CommercialAccountingException('WALLET_RESERVATION_NOT_FOUND: No funds are held for this order.');
        }
        if ($reservation->status !== WalletReservation::STATUS_ACTIVE) {
            throw new CommercialAccountingException('WALLET_RESERVATION_CLOSED: The funds held for this order were already settled or released.');
        }

        return $reservation;
    }

    private function topUpFor(string $businessId, WalletTopUp $topUp): WalletTopUp
    {
        $current = WalletTopUp::withoutGlobalScopes()->find($topUp->id);
        if (! $current || (string) $current->business_id !== $businessId) {
            throw new CommercialAccountingException('WALLET_CROSS_TENANT_REFERENCE: The top-up does not belong to this restaurant.');
        }

        return $current;
    }

    private function ensureWallet(string $businessId): void
    {
        if (BusinessWallet::withoutGlobalScopes()->where('business_id', $businessId)->exists()) {
            return;
        }
        if (! Business::withoutGlobalScopes()->whereKey($businessId)->exists()) {
            throw new CommercialAccountingException('WALLET_BUSINESS_NOT_FOUND: Unknown restaurant.');
        }

        try {
            // Its own (nested) transaction: if another process created the wallet first, only this insert is rolled back,
            // and a surrounding transaction (for example a top-up verification) stays usable on PostgreSQL.
            DB::transaction(fn () => BusinessWallet::withoutGlobalScopes()->create(['business_id' => $businessId, 'currency' => self::CURRENCY, 'balance_minor' => 0, 'reserved_minor' => 0]));
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }
        }
    }

    private function transactionByKey(string $businessId, string $key): ?WalletTransaction
    {
        return WalletTransaction::withoutGlobalScopes()->where('business_id', $businessId)->where('idempotency_key', $key)->first();
    }

    /** @param array<string, mixed> $intent */
    private function replay(WalletTransaction $existing, array $intent): array
    {
        foreach ($intent as $field => $value) {
            if ((string) $existing->{$field} !== (string) $value) {
                throw new CommercialAccountingException('WALLET_IDEMPOTENCY_CONFLICT: This idempotency key was already used for a different operation.');
            }
        }
        $reservation = $existing->reservation_id ? WalletReservation::withoutGlobalScopes()->find($existing->reservation_id) : null;

        return $this->outcome($existing, $reservation, true);
    }

    /** @return array{transaction: WalletTransaction, reservation: ?WalletReservation, wallet: array<string, mixed>, replayed: bool} */
    private function outcome(WalletTransaction $transaction, ?WalletReservation $reservation, bool $replayed): array
    {
        return [
            'transaction' => $transaction, 'reservation' => $reservation,
            'wallet' => $this->summary((string) $transaction->business_id), 'replayed' => $replayed,
        ];
    }

    private function assertBusiness(string $businessId): void
    {
        if (trim($businessId) === '') {
            throw new CommercialAccountingException('WALLET_BUSINESS_REQUIRED: A restaurant must be named.');
        }
    }

    private function assertKey(string $key): void
    {
        if (trim($key) === '' || strlen($key) > 160) {
            throw new CommercialAccountingException('WALLET_IDEMPOTENCY_KEY_INVALID: An idempotency key of 1 to 160 characters is required.');
        }
    }

    private function assertSource(string $type, string $id): void
    {
        if (trim($type) === '' || strlen($type) > 40 || trim($id) === '' || strlen($id) > 64) {
            throw new CommercialAccountingException('WALLET_SOURCE_INVALID: A source type and source id are required.');
        }
    }

    private function assertNonNegative(int $amountMinor): void
    {
        if ($amountMinor < 0) {
            throw new CommercialAccountingException('WALLET_AMOUNT_INVALID: The amount cannot be negative.');
        }
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
