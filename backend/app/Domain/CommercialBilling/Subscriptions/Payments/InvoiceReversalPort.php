<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;

/**
 * The seam to the invoice workstream for a payment reversal. The payment service calls it INSIDE the reversal transaction while it holds
 * business -> reference -> subscription -> invoices (by id) -> payment. The reversed invoice always comes back as `open` with its
 * original terms; a later open invoice that carries no money is voided by the system; one with a pending payment refuses the reversal
 * (docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md). Implementations must not take locks in another order.
 */
interface InvoiceReversalPort
{
    /** Throws PaymentRefusal (nothing has changed yet) when the reversal must not proceed. Called before the period is voided. */
    public function assertReopenable(SubscriptionPayment $payment): void;

    /** Called after the payment is marked reversed and its period voided. Returns the reopened invoice. */
    public function reopenAfterReversal(SubscriptionInvoice $invoice, SubscriptionPayment $payment, string $reason, string $actorId, CarbonImmutable $at): SubscriptionInvoice;
}
