<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceException;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;

/**
 * Production binding of the reversal seam: delegates to the invoice service, which owns the reopening rule
 * (docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md). Returns the invoice that is open again for the reversed coverage.
 */
final class InvoiceServiceReversal implements InvoiceReversalPort
{
    public function __construct(private readonly SubscriptionInvoiceService $invoices) {}

    public function assertReopenable(SubscriptionPayment $payment): void
    {
        try {
            $this->invoices->assertReopenable($payment);
        } catch (SubscriptionInvoiceException $e) {
            throw new PaymentRefusal($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
    }

    public function reopenAfterReversal(SubscriptionInvoice $invoice, SubscriptionPayment $payment, string $reason, string $actorId, CarbonImmutable $at): SubscriptionInvoice
    {
        try {
            return $this->invoices->reopenAfterReversal($payment, $actorId, $at)->invoice;
        } catch (SubscriptionInvoiceException $e) {
            throw new PaymentRefusal($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
    }
}
