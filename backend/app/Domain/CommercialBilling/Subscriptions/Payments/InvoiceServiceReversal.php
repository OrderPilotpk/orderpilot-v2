<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;

/**
 * Production binding of the reversal seam: delegates to the invoice service, which owns the "reopen or let the already-open invoice
 * stand in" decision table (docs/billing/SUBSCRIPTION_INVOICES.md). Returns the invoice that is open for the reversed coverage.
 */
final class InvoiceServiceReversal implements InvoiceReversalPort
{
    public function __construct(private readonly SubscriptionInvoiceService $invoices) {}

    public function reopenOrReplaceAfterReversal(SubscriptionInvoice $invoice, SubscriptionPayment $payment, string $reason, string $actorId, CarbonImmutable $at): SubscriptionInvoice
    {
        $outcome = $this->invoices->reopenOrReplaceAfterReversal($payment, $actorId, $at);

        return $outcome->replacement ?? $outcome->invoice;
    }
}
