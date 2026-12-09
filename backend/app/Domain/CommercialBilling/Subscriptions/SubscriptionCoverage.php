<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The one pure function that derives a subscription's state (spec §8.2, §8.4). No stored status, no job: only the subscription's own
 * facts, its live (non-voided) coverage periods and the instant asked about. All intervals are half-open: a period covers
 * `starts_at <= t < ends_at`; the trial ends exclusive; grace covers `anchor <= t < anchor + grace_hours`.
 *
 * Order of the rules: covered -> active; trial -> trialing; deliberately cancelled -> cancelled (never grace, A-3);
 * grace (only when configured and allowed for the subscription) -> grace; otherwise expired.
 * An immediate cancellation caps coverage at cancelled_at; a period-end cancellation has cancelled_at = the end of coverage, so it
 * changes nothing until that instant.
 */
final class SubscriptionCoverage
{
    /** @param iterable<SubscriptionPeriod> $periods any periods of the subscription; voided ones are ignored */
    public static function stateAt(BusinessSubscription $subscription, CarbonInterface $at, iterable $periods, ?int $graceHours): SubscriptionStatus
    {
        $t = CarbonImmutable::instance($at);
        $live = [];
        foreach ($periods as $period) {
            if ($period->voided_at === null) {
                $live[] = $period;
            }
        }
        $cancelAt = $subscription->cancelled_at ? CarbonImmutable::instance($subscription->cancelled_at) : null;
        $trialEnds = $subscription->trial_ends_at ? CarbonImmutable::instance($subscription->trial_ends_at) : null;
        $started = CarbonImmutable::instance($subscription->started_at);
        $graceHours = $graceHours !== null && $graceHours > 0 ? $graceHours : null;

        $coveredUntil = $trialEnds;
        $covering = null;
        $latestStarted = null;                              // the latest period that has begun by t (its version applies in trial and grace)
        $endOfBegun = null;                                 // the latest end among periods that have begun by t
        foreach ($live as $p) {
            $end = CarbonImmutable::instance($p->ends_at);
            $start = CarbonImmutable::instance($p->starts_at);
            if ($coveredUntil === null || $end->greaterThan($coveredUntil)) {
                $coveredUntil = $end;
            }
            if ($start->lessThanOrEqualTo($t)) {
                if ($latestStarted === null || $start->greaterThan(CarbonImmutable::instance($latestStarted->starts_at))) {
                    $latestStarted = $p;
                }
                if ($endOfBegun === null || $end->greaterThan($endOfBegun)) {
                    $endOfBegun = $end;
                }
                if ($t->lessThan($end) && ($cancelAt === null || $t->lessThan($cancelAt))) {
                    $covering = $p;
                }
            }
        }
        $versionId = (string) ($latestStarted?->plan_version_id ?? $subscription->plan_version_id);
        $cancelledNow = $cancelAt !== null && $t->greaterThanOrEqualTo($cancelAt);

        $make = fn (string $state, ?CarbonImmutable $since, ?CarbonImmutable $graceEnds = null, ?SubscriptionPeriod $cover = null) => new SubscriptionStatus(
            (string) $subscription->id, (string) $subscription->business_id, $state, $t, $since, $coveredUntil, $graceEnds,
            $cover?->id, $cover ? CarbonImmutable::instance($cover->starts_at) : null, $cover ? CarbonImmutable::instance($cover->ends_at) : null,
            $cover ? (string) $cover->plan_version_id : $versionId, (bool) $subscription->cancel_at_period_end, $cancelAt,
        );

        if ($covering !== null) {
            return $make(SubscriptionState::ACTIVE, CarbonImmutable::instance($covering->starts_at), null, $covering);
        }
        if ($trialEnds !== null && $t->lessThan($trialEnds) && ! $cancelledNow) {
            return $make(SubscriptionState::TRIALING, $started);
        }
        if ($cancelledNow) {
            return $make(SubscriptionState::CANCELLED, $cancelAt);
        }

        // Not covered, not trialing, not cancelled: the grace anchor is the end of what was last paid or granted (or the trial), never earlier
        // than the start of the subscription itself (a switch made after the trial expired starts its grace at the switch, A-2).
        $anchor = $started;
        foreach ([$trialEnds, $endOfBegun] as $candidate) {
            if ($candidate !== null && $candidate->lessThanOrEqualTo($t) && $candidate->greaterThan($anchor)) {
                $anchor = $candidate;
            }
        }
        if ($graceHours !== null && $subscription->grace_allowed) {
            $graceEnds = $anchor->addHours($graceHours);
            if ($t->lessThan($graceEnds)) {
                return $make(SubscriptionState::GRACE, $anchor, $graceEnds);
            }

            return $make(SubscriptionState::EXPIRED, $graceEnds, $graceEnds);
        }

        return $make(SubscriptionState::EXPIRED, $anchor);
    }
}
