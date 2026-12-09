<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;

/**
 * The only coverage reads invoice issuance needs. It is deliberately tiny and reads nothing but the `subscription_periods` rows and the
 * subscription itself, so the invoices stream does not depend on the lifecycle stream's coverage classes (tests may swap this class for a
 * double with `app()->instance(...)`). The definition is the spec's (§8.2): covered_until = the latest of trial_ends_at and the end of
 * the latest non-voided period.
 */
class InvoiceCoverageReader
{
    public function coveredUntil(BusinessSubscription $subscription): ?CarbonImmutable
    {
        $end = SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->whereNull('voided_at')->max('ends_at');
        $candidates = array_filter([
            $end !== null ? CarbonImmutable::parse($end, 'UTC') : null,
            $subscription->trial_ends_at !== null ? CarbonImmutable::instance($subscription->trial_ends_at) : null,
        ]);

        return $candidates === [] ? null : collect($candidates)->max();
    }

    /** Whether any coverage period (voided or not) was ever written for the subscription. */
    public function hasEverBeenCovered(BusinessSubscription $subscription): bool
    {
        return SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->exists();
    }

    /** The plan version of the latest non-voided period: the terms the restaurant last actually paid (or was granted). */
    public function lastCoveredPlanVersionId(BusinessSubscription $subscription): ?string
    {
        return SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->whereNull('voided_at')->orderByDesc('ends_at')->value('plan_version_id');
    }
}
