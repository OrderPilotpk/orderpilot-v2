<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;

/**
 * Default reversal behaviour until the invoice workstream binds its own: reopen the paid invoice when that cannot break the
 * one-open-invoice rule, otherwise refuse the whole reversal (nothing changes) so a human decides. It never invents a replacement.
 */
final class DirectInvoiceReversal implements InvoiceReversalPort
{
    public function reopenOrReplaceAfterReversal(SubscriptionInvoice $invoice, SubscriptionPayment $payment, string $reason, string $actorId, CarbonImmutable $at): SubscriptionInvoice
    {
        if ($invoice->status !== SubscriptionInvoice::STATUS_PAID) {
            throw new PaymentRefusal('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', 'Only a paid invoice can be reopened by a reversal.', 409);
        }
        $otherOpen = SubscriptionInvoice::query()->where('subscription_id', $invoice->subscription_id)->where('status', SubscriptionInvoice::STATUS_OPEN)->exists();
        if ($otherOpen) {
            throw new PaymentRefusal('SUBSCRIPTION_REVERSAL_NEEDS_REPLACEMENT', 'A later invoice is already open for this subscription, so the paid invoice cannot be reopened. Resolve the open invoice first.', 409);
        }
        $invoice->update(['status' => SubscriptionInvoice::STATUS_OPEN, 'paid_at' => null]);

        return $invoice->refresh();
    }
}
