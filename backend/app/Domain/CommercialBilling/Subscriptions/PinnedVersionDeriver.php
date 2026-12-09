<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;

/**
 * Derives which plan version a subscription's `plan_version_id` pointer ("the version used for the NEXT invoice") must carry, from the
 * authoritative records, never from a rollback of an earlier value. After a payment reversal the pointer may only be what the records
 * say: the version of the latest live coverage period or issued (non-void) invoice. A pending scheduled change is NOT part of the pointer:
 * an invoice that carries the scheduled version only because its period starts at or after the effective start is not evidence for it
 * (the scheduled change is applied when a period at or after that start is actually paid, spec §8.6).
 *
 * Consequences, each covered by a scenario test: a reversed period that had consumed the scheduled change leaves the pointer on the
 * new version (its reopened invoice carries it, the customer was never asked for anything else, and the change is neither lost nor
 * applied twice); a voided renewal that only carried a still-pending scheduled change does not move the pointer.
 */
final class PinnedVersionDeriver
{
    /** The version id the pointer should carry, or null when the records say nothing (no periods and no invoices). */
    public function derive(BusinessSubscription $subscription): ?string
    {
        $scheduledId = $subscription->scheduled_plan_version_id;
        $scheduledFrom = $subscription->scheduled_effective_period_start !== null ? CarbonImmutable::instance($subscription->scheduled_effective_period_start) : null;

        $best = null;       // [CarbonImmutable start, string versionId]
        $consider = function (CarbonImmutable $start, string $versionId) use (&$best): void {
            if ($best === null || $start->greaterThan($best[0])) {
                $best = [$start, $versionId];
            }
        };
        foreach (SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->whereNull('voided_at')->get(['starts_at', 'plan_version_id']) as $period) {
            $consider(CarbonImmutable::instance($period->starts_at), (string) $period->plan_version_id);
        }
        foreach (SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', '<>', SubscriptionInvoice::STATUS_VOID)->get(['expected_period_start', 'plan_version_id']) as $invoice) {
            $start = CarbonImmutable::instance($invoice->expected_period_start);
            if ($scheduledId !== null && (string) $invoice->plan_version_id === (string) $scheduledId && $scheduledFrom !== null && $start->greaterThanOrEqualTo($scheduledFrom)) {
                continue;           // carries the pending scheduled version, not the pinned one
            }
            $consider($start, (string) $invoice->plan_version_id);
        }

        return $best[1] ?? null;
    }

    /**
     * Writes the derived version to the pointer when it differs. The caller holds business -> subscription locks. Returns [from, to] when
     * the pointer was corrected, else null.
     *
     * @return array{0: string, 1: string}|null
     */
    public function reconcile(BusinessSubscription $subscription): ?array
    {
        $derived = $this->derive($subscription);
        if ($derived === null || $derived === (string) $subscription->plan_version_id) {
            return null;
        }
        $version = SubscriptionPlanVersion::query()->find($derived);
        if ($version === null) {
            return null;
        }
        SubscriptionLocks::mutate($subscription, ['plan_version_id' => $version->id, 'plan_id' => $version->plan_id]);

        return [(string) $subscription->plan_version_id, (string) $version->id];
    }
}
