<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;

/**
 * The seam to the invoice workstream for a payment reversal (spec §9.3: invoice paid -> open, due date unchanged). The payment service
 * calls it INSIDE the reversal transaction, after the period was voided and while it holds business -> reference -> subscription ->
 * invoice -> payment. The invoice service owns the "or replace" part (a later renewal invoice may already be open: spec §25.2 Phase 3).
 * It must return the invoice that is now open for the reversed coverage and must not take locks in another order.
 */
interface InvoiceReversalPort
{
    public function reopenOrReplaceAfterReversal(SubscriptionInvoice $invoice, SubscriptionPayment $payment, string $reason, string $actorId, CarbonImmutable $at): SubscriptionInvoice;
}
