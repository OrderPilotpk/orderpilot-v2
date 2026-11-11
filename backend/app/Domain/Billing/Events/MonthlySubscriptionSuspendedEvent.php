<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use Carbon\CarbonInterface;

final class MonthlySubscriptionSuspendedEvent extends BillingDomainEvent
{
    public function __construct(
        BusinessSubscription $subscription,
        string $reason,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $subscription->business_id,
            billingModel: BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            eventType: 'monthly.subscription.suspended',
            entityType: 'subscription',
            entityId: (string) $subscription->id,
            payload: [
                'status' => 'suspended',
                'reason' => $reason,
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'currency' => (string) $subscription->currency,
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

