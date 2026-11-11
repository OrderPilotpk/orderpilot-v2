<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\CommercialPayment;
use Carbon\CarbonInterface;

final class PpoPaymentVerifiedEvent extends BillingDomainEvent
{
    public function __construct(
        CommercialPayment $payment,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $payment->business_id,
            billingModel: BusinessBillingContract::MODEL_PAY_PER_ORDER,
            eventType: 'ppo.payment.verified',
            entityType: 'payment',
            entityId: (string) $payment->id,
            payload: [
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => (string) $payment->currency,
                'verified_at' => $payment->verified_at?->toIso8601String(),
                'status' => (string) $payment->status,
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

