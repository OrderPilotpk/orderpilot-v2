<?php

namespace App\Domain\CommercialBilling\Access;

use Carbon\CarbonImmutable;

/**
 * The commercial access dimension of one restaurant at one instant (Phase 7). Derived from the durable state row, the live
 * wallet and the policy; it never reflects the operational dimension (suspension), which is checked first everywhere.
 */
final class CommercialAccessDecision
{
    public const STATE_HEALTHY = 'healthy';

    public const STATE_GRACE = 'grace';

    public const STATE_PAUSED = 'paused';

    /** Not a PAYG restaurant, not approved, or the lifecycle is off: commercial access is not tracked for it. */
    public const STATE_NOT_APPLICABLE = 'not_applicable';

    public const REASON_LIFECYCLE_OFF = 'LIFECYCLE_OFF';

    public const REASON_NOT_PREPAID = 'NOT_PREPAID';

    public const REASON_NOT_APPROVED = 'NOT_APPROVED';

    public const REASON_TRIAL_ACTIVE = 'TRIAL_ACTIVE';

    public const REASON_FUNDED = 'FUNDED';

    /** The pricing cannot be read: an OrderPilot problem, not a shortfall, so no grace starts (paid AI orders still fail closed). */
    public const REASON_PRICING_UNAVAILABLE = 'PRICING_UNAVAILABLE';

    public const REASON_INSUFFICIENT_FUNDS = 'INSUFFICIENT_FUNDS';

    public const REASON_GRACE_ELAPSED = 'GRACE_ELAPSED';

    /** Funds ran short again without any new verified top-up since the last grace started, after that grace had elapsed. */
    public const REASON_GRACE_ALREADY_USED = 'GRACE_ALREADY_USED';

    public function __construct(
        public readonly string $state,
        public readonly string $reasonCode,
        public readonly string $mode,
        public readonly bool $enforcing,
        public readonly ?CarbonImmutable $graceStartedAt = null,
        public readonly ?CarbonImmutable $graceEndsAt = null,
        public readonly ?int $graceHours = null,
        public readonly ?int $availableMinor = null,
        public readonly ?int $admissionFloorMinor = null,
        /** @var array<string, bool> */
        public readonly array $channels = [],
        /** The mode (observe / enforce) in which the current grace episode started; null outside an episode. */
        public readonly ?string $graceMode = null,
        /** Verified top-up money (not reversed) when the current grace episode started: a later shortfall resets grace only above it. */
        public readonly ?int $graceFundingMinor = null,
    ) {}

    public function tracked(): bool
    {
        return in_array($this->state, [self::STATE_HEALTHY, self::STATE_GRACE, self::STATE_PAUSED], true);
    }

    public function restricted(): bool
    {
        return in_array($this->state, [self::STATE_GRACE, self::STATE_PAUSED], true);
    }

    /** Whether new public orders of a channel are accepted, as far as commercial access is concerned. */
    public function channelOpen(string $channel): bool
    {
        return $this->channels[$channel] ?? true;
    }

    /** For the restaurant owner: no wallet amounts, only the state, its timing and which public channels take orders. */
    public function toOwnerArray(): array
    {
        return [
            'state' => $this->state, 'reason_code' => $this->reasonCode, 'enforced' => $this->enforcing,
            'grace_started_at' => $this->graceStartedAt?->toIso8601String(), 'grace_ends_at' => $this->graceEndsAt?->toIso8601String(),
            'public_ordering' => $this->channels,
        ];
    }

    /** For SuperAdmin: also the wallet facts and the policy used. */
    public function toAdminArray(): array
    {
        return $this->toOwnerArray() + [
            'mode' => $this->mode, 'grace_hours' => $this->graceHours,
            'available_minor' => $this->availableMinor, 'admission_floor_minor' => $this->admissionFloorMinor,
        ];
    }
}
