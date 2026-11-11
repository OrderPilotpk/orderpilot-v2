<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonInterface;

final class MonthlyInvoiceDueEvent extends BillingDomainEvent
{
    public function __construct(
        SubscriptionInvoice $invoice,
        string $stage = 'due', // pre_due, due
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $invoice->business_id,
            billingModel: BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            eventType: $stage === 'pre_due' ? 'monthly.invoice.pre_due' : 'monthly.invoice.due',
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

