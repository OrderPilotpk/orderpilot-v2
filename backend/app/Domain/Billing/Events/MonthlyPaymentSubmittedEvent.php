<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\SubscriptionPayment;
use Carbon\CarbonInterface;

final class MonthlyPaymentSubmittedEvent extends BillingDomainEvent
{
    public function __construct(
        SubscriptionPayment $payment,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $payment->business_id,
            billingModel: BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            eventType: 'monthly.payment.submitted',
            entityType: 'payment',
            entityId: (string) $payment->id,
            payload: [
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => (string) $payment->currency,
                'method' => (string) $payment->payment_method,
                'status' => (string) $payment->status,
                'submitted_at' => $payment->submitted_at?->toIso8601String(),
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

