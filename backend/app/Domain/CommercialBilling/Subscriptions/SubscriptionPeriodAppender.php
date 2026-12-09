<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;

/**
 * Appends one immutable coverage period to a subscription (spec §8.3). The single implementation of the period arithmetic, shared by the
 * payment writer and the complimentary grant. The caller holds the business and subscription row locks and is inside a transaction.
 *
 *  start  = max(at, covered_until)            (early or on-time: the purchased days are kept; late: it starts at `at`)
 *  anchor = unchanged when at <= covered_until, otherwise reset to the local day and time of `at`
 *  end    = the boundary `months` calendar months after the local month of the start, recomputed from the anchor
 */
class SubscriptionPeriodAppender
{
    public function __construct(private readonly SubscriptionStatusReader $reader) {}

    /** The end of the trial and of every live period, or null when the subscription has neither. */
    public function coveredUntil(BusinessSubscription $subscription): ?CarbonImmutable
    {
        $end = $subscription->trial_ends_at ? CarbonImmutable::instance($subscription->trial_ends_at) : null;
        foreach ($this->reader->periodsOf($subscription) as $period) {
            $periodEnd = CarbonImmutable::instance($period->ends_at);
            if ($end === null || $periodEnd->greaterThan($end)) {
                $end = $periodEnd;
            }
        }

        return $end;
    }

    /** @return array{0: SubscriptionPeriod, 1: BusinessSubscription} the period and the (possibly re-anchored) subscription */
    public function append(BusinessSubscription $subscription, CarbonImmutable $at, string $versionId, string $source, ?string $paymentId, ?string $reason, ?string $actorId, int $months = 1): array
    {
        if ($subscription->cancelled_at !== null && CarbonImmutable::instance($subscription->cancelled_at)->lessThanOrEqualTo($at)) {
            throw new SubscriptionException('SUBSCRIPTION_CLOSED', 'The subscription was cancelled; it can no longer be extended. Start a new subscription or resolve the payment as an exception.', 409);
        }
        $covered = $this->coveredUntil($subscription);
        $onTime = $covered !== null && $at->lessThanOrEqualTo($covered);
        $start = $onTime ? $covered : $at;
        $attributes = [];
        $anchorDay = (int) $subscription->anchor_day;
        $anchorTime = (string) $subscription->anchor_time;
        if (! $onTime) {
            ['day' => $anchorDay, 'time' => $anchorTime] = CalendarBillingAnchor::anchorOf($at, (string) $subscription->timezone);
            $attributes += ['anchor_day' => $anchorDay, 'anchor_time' => $anchorTime];
        }
        $end = CalendarBillingAnchor::boundaryAfter($start, $anchorDay, $anchorTime, (string) $subscription->timezone, $months);

        $period = SubscriptionPeriod::query()->create([
            'business_id' => $subscription->business_id, 'subscription_id' => $subscription->id, 'plan_version_id' => $versionId,
            'starts_at' => $start, 'ends_at' => $end, 'source' => $source, 'subscription_payment_id' => $paymentId, 'reason' => $reason, 'created_by_id' => $actorId,
        ]);

        // A cancellation at period end keeps its intent: it now takes effect at the end of everything that is covered.
        if ($subscription->cancel_at_period_end && $subscription->cancelled_at !== null && CarbonImmutable::instance($subscription->cancelled_at)->lessThan($end)) {
            $attributes['cancelled_at'] = $end;
        }
        // The version agreed for a later renewal becomes the pinned version once a period at or after its effective start exists.
        if ($subscription->scheduled_plan_version_id !== null && $subscription->scheduled_effective_period_start !== null
            && $start->greaterThanOrEqualTo(CarbonImmutable::instance($subscription->scheduled_effective_period_start))) {
            $scheduled = SubscriptionPlanVersion::query()->findOrFail($subscription->scheduled_plan_version_id);
            $attributes += ['plan_version_id' => $scheduled->id, 'plan_id' => $scheduled->plan_id, 'scheduled_plan_version_id' => null,
                'scheduled_effective_period_start' => null, 'scheduled_notice_at' => null];
        }
        $subscription = SubscriptionLocks::mutate($subscription, $attributes);

        return [$period, $subscription];
    }
}
