<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use App\Models\SubscriptionInvoice;

/**
 * What `reopenAfterReversal` did. The reversed invoice is always the one that comes back (`invoice`); `superseded` lists the later,
 * unpaid invoices the system voided to make room for it (the one-open-invoice rule).
 */
final class InvoiceReversalOutcome
{
    public const REOPENED = 'reopened';

    public const REOPENED_SUPERSEDING = 'reopened_superseding';

    public const NOOP = 'noop';

    /** @param list<SubscriptionInvoice> $superseded */
    public function __construct(
        public readonly string $action,
        public readonly SubscriptionInvoice $invoice,
        public readonly array $superseded = [],
    ) {}
}
