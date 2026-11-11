<?php

namespace App\Domain\Billing\Events;

use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use Carbon\CarbonInterface;

final class PpoStatementBillReadyEvent extends BillingDomainEvent
{
    public function __construct(
        BusinessBillingStatement $statement,
        ?CarbonInterface $occurredAt = null,
        ?string $actorId = null,
        ?string $eventId = null,
    ) {
        parent::__construct(
            businessId: (string) $statement->business_id,
            billingModel: BusinessBillingContract::MODEL_PAY_PER_ORDER,
            eventType: 'ppo.statement.bill_ready',
            entityType: 'statement',
            entityId: (string) $statement->id,
            payload: [
                'statement_number' => (string) $statement->statement_number,
                'period_start' => $statement->period_start?->toIso8601String(),
                'period_end' => $statement->period_end?->toIso8601String(),
                'final_payable_minor' => (int) $statement->final_payable_minor,
                'outstanding_minor' => (int) $statement->outstanding_minor,
                'currency' => (string) $statement->currency,
                'due_at' => $statement->due_at?->toIso8601String(),
            ],
            occurredAt: $occurredAt,
            actorId: $actorId,
            eventId: $eventId,
        );
    }
}

