<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use Carbon\CarbonImmutable;

/** The derived state of one subscription at one instant, with the facts behind it. Immutable; produced only by SubscriptionCoverage. */
final class SubscriptionStatus
{
    public function __construct(
        public readonly string $subscriptionId,
        public readonly string $businessId,
        public readonly string $state,
        public readonly CarbonImmutable $at,
        /** When the current state began (period start, grace start, expiry, cancellation...). */
        public readonly ?CarbonImmutable $since,
        /** The end of everything paid or granted free (the trial and every live period). */
        public readonly ?CarbonImmutable $coveredUntil,
        public readonly ?CarbonImmutable $graceEndsAt,
        public readonly ?string $coveringPeriodId,
        public readonly ?CarbonImmutable $coveringStartsAt,
        public readonly ?CarbonImmutable $coveringEndsAt,
        /** The plan version whose features and limits apply now (covering period; else the latest covering or pinned version). */
        public readonly string $entitledVersionId,
        public readonly bool $cancelAtPeriodEnd,
        public readonly ?CarbonImmutable $cancelEffectiveAt,
    ) {}

    public function entitled(): bool
    {
        return in_array($this->state, SubscriptionState::ENTITLED, true);
    }

    /** Expired or cancelled: the plan no longer applies and new orders and AI automation stop (spec §10.3). */
    public function inactive(): bool
    {
        return ! $this->entitled();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'since' => $this->since?->toIso8601String(),
            'covered_until' => $this->coveredUntil?->toIso8601String(),
            'grace_ends_at' => $this->graceEndsAt?->toIso8601String(),
            'cancel_at_period_end' => $this->cancelAtPeriodEnd,
            'cancel_effective_at' => $this->cancelEffectiveAt?->toIso8601String(),
        ];
    }
}
