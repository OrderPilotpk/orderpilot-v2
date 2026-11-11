<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonInterface;

final class MonthlyInvoiceIssuedEvent extends BillingDomainEvent
{
    public function __construct(
        SubscriptionInvoice $invoice,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $invoice->business_id,
            billingModel: BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            eventType: 'monthly.invoice.issued',
            entityType: 'invoice',
            entityId: (string) $invoice->id,
            payload: [
                'invoice_number' => (string) $invoice->invoice_number,
                'period_start' => $invoice->period_start?->toIso8601String(),
                'period_end' => $invoice->period_end?->toIso8601String(),
                'final_payable_minor' => (int) $invoice->final_payable_minor,
                'outstanding_minor' => (int) $invoice->outstanding_minor,
                'currency' => (string) $invoice->currency,
                'due_at' => $invoice->due_at?->toIso8601String(),
                'invoice_status' => (string) $invoice->invoice_status,
                'collection_status' => (string) $invoice->collection_status,
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

