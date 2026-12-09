<?php

namespace App\Domain\CommercialBilling\Subscriptions;

/** The five derived states of a subscription (spec §8.2). Never stored as a status: always computed from coverage periods and the clock. */
final class SubscriptionState
{
    public const TRIALING = 'trialing';

    public const ACTIVE = 'active';

    public const GRACE = 'grace';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    public const ALL = [self::TRIALING, self::ACTIVE, self::GRACE, self::EXPIRED, self::CANCELLED];

    /** States in which the plan applies (spec §10.2): the plan's features, limits and AI are available. */
    public const ENTITLED = [self::TRIALING, self::ACTIVE, self::GRACE];
}
