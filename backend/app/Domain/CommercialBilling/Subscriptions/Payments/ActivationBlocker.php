<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;

/**
 * Why a payment for a subscription's invoice can no longer buy coverage (null = it can). One rule, shared by submission, verification and
 * the cancellation hook, mirroring {@see \App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodAppender::append}, which refuses
 * with SUBSCRIPTION_CLOSED in exactly these cases:
 *  - the subscription is closed (`current_guard` is null: replaced, or ended), or
 *  - it was cancelled and the cancellation is already in effect at the instant of activation.
 * A cancellation at period end that has not taken effect yet does not block (the payment extends coverage and keeps its intent).
 */
final class ActivationBlocker
{
    public const REASON_CLOSED = 'subscription_closed';

    public const REASON_CANCELLED = 'subscription_cancelled';

    public static function reason(BusinessSubscription $subscription, CarbonImmutable $at): ?string
    {
        if ($subscription->current_guard !== BusinessSubscription::GUARD_CURRENT) {
            return self::REASON_CLOSED;
        }
        if ($subscription->cancelled_at !== null && CarbonImmutable::instance($subscription->cancelled_at)->lessThanOrEqualTo($at)) {
            return self::REASON_CANCELLED;
        }

        return null;
    }
}
