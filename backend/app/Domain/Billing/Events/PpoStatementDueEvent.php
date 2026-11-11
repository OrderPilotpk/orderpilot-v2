<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use Carbon\CarbonInterface;

final class PpoStatementDueEvent extends BillingDomainEvent
{
    public function __construct(
        BusinessBillingStatement $statement,
        string $stage = 'due', // pre_due, due
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
        ?string $eventId = null,
    ) {
        parent::__construct(
            businessId: (string) $statement->business_id,
            billingModel: BusinessBillingContract::MODEL_PAY_PER_ORDER,
            eventType: $stage === 'pre_due' ? 'ppo.statement.pre_due' : 'ppo.statement.due',
            entityType: 'statement',
            entityId: (string) $statement->id,
            payload: [
                'statement_number' => (string) $statement->statement_number,
                'outstanding_minor' => (int) $statement->outstanding_minor,
                'currency' => (string) $statement->currency,
                'due_at' => $statement->due_at?->toIso8601String(),
                'stage' => $stage,
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
            eventId: $eventId,
        );
    }
}

