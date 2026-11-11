<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonInterface;

final class MonthlyInvoiceOverdueEvent extends BillingDomainEvent
{
    public function __construct(
        SubscriptionInvoice $invoice,
        string $stage = 'overdue_1', // overdue_1, overdue_3, overdue_7
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $invoice->business_id,
            billingModel: BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            eventType: "monthly.invoice.{$stage}",
            entityType: 'invoice',
            entityId: (string) $invoice->id,
            payload: [
                'invoice_number' => (string) $invoice->invoice_number,
                'outstanding_minor' => (int) $invoice->outstanding_minor,
                'currency' => (string) $invoice->currency,
                'due_at' => $invoice->due_at?->toIso8601String(),
                'stage' => $stage,
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

