<?php

namespace App\Domain\CommercialBilling\Wallet;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\CommercialMoney;
use App\Domain\CommercialBilling\CommercialPaymentProofStorageService;
use App\Domain\CommercialBilling\ReferenceClaimLock;
use App\Domain\CommercialBilling\Subscriptions\Payments\ReferenceClaims;
use App\Models\Business;
use App\Models\CommercialPayment;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Manual top-ups of the prepaid wallet: a restaurant owner claims a payment with a reference and a private proof, a
 * SuperAdmin who checked that the money really arrived verifies it, and verification and the wallet credit happen in one
 * database transaction, exactly once. A claim never credits anything by itself.
 *
 * Strictly separate from statement payments (CommercialPayment): different table, different routes, no shared state.
 * Money in the wallet is never a payment of a weekly statement and the other way round.
 */
final class WalletTopUpService
{
    public function __construct(
        private readonly WalletService $wallet,
        private readonly WalletTopUpPolicy $policy,
        private readonly CommercialPaymentProofStorageService $storage,
        private readonly CommercialAuditService $audit,
        private readonly BillingModeService $modes,
        private readonly ReferenceClaimLock $references,
    ) {}

    /**
     * Records a claim, pending verification. `amount_minor` is in paisa. A repeated submission with the same
     * idempotency key and the same claim returns the first one; the same key for a different claim is refused.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function submit(Business $business, array $attributes, UploadedFile $proof, string $actorId): WalletTopUp
    {
        $amount = (int) ($attributes['amount_minor'] ?? 0);
        $currency = strtoupper(trim((string) ($attributes['currency'] ?? WalletService::CURRENCY)));
        if ($currency !== WalletService::CURRENCY) {
            throw new InvalidArgumentException('WALLET_TOPUP_CURRENCY_INVALID: The wallet only accepts PKR.');
        }
        $method = strtolower(trim((string) ($attributes['payment_method'] ?? '')));
        if (! in_array($method, $this->policy->allowedMethods(), true)) {
            throw new InvalidArgumentException('WALLET_TOPUP_METHOD_INVALID: Pay by bank transfer, JazzCash or Easypaisa.');
        }
        $reference = trim((string) preg_replace('/\s+/', ' ', (string) ($attributes['reference'] ?? '')));
        $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $reference));
        if (strlen($normalized) < 4 || strlen($reference) > 160) {
            throw new InvalidArgumentException('WALLET_TOPUP_REFERENCE_INVALID: Enter the transaction reference from your bank or wallet app (at least 4 letters or digits).');
        }
        $key = trim((string) ($attributes['idempotency_key'] ?? ''));
        if ($key === '' || strlen($key) > 160) {
            throw new InvalidArgumentException('WALLET_TOPUP_KEY_INVALID: An idempotency key of 1 to 160 characters is required.');
        }
        $minimum = $this->policy->minimumMinor((string) $business->id);
        if ($amount < $minimum) {
            throw new InvalidArgumentException('WALLET_TOPUP_BELOW_MINIMUM: The smallest top-up is PKR '.CommercialMoney::decimal($minimum).'.');
        }

        $maximum = $this->policy->maximumMinor();
        if ($amount > $maximum) {
            throw new InvalidArgumentException('WALLET_TOPUP_ABOVE_MAXIMUM: The largest single top-up is PKR '.number_format($maximum / 100, 2).'. Please enter a smaller amount.');
        }

        $prepared = $this->storage->prepare($proof);
        $referenceKey = ReferenceClaimLock::key($method, $reference);
        $intent = ['amount_minor' => $amount, 'payment_method' => $method, 'reference_key' => $referenceKey];
        $notes = isset($attributes['notes']) ? mb_substr(trim((string) $attributes['notes']), 0, 500) : null;
        $id = (string) Str::uuid();
        $stored = null;

        try {
            return DB::transaction(function () use ($business, $actorId, $amount, $method, $reference, $referenceKey, $key, $minimum, $notes, $prepared, $intent, $id, &$stored): WalletTopUp {
                Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();

                if ($existing = $this->byKey((string) $business->id, $key)) {
                    return $this->sameClaimOrFail($existing, $intent);
                }
                // A NEW claim needs a place to send the money that SuperAdmin has set up and left active. (A retry of a claim that
                // already exists returned above, so it stays valid even if its account was switched off afterwards.)
                if (! in_array($method, $this->policy->availableMethods(), true)) {
                    throw new InvalidArgumentException('WALLET_TOPUP_METHOD_UNAVAILABLE: This payment method is not available right now. Choose another method or contact OrderPilot support.');
                }
                $this->modes->assertPrepaid((string) $business->id, 'WALLET_TOPUP_NOT_PREPAID', 'This restaurant still pays by weekly statement. Wallet top-ups are for prepaid restaurants.');

                // The same lock a weekly-statement payment takes on this reference: the two paths cannot both claim it.
                $this->references->acquire($method, $reference);
                $this->references->acquireProof($prepared['sha256']);   // the same screenshot lock a subscription payment takes (QA-BILL-1)
                $this->assertNotAlreadyClaimed($referenceKey, $method, $reference, $prepared['sha256']);

                $stored = $this->storage->store($prepared, (string) $business->id, $id);
                $topUp = WalletTopUp::withoutGlobalScopes()->create([
                    'id' => $id, 'business_id' => $business->id, 'amount_minor' => $amount, 'currency' => WalletService::CURRENCY,
                    'payment_method' => $method, 'reference' => $reference, 'reference_key' => $referenceKey,
                    'status' => WalletTopUp::STATUS_PENDING, 'idempotency_key' => $key, 'minimum_applied_minor' => $minimum, 'notes' => $notes,
                    'proof_disk' => $stored['storage_disk'], 'proof_path' => $stored['file_path'], 'proof_original_name' => $prepared['original_name'],
                    'proof_mime_type' => $prepared['mime_type'], 'proof_size_bytes' => $prepared['file_size_bytes'],
                    'proof_sha256' => $prepared['sha256'], 'proof_key' => $prepared['sha256'],
                    'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => $actorId,
                ]);
                $this->audit->record(
                    (string) $business->id, 'wallet_topup_submitted', $topUp, 'user', $actorId, $notes, $reference, null,
                    ['amount_minor' => $amount, 'payment_method' => $method, 'status' => $topUp->status, 'proof_sha256' => $prepared['sha256']], $key,
                );

                return $topUp;
            });
        } catch (QueryException $exception) {
            $this->discard($stored);
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }
            // Lost a race with the same request, or with another claim of the same reference or file.
            if ($existing = $this->byKey((string) $business->id, $key)) {
                return $this->sameClaimOrFail($existing, $intent);
            }

            throw new CommercialAccountingException('WALLET_TOPUP_DUPLICATE: This payment reference or proof was already submitted.');
        } catch (Throwable $exception) {
            $this->discard($stored);

            throw $exception;
        }
    }

    /**
     * Confirms that the money arrived and credits the wallet, in one transaction. Verifying an already verified top-up
     * returns it without crediting again.
     */
    public function verify(string $topUpId, string $actorId): WalletTopUp
    {
        $this->assertSuperAdmin($actorId);

        return DB::transaction(function () use ($topUpId, $actorId): WalletTopUp {
            $topUp = WalletTopUp::withoutGlobalScopes()->lockForUpdate()->findOrFail($topUpId);
            if ($topUp->status === WalletTopUp::STATUS_VERIFIED) {
                return $topUp;
            }
            if ($topUp->status !== WalletTopUp::STATUS_PENDING) {
                throw new CommercialAccountingException('WALLET_TOPUP_NOT_PENDING: Only a pending top-up can be verified.');
            }
            if ((string) $topUp->submitted_by_id === $actorId) {
                throw new CommercialAccountingException('WALLET_TOPUP_SELF_VERIFIED: A top-up cannot be verified by the person who submitted it.');
            }
            $this->modes->assertPrepaid((string) $topUp->business_id, 'WALLET_TOPUP_NOT_PREPAID', 'The restaurant is not on prepaid billing, so money cannot be credited to a wallet it cannot use.');

            $topUp->update(['status' => WalletTopUp::STATUS_VERIFIED, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => $actorId]);
            $credit = $this->wallet->creditVerifiedTopUp((string) $topUp->business_id, $topUp);
            $topUp->update(['wallet_transaction_id' => $credit['transaction']->id]);
            $this->audit->record(
                (string) $topUp->business_id, 'wallet_topup_verified', $topUp, 'user', $actorId, null, $topUp->reference,
                ['status' => WalletTopUp::STATUS_PENDING], ['status' => WalletTopUp::STATUS_VERIFIED, 'wallet_transaction_id' => $credit['transaction']->id],
            );

            $decided = $topUp->refresh();
            DB::afterCommit(fn () => app(TopUpDecisionNotifier::class)->notify($decided, 'verified'));

            return $decided;
        });
    }

    /** The claim is refused (the money did not arrive, or the proof does not match). Its reference can then be claimed again. */
    public function reject(string $topUpId, string $reason, string $actorId): WalletTopUp
    {
        $this->assertSuperAdmin($actorId);
        $this->assertReason($reason);

        return DB::transaction(function () use ($topUpId, $reason, $actorId): WalletTopUp {
            $topUp = WalletTopUp::withoutGlobalScopes()->lockForUpdate()->findOrFail($topUpId);
            if ($topUp->status === WalletTopUp::STATUS_REJECTED) {
                return $topUp;
            }
            if ($topUp->status !== WalletTopUp::STATUS_PENDING) {
                throw new CommercialAccountingException('WALLET_TOPUP_NOT_PENDING: Only a pending top-up can be rejected.');
            }

            $topUp->update([
                'status' => WalletTopUp::STATUS_REJECTED, 'rejected_at' => now(), 'rejected_by_id' => $actorId, 'rejection_reason' => $reason,
                'reference_key' => null, 'proof_key' => null,
            ]);
            $this->audit->record(
                (string) $topUp->business_id, 'wallet_topup_rejected', $topUp, 'user', $actorId, $reason, $topUp->reference,
                ['status' => WalletTopUp::STATUS_PENDING], ['status' => WalletTopUp::STATUS_REJECTED],
            );

            $decided = $topUp->refresh();
            DB::afterCommit(fn () => app(TopUpDecisionNotifier::class)->notify($decided, 'rejected'));

            return $decided;
        });
    }

    /**
     * Undoes a verified top-up (for example the bank recalled the transfer): the credit is reversed in the ledger in the
     * same transaction. The wallet can end up negative if the money was already spent. The reference stays blocked.
     */
    public function reverse(string $topUpId, string $reason, string $actorId): WalletTopUp
    {
        $this->assertSuperAdmin($actorId);
        $this->assertReason($reason);

        return DB::transaction(function () use ($topUpId, $reason, $actorId): WalletTopUp {
            $topUp = WalletTopUp::withoutGlobalScopes()->lockForUpdate()->findOrFail($topUpId);
            if ($topUp->status === WalletTopUp::STATUS_REVERSED) {
                return $topUp;
            }
            if ($topUp->status !== WalletTopUp::STATUS_VERIFIED) {
                throw new CommercialAccountingException('WALLET_TOPUP_NOT_VERIFIED: Only a verified top-up can be reversed.');
            }

            $topUp->update(['status' => WalletTopUp::STATUS_REVERSED, 'reversed_at' => now(), 'reversed_by_id' => $actorId, 'reversal_reason' => $reason]);
            $reversal = $this->wallet->reverseTopUpCredit((string) $topUp->business_id, $topUp, $reason, $actorId);
            $this->audit->record(
                (string) $topUp->business_id, 'wallet_topup_reversed', $topUp, 'user', $actorId, $reason, $topUp->reference,
                ['status' => WalletTopUp::STATUS_VERIFIED], ['status' => WalletTopUp::STATUS_REVERSED, 'wallet_transaction_id' => $reversal['transaction']->id],
            );

            return $topUp->refresh();
        });
    }

    // --------------------------------------------------------------------------------------------------------------

    private function assertNotAlreadyClaimed(string $referenceKey, string $method, string $reference, string $sha256): void
    {
        // Deliberately generic: it must not reveal whether another restaurant used the reference or the file.
        $taken = WalletTopUp::withoutGlobalScopes()->where('reference_key', $referenceKey)->exists()
            || WalletTopUp::withoutGlobalScopes()->where('proof_key', $sha256)->exists()
            || $this->usedByStatementPayment($method, $reference)
            // Monthly billing: a bank transfer behind a subscription payment, refund or payment exception can never fund a top-up too.
            || app(ReferenceClaims::class)->claimedBySubscriptionSide($referenceKey)
            // ...and its screenshot cannot back a top-up once it backs a live or verified subscription payment (QA-BILL-1).
            || app(ReferenceClaims::class)->proofClaimedBySubscriptionSide($sha256);
        if ($taken) {
            throw new CommercialAccountingException('WALLET_TOPUP_DUPLICATE: This payment reference or proof was already submitted.');
        }
    }

    /** The same bank transaction must not be claimed once for a statement and once for the wallet. */
    private function usedByStatementPayment(string $method, string $reference): bool
    {
        $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $reference));

        return CommercialPayment::withoutGlobalScopes()
            ->where('payment_method', $method)
            ->whereIn('status', [CommercialPayment::STATUS_PENDING, CommercialPayment::STATUS_VERIFIED])
            ->whereNotNull('external_reference')
            ->get(['external_reference'])
            ->contains(fn ($payment) => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $payment->external_reference)) === $normalized);
    }

    private function byKey(string $businessId, string $key): ?WalletTopUp
    {
        return WalletTopUp::withoutGlobalScopes()->where('business_id', $businessId)->where('idempotency_key', $key)->first();
    }

    /** @param array<string, mixed> $intent */
    private function sameClaimOrFail(WalletTopUp $existing, array $intent): WalletTopUp
    {
        $stored = ['amount_minor' => (int) $existing->amount_minor, 'payment_method' => $existing->payment_method,
            'reference_key' => $existing->payment_method.':'.strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $existing->reference))];
        if ($stored !== $intent) {
            throw new CommercialAccountingException('WALLET_TOPUP_IDEMPOTENCY_CONFLICT: This idempotency key was already used for a different top-up.');
        }

        return $existing;
    }

    private function assertSuperAdmin(string $actorId): void
    {
        $user = User::query()->find($actorId);
        if (! $user || ! $user->is_superadmin) {
            throw new CommercialAccountingException('WALLET_TOPUP_FORBIDDEN: Only a SuperAdmin can verify, reject or reverse a top-up.');
        }
    }

    private function assertReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new CommercialAccountingException('WALLET_REASON_REQUIRED: A reason is required.');
        }
    }

    /** @param array{storage_disk: string, file_path: string}|null $stored */
    private function discard(?array $stored): void
    {
        if ($stored !== null) {
            $this->storage->deleteIfExists($stored['storage_disk'], $stored['file_path']);
        }
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
