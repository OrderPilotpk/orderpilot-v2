<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\SubscriptionPayment;
use Carbon\CarbonInterface;

final class MonthlyPaymentRejectedEvent extends BillingDomainEvent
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
            eventType: 'monthly.payment.rejected',
            entityType: 'payment',
            entityId: (string) $payment->id,
            payload: [
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => (string) $payment->currency,
                'rejected_at' => $payment->rejected_at?->toIso8601String(),
                'reason' => $reason,
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

