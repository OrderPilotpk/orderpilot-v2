<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\SubscriptionPayment;
use Carbon\CarbonInterface;

final class MonthlyPaymentReversedEvent extends BillingDomainEvent
{
    public function __construct(
        SubscriptionPayment $payment,
        string $reason,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $payment->business_id,
            billingModel: BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            eventType: 'monthly.payment.reversed',
            entityType: 'payment',
            entityId: (string) $payment->id,
            payload: [
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => (string) $payment->currency,
                'reversed_at' => $payment->reversed_at?->toIso8601String(),
                'reason' => $reason,
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

