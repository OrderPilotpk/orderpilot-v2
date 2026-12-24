<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\CommercialPaymentProofStorageService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\ReferenceClaimLock;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Manual subscription payments (spec §9): an owner claims a bank transfer against ONE open invoice with a private proof and explicit
 * consent to the invoiced terms; a DIFFERENT SuperAdmin verifies that the money arrived. Verification is one transaction that marks the
 * invoice paid and creates the one coverage period (through {@see SubscriptionPeriodWriter}); nothing before it extends coverage.
 *
 * Lock order, never reversed (spec §17): business row -> advisory reference lock -> subscription row -> invoice row -> payment row.
 * lockForUpdate is a no-op on SQLite; the concurrency guarantees are proven on PostgreSQL.
 */
final class SubscriptionPaymentService
{
    public function __construct(
        private readonly CommercialPaymentProofStorageService $storage,
        private readonly CommercialAuditService $audit,
        private readonly ReferenceClaimLock $locks,
        private readonly ReferenceClaims $claims,
        private readonly SubscriptionPeriodWriter $periods,
        private readonly InvoiceReversalPort $invoices,
        private readonly CommercialReceivingAccountService $accounts,
        private readonly SubscriptionReconciliationService $exceptions,
    ) {}

    /**
     * @param  array{amount_minor: int, receiving_account_id: string, reference: string, accepted_plan_version_id: string, accepted_amount_minor: int, terms_acknowledged?: bool, idempotency_key: string}  $in
     * @return array{0: SubscriptionPayment, 1: bool} the payment and whether it is a replay of an earlier identical request
     */
    public function submit(string $businessId, string $invoiceId, array $in, UploadedFile $proof, string $actorId): array
    {
        $key = trim((string) ($in['idempotency_key'] ?? ''));
        if ($key === '' || strlen($key) > 120) {
            throw new PaymentRefusal('IDEMPOTENCY_KEY_REQUIRED', 'An Idempotency-Key of 1 to 120 characters is required.', 422);
        }
        $reference = trim((string) preg_replace('/\s+/', ' ', (string) ($in['reference'] ?? '')));
        if (strlen((string) preg_replace('/[^A-Za-z0-9]/', '', $reference)) < 4 || strlen($reference) > 120) {
            throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_REFERENCE_INVALID', 'Enter the transaction reference from your bank or wallet app (at least 4 letters or digits).', 422);
        }
        $invoice = SubscriptionInvoice::query()->where('business_id', $businessId)->whereKey($invoiceId)->first();
        if (! $invoice) {
            throw new PaymentRefusal('SUBSCRIPTION_INVOICE_NOT_FOUND', 'The requested resource was not found.', 404);
        }
        $account = CommercialReceivingAccount::query()->where('is_active', true)->whereKey((string) ($in['receiving_account_id'] ?? ''))->first();
        if (! $account || ! in_array($account->method, $this->accounts->activeMethods(), true)) {
            throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_ACCOUNT_INVALID', 'Choose one of the OrderPilot accounts currently shown for payment.', 422);
        }
        $method = (string) $account->method;
        try {
            $prepared = $this->storage->prepare($proof);
        } catch (InvalidArgumentException $e) {
            throw $this->asRefusal($e);
        }
        $referenceKey = ReferenceClaimLock::key($method, $reference);
        $intent = ['subscription_invoice_id' => $invoiceId, 'amount_minor' => (int) $in['amount_minor'], 'reference_key' => $referenceKey];
        $id = (string) Str::uuid();
        $stored = null;
        $now = CarbonImmutable::now();

        try {
            return DB::transaction(function () use ($businessId, $invoice, $in, $key, $reference, $method, $referenceKey, $intent, $prepared, $actorId, $account, $id, $now, &$stored): array {
                Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
                if ($existing = $this->byKey($businessId, $key)) {
                    return [$this->sameIntentOrFail($existing, $intent), true];
                }
                $this->locks->acquire($method, $reference);
                $this->locks->acquireProof($prepared['sha256']);     // QA-BILL-1: one screenshot backs one payment, across restaurants and paths
                $subscription = BusinessSubscription::query()->whereKey($invoice->subscription_id)->lockForUpdate()->firstOrFail();
                $locked = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== SubscriptionInvoice::STATUS_OPEN) {
                    throw new PaymentRefusal('SUBSCRIPTION_INVOICE_NOT_OPEN', 'This invoice is not open for payment.', 409);
                }
                if ((int) $in['amount_minor'] !== (int) $locked->amount_minor) {
                    throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH', 'The payment must be for the exact invoice amount.', 422, ['expected_amount_minor' => (int) $locked->amount_minor]);
                }
                $this->assertConsent($locked, $in);
                if (SubscriptionPayment::query()->where('subscription_invoice_id', $locked->id)->whereIn('status', [SubscriptionPayment::PENDING, SubscriptionPayment::VERIFIED])->lockForUpdate()->exists()) {
                    throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_ALREADY_PENDING', 'A payment for this invoice is already waiting for verification or has been verified.', 409);
                }
                if ($this->claims->claimedAnywhere($referenceKey, releasedFor: ['business_id' => $businessId, 'invoice_id' => (string) $locked->id])) {
                    throw $this->referenceTaken();
                }
                if ($this->claims->proofClaimedBySubscriptionSide($prepared['sha256']) || $this->claims->proofClaimedByPaygSide($prepared['sha256'])) {
                    throw $this->proofReused();
                }

                $stored = $this->storage->store($prepared, $businessId, $id);
                $payment = new SubscriptionPayment;
                $payment->id = $id;   // the proof was stored under this id; `id` is deliberately not mass-assignable
                $payment->fill([
                    'business_id' => $businessId, 'subscription_invoice_id' => $locked->id, 'amount_minor' => $locked->amount_minor,
                    'currency' => $locked->currency, 'collection_method' => 'manual_transfer', 'payment_method' => $method,
                    'external_reference' => $reference, 'reference_key' => $referenceKey, 'status' => SubscriptionPayment::PENDING,
                    'accepted_plan_version_id' => $in['accepted_plan_version_id'], 'accepted_amount_minor' => (int) $in['accepted_amount_minor'], 'accepted_at' => $now,
                    'submitted_by_id' => $actorId, 'submitted_at' => $now, 'idempotency_key' => $key,
                    'proof_disk' => $stored['storage_disk'], 'proof_path' => $stored['file_path'], 'proof_mime' => $prepared['mime_type'],
                    'proof_size' => $prepared['file_size_bytes'], 'proof_sha256' => $prepared['sha256'], 'proof_key' => $prepared['sha256'],
                ])->save();
                $this->audit->record($businessId, 'subscription_payment_submitted', $payment, 'user', $actorId, null, $reference, null, [
                    'invoice_id' => (string) $locked->id, 'amount_minor' => (int) $locked->amount_minor, 'payment_method' => $method, 'receiving_account_id' => (string) $account->id,
                    'accepted_plan_version_id' => $in['accepted_plan_version_id'], 'terms_changed' => (bool) $locked->terms_changed, 'proof_sha256' => $prepared['sha256'], 'status' => $payment->status,
                ], $key);
                $this->raise(SubscriptionLifecycleEvent::PAYMENT_SUBMITTED, $payment, (string) $locked->subscription_id, $now);
                if (($blocker = ActivationBlocker::reason($subscription, $now)) !== null) {
                    // Money was claimed for a subscription that can no longer be activated: it must not wait for verification forever.
                    $this->exceptions->openForUnactivatablePayment($payment, $blocker, $actorId, null, $now);
                    $payment->refresh();
                }

                return [$payment, false];
            });
        } catch (QueryException $e) {
            $this->discard($stored);
            return $this->resolveUniqueViolation($e, $businessId, $key, $intent);
        } catch (Throwable $e) {
            $this->discard($stored);

            throw $e;
        }
    }

    /**
     * Confirms the money arrived. `$receivedAmountMinor` is what the administrator saw on the bank statement and must equal the invoice.
     * A verified payment verifies again as a no-op (idempotent); concurrent verifications create exactly one period.
     */
    public function verify(string $paymentId, string $actorId, int $receivedAmountMinor): SubscriptionPayment
    {
        $this->assertSuperAdmin($actorId);
        $ids = $this->idsFor($paymentId);
        $at = CarbonImmutable::now();

        return DB::transaction(function () use ($ids, $paymentId, $actorId, $receivedAmountMinor, $at): SubscriptionPayment {
            $payment = $this->lockChain($ids, true);
            if ($payment->status === SubscriptionPayment::VERIFIED) {
                return $payment;
            }
            if ($payment->status !== SubscriptionPayment::PENDING) {
                throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', 'Only a payment waiting for verification can be verified.', 409);
            }
            if ((string) $payment->submitted_by_id === $actorId) {
                throw new PaymentRefusal('PAYMENT_SAME_ACTOR', 'A payment cannot be verified by the person who submitted it. Ask a second administrator.', 403);
            }
            $invoice = SubscriptionInvoice::query()->findOrFail($payment->subscription_invoice_id);
            if ($invoice->status !== SubscriptionInvoice::STATUS_OPEN) {
                throw new PaymentRefusal('SUBSCRIPTION_INVOICE_NOT_OPEN', 'The invoice is no longer open for payment.', 409);
            }
            if ($receivedAmountMinor !== (int) $payment->amount_minor || (int) $invoice->amount_minor !== (int) $payment->amount_minor) {
                throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH', 'The received amount must equal the invoice amount exactly.', 422, ['expected_amount_minor' => (int) $invoice->amount_minor]);
            }
            if ($this->claims->claimedByPaygSide((string) $payment->reference_key)
                || $this->claims->claimedBySubscriptionSide((string) $payment->reference_key, exceptPaymentId: (string) $payment->id, releasedFor: ['business_id' => (string) $payment->business_id, 'invoice_id' => (string) $invoice->id])) {
                throw $this->referenceTaken();
            }

            $subscription = BusinessSubscription::query()->findOrFail($invoice->subscription_id);
            if (($blocker = ActivationBlocker::reason($subscription, $at)) !== null) {
                // The money may well have arrived, but nothing can be activated: the payment becomes an audited exception (refund, link or dismiss).
                $this->exceptions->openForUnactivatablePayment($payment, $blocker, $actorId, $actorId, $at);

                return $payment->refresh();
            }
            $payment->update(['status' => SubscriptionPayment::VERIFIED, 'verified_by_id' => $actorId, 'verified_at' => $at, 'verified_amount_minor' => $payment->amount_minor]);
            $invoice->update(['status' => SubscriptionInvoice::STATUS_PAID, 'paid_at' => $at]);
            $period = $this->periods->activateForPayment($payment->refresh(), $at);
            $this->audit->record((string) $payment->business_id, 'subscription_payment_verified', $payment, 'user', $actorId, null, $payment->external_reference,
                ['status' => SubscriptionPayment::PENDING, 'invoice_status' => SubscriptionInvoice::STATUS_OPEN],
                ['status' => SubscriptionPayment::VERIFIED, 'invoice_status' => SubscriptionInvoice::STATUS_PAID, 'verified_amount_minor' => (int) $payment->amount_minor, 'period_id' => (string) $period->id,
                    'period_starts_at' => $period->starts_at?->toIso8601String(), 'period_ends_at' => $period->ends_at?->toIso8601String()]);
            $this->raise(SubscriptionLifecycleEvent::PAYMENT_VERIFIED, $payment, (string) $invoice->subscription_id, $at);

            return $payment->refresh();
        });
    }

    /** The money did not arrive or the proof does not match. The invoice stays open and the reference is free again. */
    public function reject(string $paymentId, string $reason, string $actorId): SubscriptionPayment
    {
        $this->assertSuperAdmin($actorId);
        $reason = $this->reason($reason);
        $ids = $this->idsFor($paymentId);
        $at = CarbonImmutable::now();

        return DB::transaction(function () use ($ids, $reason, $actorId, $at): SubscriptionPayment {
            $payment = $this->lockChain($ids, true);
            if ($payment->status === SubscriptionPayment::REJECTED) {
                return $payment;
            }
            if ($payment->status !== SubscriptionPayment::PENDING) {
                throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', 'Only a payment waiting for verification can be rejected.', 409);
            }
            // A rejected claim frees its screenshot, as it frees its reference (wallet top-ups do the same with their proof_key).
            $payment->update(['status' => SubscriptionPayment::REJECTED, 'rejected_by_id' => $actorId, 'rejected_at' => $at, 'reject_reason' => $reason, 'proof_key' => null]);
            $this->audit->record((string) $payment->business_id, 'subscription_payment_rejected', $payment, 'user', $actorId, $reason, $payment->external_reference,
                ['status' => SubscriptionPayment::PENDING], ['status' => SubscriptionPayment::REJECTED]);
            $this->raise(SubscriptionLifecycleEvent::PAYMENT_REJECTED, $payment, (string) $ids['subscription_id'], $at);

            return $payment->refresh();
        });
    }

    /**
     * Money not received or entered in error: voids the period, reopens THE SAME invoice with its original terms (a later unpaid open
     * invoice is voided by the system; one with a pending payment refuses the reversal), re-derives access and the plan pointer.
     */
    public function reverse(string $paymentId, string $reason, string $actorId): SubscriptionPayment
    {
        $this->assertSuperAdmin($actorId);
        $reason = $this->reason($reason);
        $ids = $this->idsFor($paymentId);
        $at = CarbonImmutable::now();

        return DB::transaction(function () use ($ids, $reason, $actorId, $at): SubscriptionPayment {
            $payment = $this->lockChain($ids, true, allOpenInvoices: true);
            if ($payment->status === SubscriptionPayment::REVERSED) {
                return $payment;
            }
            if ($payment->status !== SubscriptionPayment::VERIFIED) {
                throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', 'Only a verified payment can be reversed.', 409);
            }
            $invoice = SubscriptionInvoice::query()->findOrFail($payment->subscription_invoice_id);
            $this->invoices->assertReopenable($payment);                       // refuses (nothing changed) while a later open invoice has a pending payment
            $period = $this->periods->voidForPayment($payment, $reason, $actorId, $at);
            $payment->update(['status' => SubscriptionPayment::REVERSED, 'reversed_by_id' => $actorId, 'reversed_at' => $at, 'reverse_reason' => $reason]);
            $open = $this->invoices->reopenAfterReversal($invoice->refresh(), $payment->refresh(), $reason, $actorId, $at);
            $this->audit->record((string) $payment->business_id, 'subscription_payment_reversed', $payment, 'user', $actorId, $reason, $payment->external_reference,
                ['status' => SubscriptionPayment::VERIFIED, 'invoice_status' => SubscriptionInvoice::STATUS_PAID],
                ['status' => SubscriptionPayment::REVERSED, 'open_invoice_id' => (string) $open->id, 'open_invoice_status' => $open->status, 'voided_period_id' => $period?->id]);
            $this->raise(SubscriptionLifecycleEvent::PAYMENT_REVERSED, $payment, (string) $invoice->subscription_id, $at);

            return $payment->refresh();
        });
    }

    // ------------------------------------------------------------------------------------------------------------------

    /**
     * Reads the chain ids without a lock, then locks in the fixed order and re-reads. Returns the locked payment.
     *
     * @param  array{business_id: string, subscription_id: string, invoice_id: string, payment_id: string, method: string, reference: string}  $ids
     */
    private function lockChain(array $ids, bool $withReference, bool $allOpenInvoices = false): SubscriptionPayment
    {
        Business::query()->whereKey($ids['business_id'])->lockForUpdate()->firstOrFail();
        if ($withReference) {
            $this->locks->acquire($ids['method'], $ids['reference']);
        }
        BusinessSubscription::query()->whereKey($ids['subscription_id'])->lockForUpdate()->firstOrFail();
        if ($allOpenInvoices) {
            // A reversal may void a later open invoice: take every invoice it can touch, by id, BEFORE any payment row (invoice -> payment).
            SubscriptionInvoice::query()->where('subscription_id', $ids['subscription_id'])->where(fn ($q) => $q->where('id', $ids['invoice_id'])->orWhere('status', SubscriptionInvoice::STATUS_OPEN))
                ->orderBy('id')->lockForUpdate()->get();
        } else {
            SubscriptionInvoice::query()->whereKey($ids['invoice_id'])->lockForUpdate()->firstOrFail();
        }

        return SubscriptionPayment::query()->whereKey($ids['payment_id'])->lockForUpdate()->firstOrFail();
    }

    /** @return array{business_id: string, subscription_id: string, invoice_id: string, payment_id: string, method: string, reference: string} */
    private function idsFor(string $paymentId): array
    {
        $payment = SubscriptionPayment::query()->find($paymentId);
        if (! $payment) {
            throw new PaymentRefusal('NOT_FOUND', 'The requested resource was not found.', 404);
        }
        $invoice = SubscriptionInvoice::query()->findOrFail($payment->subscription_invoice_id);

        return ['business_id' => (string) $payment->business_id, 'subscription_id' => (string) $invoice->subscription_id, 'invoice_id' => (string) $invoice->id,
            'payment_id' => (string) $payment->id, 'method' => (string) $payment->payment_method, 'reference' => (string) $payment->external_reference];
    }

    /** @param array<string, mixed> $in */
    private function assertConsent(SubscriptionInvoice $invoice, array $in): void
    {
        $versionOk = (string) ($in['accepted_plan_version_id'] ?? '') === (string) $invoice->plan_version_id;
        $amountOk = (int) ($in['accepted_amount_minor'] ?? -1) === (int) $invoice->amount_minor;
        $explicit = filter_var($in['terms_acknowledged'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $versionOk || ! $amountOk) {
            throw new PaymentRefusal('SUBSCRIPTION_TERMS_CHANGED', 'The plan or price you accepted is not the one on this invoice. Review the invoice terms and accept them to pay.', 409,
                ['invoice_plan_version_id' => (string) $invoice->plan_version_id, 'invoice_amount_minor' => (int) $invoice->amount_minor]);
        }
        if ($invoice->terms_changed && ! $explicit) {
            throw new PaymentRefusal('SUBSCRIPTION_TERMS_CHANGED', 'The terms on this invoice changed. Accept the new terms explicitly to pay.', 409, ['explicit_acceptance_required' => true]);
        }
    }

    /** @param array<string, mixed> $intent */
    private function sameIntentOrFail(SubscriptionPayment $existing, array $intent): SubscriptionPayment
    {
        $stored = ['subscription_invoice_id' => (string) $existing->subscription_invoice_id, 'amount_minor' => (int) $existing->amount_minor, 'reference_key' => (string) $existing->reference_key];
        if ($stored !== $intent) {
            throw new PaymentRefusal('IDEMPOTENCY_KEY_CONFLICT', 'This Idempotency-Key was already used for a different payment.', 409);
        }

        return $existing;
    }

    private function byKey(string $businessId, string $key): ?SubscriptionPayment
    {
        return SubscriptionPayment::query()->where('business_id', $businessId)->where('idempotency_key', $key)->first();
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array{0: SubscriptionPayment, 1: bool}
     */
    private function resolveUniqueViolation(QueryException $e, string $businessId, string $key, array $intent): array
    {
        $message = strtolower($e->getMessage());
        if (! in_array((string) $e->getCode(), ['23000', '23505'], true) && ! str_contains($message, 'unique')) {
            throw $e;
        }
        if ($existing = $this->byKey($businessId, $key)) {
            // A lost race with the identical request: the first one won, this one is its replay.
            return [$this->sameIntentOrFail($existing, $intent), true];
        }
        if (str_contains($message, 'one_live') || str_contains($message, 'subscription_invoice_id')) {
            throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_ALREADY_PENDING', 'A payment for this invoice is already waiting for verification or has been verified.', 409);
        }
        if (str_contains($message, 'proof_key')) {
            throw $this->proofReused();
        }

        throw $this->referenceTaken();
    }

    private function proofReused(): PaymentRefusal
    {
        // Deliberately generic, like referenceTaken(): it never reveals which restaurant or which path used the screenshot.
        return new PaymentRefusal('SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED', 'This payment screenshot was already submitted for another payment. Upload the screenshot of this transfer.', 422);
    }

    private function referenceTaken(): PaymentRefusal
    {
        // Deliberately generic: it never reveals which path or which restaurant used the reference.
        return new PaymentRefusal('PAYMENT_REFERENCE_ALREADY_CLAIMED', 'This payment reference was already submitted.', 409);
    }

    private function assertSuperAdmin(string $actorId): void
    {
        $user = User::query()->find($actorId);
        if (! $user || ! $user->is_superadmin) {
            throw new PaymentRefusal('FORBIDDEN_SUPERADMIN', 'Only a SuperAdmin can do this.', 403);
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 500) {
            throw new PaymentRefusal('REASON_REQUIRED', 'A reason of 1 to 500 characters is required.', 422);
        }

        return $reason;
    }

    private function raise(string $kind, SubscriptionPayment $payment, string $subscriptionId, CarbonImmutable $at): void
    {
        $facts = ['payment_id' => (string) $payment->id, 'invoice_id' => (string) $payment->subscription_invoice_id, 'amount_minor' => (int) $payment->amount_minor];
        $dedupe = Str::of($kind)->after('subscription_')->replace('_', '-')->toString().':'.$payment->id;
        DB::afterCommit(fn () => event(new SubscriptionLifecycleEvent($kind, (string) $payment->business_id, $subscriptionId, (string) $payment->id, $dedupe, $at, $facts)));
    }

    private function asRefusal(InvalidArgumentException $e): PaymentRefusal
    {
        [$code, $message] = \App\Support\ServiceMessage::split($e->getMessage(), 'SUBSCRIPTION_PAYMENT_PROOF_INVALID');

        return new PaymentRefusal($code, $message, 422);
    }

    /** @param array{storage_disk: string, file_path: string}|null $stored */
    private function discard(?array $stored): void
    {
        if ($stored !== null) {
            $this->storage->deleteIfExists($stored['storage_disk'], $stored['file_path']);
        }
    }
}
