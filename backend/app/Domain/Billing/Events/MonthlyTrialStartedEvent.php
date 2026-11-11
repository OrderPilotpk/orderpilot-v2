<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use Carbon\CarbonInterface;

final class MonthlyTrialStartedEvent extends BillingDomainEvent
{
    public function __construct(
        BusinessSubscription $subscription,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: (string) $subscription->business_id,
            billingModel: BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            eventType: 'monthly.subscription.trial_started',
            entityType: 'subscription',
            entityId: (string) $subscription->id,
            payload: [
                'trial_started_at' => $subscription->trial_started_at?->toIso8601String(),
                'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                'currency' => (string) $subscription->currency,
                'plan_version_id' => (string) $subscription->subscription_plan_version_id,
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

