<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use App\Models\SubscriptionInvoice;

/** What `reopenOrReplaceAfterReversal` did. `replacement` is the open invoice that now stands in for a paid invoice that stayed paid. */
final class InvoiceReversalOutcome
{
    public const REOPENED = 'reopened';

    public const KEPT_PAID_REPLACED = 'kept_paid_replaced';

    public const NOOP = 'noop';

    public function __construct(
        public readonly string $action,
        public readonly SubscriptionInvoice $invoice,
        public readonly ?SubscriptionInvoice $replacement = null,
    ) {}
}
