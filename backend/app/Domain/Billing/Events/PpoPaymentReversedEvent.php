<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\CommercialPayment;
use Carbon\CarbonInterface;

final class PpoPaymentReversedEvent extends BillingDomainEvent
{
    public function __construct(
        CommercialPayment $payment,
        string $reason,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $payment->business_id,
            billingModel: BusinessBillingContract::MODEL_PAY_PER_ORDER,
            eventType: 'ppo.payment.reversed',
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

