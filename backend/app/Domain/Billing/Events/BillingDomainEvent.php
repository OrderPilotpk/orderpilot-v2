<?php

namespace App\Domain\Billing\Events;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

abstract class BillingDomainEvent implements BillingDomainEventInterface
{
    use SerializesModels;

    public readonly CarbonImmutable $occurredAt;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $businessId,
        public readonly string $billingModel,
        public readonly string $eventType,
        public readonly string $entityType,
        public readonly string $entityId,
        public readonly array $payload,
        ?CarbonInterface $occurredAt = null,
        public readonly ?string $actorId = null,
        public readonly ?string $eventId = null,
        public readonly ?string $dedupeQualifier = null,
    ) {
        $this->occurredAt = $occurredAt !== null
            ? CarbonImmutable::instance($occurredAt)
            : CarbonImmutable::now();
    }
}
