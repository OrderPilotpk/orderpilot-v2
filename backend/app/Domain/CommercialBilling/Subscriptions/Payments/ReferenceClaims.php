<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Domain\CommercialBilling\ReferenceClaimLock;
use App\Models\CommercialPayment;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use App\Models\SubscriptionRefund;
use App\Models\WalletTopUp;

/**
 * One bank transaction funds one operation, across EVERY financial path (spec §9.4 and the §25.2 Phase 3 corrections): PAYG wallet
 * top-ups, legacy commercial (statement) payments, subscription payments, subscription refunds and payment exceptions. The key is
 * the existing normalized "method:REFERENCE" ({@see ReferenceClaimLock::key}). Callers take the advisory lock FIRST (inside their
 * transaction and after the business row), then ask here; a rejected claim frees its reference.
 */
final class ReferenceClaims
{
    /**
     * Claimed by the monthly side: a non-rejected subscription payment, any subscription refund, or any payment exception that holds
     * the reference (open, or resolved: a consumed transfer is never reusable). An exception applied to pending invoice X of business B
     * is released for the one payment that pays X.
     *
     * @param  array{business_id: string, invoice_id: string}|null  $releasedFor
     */
    public function claimedBySubscriptionSide(string $referenceKey, ?string $exceptPaymentId = null, ?string $exceptExceptionId = null, ?array $releasedFor = null): bool
    {
        if (SubscriptionPayment::query()->where('reference_key', $referenceKey)->where('status', '!=', SubscriptionPayment::REJECTED)
            ->when($exceptPaymentId, fn ($q) => $q->where('id', '!=', $exceptPaymentId))->exists()) {
            return true;
        }
        if (SubscriptionRefund::query()->where('reference_key', $referenceKey)->exists()) {
            return true;
        }

        return SubscriptionPaymentException::query()->where('reference_key', $referenceKey)
            ->when($exceptExceptionId, fn ($q) => $q->where('id', '!=', $exceptExceptionId))
            ->get(['id', 'business_id', 'status', 'resolution', 'related_invoice_id'])
            ->reject(fn (SubscriptionPaymentException $e): bool => $releasedFor !== null
                && $e->status === 'resolved' && $e->resolution === 'applied_to_pending_invoice'
                && (string) $e->business_id === $releasedFor['business_id'] && (string) $e->related_invoice_id === $releasedFor['invoice_id'])
            ->isNotEmpty();
    }

    /** Claimed by the PAYG or legacy side: a wallet top-up that still holds its reference, or a non-rejected statement payment. */
    public function claimedByPaygSide(string $referenceKey): bool
    {
        if (WalletTopUp::withoutGlobalScopes()->where('reference_key', $referenceKey)->exists()) {
            return true;
        }
        [$method, $normalized] = array_pad(explode(':', $referenceKey, 2), 2, '');

        return CommercialPayment::withoutGlobalScopes()
            ->where('payment_method', $method)
            ->where('status', '!=', CommercialPayment::STATUS_REJECTED)
            ->whereNotNull('external_reference')
            ->get(['external_reference'])
            ->contains(fn ($payment): bool => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $payment->external_reference)) === $normalized);
    }

    /**
     * QA-BILL-1: a payment screenshot (SHA-256) already backs a subscription payment that was not rejected (pending, verified or
     * reversed), in ANY restaurant. Callers hold ReferenceClaimLock::acquireProof() first.
     */
    public function proofClaimedBySubscriptionSide(string $sha256): bool
    {
        return SubscriptionPayment::query()->where(fn ($q) => $q->where('proof_key', $sha256)
            ->orWhere(fn ($legacy) => $legacy->where('proof_sha256', $sha256)->where('status', '!=', SubscriptionPayment::REJECTED)))->exists();
    }

    /** The screenshot already backs a wallet top-up that still holds it (a rejected top-up releases its proof_key). */
    public function proofClaimedByPaygSide(string $sha256): bool
    {
        return WalletTopUp::withoutGlobalScopes()->where('proof_key', $sha256)->exists();
    }

    /** @param array{business_id: string, invoice_id: string}|null $releasedFor */
    public function claimedAnywhere(string $referenceKey, ?string $exceptPaymentId = null, ?string $exceptExceptionId = null, ?array $releasedFor = null): bool
    {
        return $this->claimedByPaygSide($referenceKey) || $this->claimedBySubscriptionSide($referenceKey, $exceptPaymentId, $exceptExceptionId, $releasedFor);
    }
}
