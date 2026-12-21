<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\ReferenceClaimLock;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\Business;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use App\Models\SubscriptionRefund;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Reconciliation of money that does not fit an invoice (spec ยง9.5) and the audited records of off-platform refunds.
 * An exception NEVER creates coverage and never moves money. Resolutions:
 *  - link:    the exception amount equals an open invoice; the normal submit + verify path then runs, so activation happens exactly once.
 *  - refund:  an off-platform bank refund. Two administrators: one REQUESTS (reference + method), a different one CONFIRMS, which appends
 *             the immutable subscription_refunds row. The refund's own bank reference claims its reference_key across all paths.
 *  - dismiss: closed with no action, with a reason.
 * Lock order: business -> advisory reference lock -> exception row.
 */
final class SubscriptionReconciliationService
{
    /** Kinds an administrator may open by hand. */
    public const KINDS = ['duplicate_transfer', 'incorrect_amount', 'overpayment', 'underpayment', 'unmatched_receipt'];

    /** Opened by the system when a payment arrives for (or is pending on) a subscription that can no longer be activated. Never opened by hand. */
    public const KIND_NOT_ACTIVATABLE = 'payment_not_activatable';

    /** The stable system reason stored as the payment's reject_reason when it moves to an exception. */
    public const SYSTEM_REJECT_REASON = 'cannot_activate';

    public function __construct(
        private readonly CommercialAuditService $audit,
        private readonly ReferenceClaimLock $locks,
        private readonly ReferenceClaims $claims,
        private readonly SubscriptionInvoiceService $invoices,
    ) {}

    /**
     * Moves a PENDING payment that can no longer be activated to its terminal state and opens the audited exception that carries its
     * money and its bank reference, in the caller's transaction (spec ง9.5; docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md R7):
     *
     *  - payment pending -> rejected (system reason `cannot_activate`, no rejecting administrator). That is the only terminal state the
     *    payment matrix allows from pending without coverage, and a rejected payment frees its reference claim ...
     *  - ... which the new open exception takes over in the same transaction (the claim index of the exception is unique among open rows
     *    and the claim query counts every exception, open or resolved), so a consumed transfer can never be reused;
     *  - the amount, the reference key, the invoice and the payment are copied onto the exception; manual reconciliation (link, refund by
     *    TWO administrators, dismiss) works exactly as for any other exception.
     * The invoice is left as it is (the caller voids it or has already voided it). No period is created and no money moves.
     *
     * The caller holds business -> reference (of this payment) -> subscription -> invoice -> payment and has re-read the payment as pending.
     */
    public function openForUnactivatablePayment(SubscriptionPayment $payment, string $blocker, string $createdById, ?string $actorId, CarbonImmutable $at): SubscriptionPaymentException
    {
        if ($payment->status !== SubscriptionPayment::PENDING) {
            throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', 'Only a payment waiting for verification can be moved to an exception.', 409);
        }
        $payment->update(['status' => SubscriptionPayment::REJECTED, 'rejected_by_id' => null, 'rejected_at' => $at, 'reject_reason' => self::SYSTEM_REJECT_REASON, 'proof_key' => null]);
        $reason = "Money was claimed for a subscription that can no longer be activated ({$blocker}). It is held here for reconciliation: refund it (two administrators), apply it to an open invoice, or close it with a reason.";
        $exception = SubscriptionPaymentException::query()->create([
            'business_id' => $payment->business_id, 'kind' => self::KIND_NOT_ACTIVATABLE, 'amount_minor' => (int) $payment->amount_minor, 'reference_key' => $payment->reference_key,
            'related_invoice_id' => $payment->subscription_invoice_id, 'related_payment_id' => $payment->id, 'status' => 'open', 'reason' => $reason, 'created_by_id' => $createdById,
        ]);
        $actorType = $actorId === null ? 'system' : 'user';
        $this->audit->record((string) $payment->business_id, 'subscription_payment_rejected', $payment, $actorType, $actorId, self::SYSTEM_REJECT_REASON, $payment->external_reference,
            ['status' => SubscriptionPayment::PENDING], ['status' => SubscriptionPayment::REJECTED, 'system_reason' => self::SYSTEM_REJECT_REASON, 'exception_id' => (string) $exception->id]);
        $this->audit->record((string) $payment->business_id, 'subscription_exception_opened', $exception, $actorType, $actorId, $reason, $payment->external_reference, null,
            ['kind' => self::KIND_NOT_ACTIVATABLE, 'amount_minor' => (int) $payment->amount_minor, 'related_invoice_id' => (string) $payment->subscription_invoice_id, 'related_payment_id' => (string) $payment->id, 'blocker' => $blocker]);

        $invoice = SubscriptionInvoice::query()->findOrFail($payment->subscription_invoice_id);
        $this->invoices->voidWhenUnpayable($invoice, 'Subscription can no longer be activated; the invoice cannot be paid ('.$blocker.').', $actorId, $at);
        $subscriptionId = (string) $invoice->subscription_id;
        $facts = ['payment_id' => (string) $payment->id, 'invoice_id' => (string) $payment->subscription_invoice_id, 'amount_minor' => (int) $payment->amount_minor, 'system_reason' => self::SYSTEM_REJECT_REASON, 'exception_id' => (string) $exception->id];
        DB::afterCommit(static fn () => event(new SubscriptionLifecycleEvent(SubscriptionLifecycleEvent::PAYMENT_REJECTED, (string) $payment->business_id, $subscriptionId, (string) $payment->id, 'payment-rejected:'.$payment->id, $at, $facts)));

        return $exception;
    }

    /**
     * @param  array{business_id: string, kind: string, amount_minor: int, reason: string, payment_method?: ?string, reference?: ?string, related_invoice_id?: ?string, related_payment_id?: ?string}  $in
     */
    public function open(array $in, string $actorId): SubscriptionPaymentException
    {
        $this->assertSuperAdmin($actorId);
        $kind = (string) ($in['kind'] ?? '');
        $amount = (int) ($in['amount_minor'] ?? 0);
        if (! in_array($kind, self::KINDS, true) || $amount < 1) {
            throw new PaymentRefusal('SUBSCRIPTION_EXCEPTION_INVALID', 'Choose a valid exception kind and a positive amount.', 422);
        }
        $reason = $this->reason((string) ($in['reason'] ?? ''));
        $businessId = (string) $in['business_id'];
        $method = isset($in['payment_method']) ? strtolower(trim((string) $in['payment_method'])) : null;
        $reference = isset($in['reference']) ? trim((string) $in['reference']) : null;
        $key = null;
        if ($method !== null || $reference !== null) {
            $key = $this->keyFor($method, $reference);
        }

        try {
            return DB::transaction(function () use ($in, $kind, $amount, $reason, $businessId, $method, $reference, $key, $actorId): SubscriptionPaymentException {
                Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
                if ($key !== null) {
                    $this->locks->acquire((string) $method, (string) $reference);
                }
                $invoiceId = $in['related_invoice_id'] ?? null;
                $paymentId = $in['related_payment_id'] ?? null;
                if ($invoiceId && ! SubscriptionInvoice::query()->where('business_id', $businessId)->whereKey($invoiceId)->exists()) {
                    throw new PaymentRefusal('NOT_FOUND', 'The requested resource was not found.', 404);
                }
                $related = $paymentId ? SubscriptionPayment::query()->where('business_id', $businessId)->whereKey($paymentId)->first() : null;
                if ($paymentId && ! $related) {
                    throw new PaymentRefusal('NOT_FOUND', 'The requested resource was not found.', 404);
                }
                // A duplicate or wrong-amount note about an existing payment may name that payment's own transfer; nothing else may.
                $mirrors = $related !== null && $key !== null && (string) $related->reference_key === $key;
                if ($key !== null && $this->claims->claimedAnywhere($key, exceptPaymentId: $mirrors ? (string) $related->id : null)) {
                    throw $this->referenceTaken();
                }
                $exception = SubscriptionPaymentException::query()->create([
                    'business_id' => $businessId, 'kind' => $kind, 'amount_minor' => $amount, 'reference_key' => $key, 'related_invoice_id' => $invoiceId,
                    'related_payment_id' => $paymentId, 'status' => 'open', 'reason' => $reason, 'created_by_id' => $actorId,
                ]);
                $this->audit->record($businessId, 'subscription_exception_opened', $exception, 'user', $actorId, $reason, $reference, null,
                    ['kind' => $kind, 'amount_minor' => $amount, 'related_invoice_id' => $invoiceId, 'related_payment_id' => $paymentId]);

                return $exception;
            });
        } catch (QueryException $e) {
            if (str_contains(strtolower($e->getMessage()), 'unique')) {
                throw $this->referenceTaken();
            }

            throw $e;
        }
    }

    /**
     * @param  array{invoice_id?: ?string, payment_method?: ?string, reference?: ?string, reason?: ?string}  $in
     */
    public function resolve(string $exceptionId, string $resolution, array $in, string $actorId): SubscriptionPaymentException
    {
        $this->assertSuperAdmin($actorId);
        if (! in_array($resolution, ['link', 'refund', 'dismiss'], true)) {
            throw new PaymentRefusal('SUBSCRIPTION_EXCEPTION_INVALID', 'The resolution must be link, refund or dismiss.', 422);
        }
        $refundKey = null;
        if ($resolution === 'refund') {
            $refundKey = $this->keyFor(isset($in['payment_method']) ? strtolower(trim((string) $in['payment_method'])) : null, isset($in['reference']) ? trim((string) $in['reference']) : null);
        }
        $reason = $resolution === 'dismiss' ? $this->reason((string) ($in['reason'] ?? '')) : (trim((string) ($in['reason'] ?? '')) ?: null);
        $head = $this->find($exceptionId);
        $at = CarbonImmutable::now();

        return DB::transaction(function () use ($head, $resolution, $in, $actorId, $refundKey, $reason, $at): SubscriptionPaymentException {
            Business::query()->whereKey($head->business_id)->lockForUpdate()->firstOrFail();
            if ($refundKey !== null) {
                $this->locks->acquire((string) $in['payment_method'], (string) $in['reference']);
            }
            if ($resolution === 'link') {
                // Lock order (spec ง17): the invoice is locked BEFORE the exception row (invoice -> payment -> exception), so a link can never
                // wait on an invoice while holding the exception that a payment path is about to insert against.
                $linkInvoiceId = (string) ($in['invoice_id'] ?? $head->related_invoice_id ?? '');
                if ($linkInvoiceId !== '') {
                    SubscriptionInvoice::query()->where('business_id', $head->business_id)->whereKey($linkInvoiceId)->lockForUpdate()->first();
                }
            }
            $exception = SubscriptionPaymentException::query()->whereKey($head->id)->lockForUpdate()->firstOrFail();
            if ($exception->status !== 'open') {
                throw new PaymentRefusal('SUBSCRIPTION_EXCEPTION_NOT_OPEN', 'This exception is already resolved.', 409);
            }

            if ($resolution === 'dismiss') {
                $exception->update(['status' => 'resolved', 'resolution' => 'closed_no_action', 'resolved_by_id' => $actorId, 'resolved_at' => $at, 'refund_reference' => null, 'confirmed_by_id' => null]);
                $this->audit->record((string) $exception->business_id, 'subscription_exception_dismissed', $exception, 'user', $actorId, $reason, null, ['status' => 'open'], ['status' => 'resolved', 'resolution' => 'closed_no_action']);

                return $exception->refresh();
            }

            if ($resolution === 'link') {
                if ($exception->kind === 'duplicate_transfer') {
                    throw new PaymentRefusal('SUBSCRIPTION_EXCEPTION_RESOLUTION_INVALID', 'A duplicate transfer can be refunded or dismissed, never applied to an invoice.', 422);
                }
                $invoiceId = (string) ($in['invoice_id'] ?? $exception->related_invoice_id ?? '');
                $invoice = SubscriptionInvoice::query()->where('business_id', $exception->business_id)->whereKey($invoiceId)->first();
                if (! $invoice) {
                    throw new PaymentRefusal('NOT_FOUND', 'The requested resource was not found.', 404);
                }
                $invoice = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                if ($invoice->status !== SubscriptionInvoice::STATUS_OPEN) {
                    throw new PaymentRefusal('SUBSCRIPTION_INVOICE_NOT_OPEN', 'This invoice is not open for payment.', 409);
                }
                if ((int) $invoice->amount_minor !== (int) $exception->amount_minor) {
                    throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH', 'The exception amount must equal the open invoice amount exactly.', 422, ['expected_amount_minor' => (int) $invoice->amount_minor]);
                }
                if (SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->whereIn('status', [SubscriptionPayment::PENDING, SubscriptionPayment::VERIFIED])->exists()) {
                    throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_ALREADY_PENDING', 'A payment for this invoice is already waiting for verification or has been verified.', 409);
                }
                // A consumed bank transfer (already behind a payment, refund or another path) can never be applied again.
                if ($exception->reference_key !== null && $this->claims->claimedAnywhere((string) $exception->reference_key, exceptExceptionId: (string) $exception->id)) {
                    throw $this->referenceTaken();
                }
                $exception->update(['status' => 'resolved', 'resolution' => 'applied_to_pending_invoice', 'related_invoice_id' => $invoice->id, 'resolved_by_id' => $actorId, 'resolved_at' => $at]);
                $this->audit->record((string) $exception->business_id, 'subscription_exception_linked', $exception, 'user', $actorId, $reason, null, ['status' => 'open'],
                    ['status' => 'resolved', 'resolution' => 'applied_to_pending_invoice', 'invoice_id' => (string) $invoice->id]);

                return $exception->refresh();
            }

            // Refund request: remembers WHO asked and the outbound reference; the money record only exists after a second admin confirms.
            if ($exception->reference_key !== null && $refundKey === $exception->reference_key) {
                throw new PaymentRefusal('SUBSCRIPTION_REFUND_REFERENCE_INVALID', 'The refund needs its own bank reference, not the one of the money received.', 422);
            }
            if ($this->claims->claimedAnywhere((string) $refundKey, exceptExceptionId: (string) $exception->id)) {
                throw $this->referenceTaken();
            }
            $exception->update(['resolution' => 'refunded_off_platform', 'refund_reference' => strtolower(trim((string) $in['payment_method'])).':'.trim((string) $in['reference']),
                'resolved_by_id' => $actorId, 'confirmed_by_id' => null, 'resolved_at' => null]);
            $this->audit->record((string) $exception->business_id, 'subscription_refund_requested', $exception, 'user', $actorId, $reason, (string) $in['reference'], ['status' => 'open'],
                ['status' => 'open', 'resolution' => 'refunded_off_platform', 'awaiting' => 'second_administrator']);

            return $exception->refresh();
        });
    }

    /** The second administrator confirms the off-platform refund: appends the immutable refund record and closes the exception. */
    public function confirmRefund(string $exceptionId, string $actorId): SubscriptionRefund
    {
        $this->assertSuperAdmin($actorId);
        $head = $this->find($exceptionId);
        $at = CarbonImmutable::now();

        try {
            return DB::transaction(function () use ($head, $actorId, $at): SubscriptionRefund {
                Business::query()->whereKey($head->business_id)->lockForUpdate()->firstOrFail();
                [$method, $reference] = array_pad(explode(':', (string) $head->refund_reference, 2), 2, '');
                if ($head->refund_reference !== null) {
                    $this->locks->acquire($method, $reference);
                }
                $exception = SubscriptionPaymentException::query()->whereKey($head->id)->lockForUpdate()->firstOrFail();
                if ($exception->status === 'open' && $exception->refund_reference !== $head->refund_reference) {
                    throw new PaymentRefusal('SUBSCRIPTION_EXCEPTION_CHANGED', 'The refund request changed while you were confirming it. Review it and confirm again.', 409);
                }
                if ($exception->status === 'resolved' && $exception->resolution === 'refunded_off_platform') {
                    return SubscriptionRefund::query()->where('exception_id', $exception->id)->firstOrFail();
                }
                if ($exception->status !== 'open' || $exception->resolution !== 'refunded_off_platform' || $exception->refund_reference === null || $exception->resolved_by_id === null) {
                    throw new PaymentRefusal('SUBSCRIPTION_EXCEPTION_NOT_PENDING_REFUND', 'There is no refund request waiting for confirmation on this exception.', 409);
                }
                if ((string) $exception->resolved_by_id === $actorId) {
                    throw new PaymentRefusal('PAYMENT_SAME_ACTOR', 'A refund must be confirmed by a different administrator than the one who requested it.', 403);
                }
                [$method, $reference] = array_pad(explode(':', (string) $exception->refund_reference, 2), 2, '');
                $key = ReferenceClaimLock::key($method, $reference);
                if ($this->claims->claimedAnywhere($key, exceptExceptionId: (string) $exception->id)) {
                    throw $this->referenceTaken();
                }
                $refund = SubscriptionRefund::query()->create([
                    'business_id' => $exception->business_id, 'subscription_payment_id' => $exception->related_payment_id, 'exception_id' => $exception->id,
                    'amount_minor' => $exception->amount_minor, 'currency' => 'PKR', 'bank_reference' => $reference, 'reference_key' => $key,
                    'reason' => $exception->reason, 'requested_by_id' => $exception->resolved_by_id, 'approved_by_id' => $actorId,
                ]);
                $exception->update(['status' => 'resolved', 'confirmed_by_id' => $actorId, 'resolved_at' => $at]);
                $this->audit->record((string) $exception->business_id, 'subscription_refund_recorded', $refund, 'user', $actorId, $exception->reason, $reference,
                    ['status' => 'open'], ['status' => 'resolved', 'refund_id' => (string) $refund->id, 'amount_minor' => (int) $refund->amount_minor, 'requested_by_id' => (string) $refund->requested_by_id]);

                return $refund;
            });
        } catch (QueryException $e) {
            if (str_contains(strtolower($e->getMessage()), 'unique')) {
                throw $this->referenceTaken();
            }

            throw $e;
        }
    }

    // ------------------------------------------------------------------------------------------------------------------

    private function find(string $exceptionId): SubscriptionPaymentException
    {
        return SubscriptionPaymentException::query()->find($exceptionId) ?? throw new PaymentRefusal('NOT_FOUND', 'The requested resource was not found.', 404);
    }

    private function keyFor(?string $method, ?string $reference): string
    {
        $allowed = CommercialReceivingAccount::SUPPORTED_METHODS;
        if ($method === null || ! in_array($method, $allowed, true) || $reference === null || strlen((string) preg_replace('/[^A-Za-z0-9]/', '', $reference)) < 4 || strlen($reference) > 100) {
            throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_REFERENCE_INVALID', 'A payment method and a transaction reference of at least 4 letters or digits are required.', 422);
        }

        return ReferenceClaimLock::key($method, $reference);
    }

    private function referenceTaken(): PaymentRefusal
    {
        return new PaymentRefusal('PAYMENT_REFERENCE_ALREADY_CLAIMED', 'This payment reference was already submitted.', 409);
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 500) {
            throw new PaymentRefusal('REASON_REQUIRED', 'A reason of 1 to 500 characters is required.', 422);
        }

        return $reason;
    }

    private function assertSuperAdmin(string $actorId): void
    {
        $user = User::query()->find($actorId);
        if (! $user || ! $user->is_superadmin) {
            throw new PaymentRefusal('FORBIDDEN_SUPERADMIN', 'Only a SuperAdmin can do this.', 403);
        }
    }
}
