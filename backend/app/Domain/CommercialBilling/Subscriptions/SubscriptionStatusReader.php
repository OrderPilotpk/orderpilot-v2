<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Read side: finds a restaurant's subscription and derives its state now (or at any instant) from live coverage periods. Writes nothing. */
class SubscriptionStatusReader
{
    public function graceHours(): ?int
    {
        $hours = config('commercial_billing.subscription.grace_hours');

        return is_numeric($hours) && (int) $hours > 0 ? (int) $hours : null;      // grace only when configured
    }

    /** The current subscription, else the most recently started one (a closed subscription still explains why access is inactive). */
    public function subscriptionFor(Business|string $business): ?BusinessSubscription
    {
        $id = $business instanceof Business ? (string) $business->id : $business;

        return \App\Domain\CommercialBilling\Entitlements\EntitlementSnapshot::remember('subscription:'.$id, function () use ($id) {
            $base = BusinessSubscription::query()->where('business_id', $id);

            return (clone $base)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->first()
                ?? $base->orderByDesc('started_at')->orderByDesc('created_at')->first();
        });
    }

    public function statusOf(BusinessSubscription $subscription, ?CarbonInterface $at = null): SubscriptionStatus
    {
        return SubscriptionCoverage::stateAt($subscription, $at ?? CarbonImmutable::now(), $this->periodsOf($subscription), $this->graceHours());
    }

    public function statusFor(Business|string $business, ?CarbonInterface $at = null): ?SubscriptionStatus
    {
        $subscription = $this->subscriptionFor($business);

        return $subscription ? $this->statusOf($subscription, $at) : null;
    }

    /** @return \Illuminate\Support\Collection<int, SubscriptionPeriod> live periods, oldest first */
    public function periodsOf(BusinessSubscription $subscription): \Illuminate\Support\Collection
    {
        return \App\Domain\CommercialBilling\Entitlements\EntitlementSnapshot::remember('periods:'.$subscription->id,
            fn () => SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->whereNull('voided_at')->orderBy('starts_at')->get());
    }
}
