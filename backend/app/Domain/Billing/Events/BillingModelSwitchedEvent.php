<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use Carbon\CarbonInterface;

final class BillingModelSwitchedEvent extends BillingDomainEvent
{
    public function __construct(
        string $businessId,
        BusinessBillingContract $newContract,
        string $fromModel,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
    ) {
        parent::__construct(
            businessId: $businessId,
            billingModel: (string) $newContract->billing_model,
            eventType: 'billing.model.switched',
            entityType: 'contract',
            entityId: (string) $newContract->id,
            payload: [
                'from_model' => $fromModel,
                'to_model' => (string) $newContract->billing_model,
                'effective_from' => $newContract->effective_from?->toIso8601String(),
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
        );
    }
}

