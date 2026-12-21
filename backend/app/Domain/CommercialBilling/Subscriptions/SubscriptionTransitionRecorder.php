<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionStatusTransition;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Writes `subscription_status_transitions`: the record of a derived state change, once. The state itself is never read from here; this
 * only remembers what was observed, numbers it per restaurant ((business_id, sequence) is unique) and raises the lifecycle events
 * after commit. Call it inside the transaction that holds the subscription row lock.
 */
class SubscriptionTransitionRecorder
{
    public function __construct(private readonly SubscriptionStatusReader $reader) {}

    public function record(BusinessSubscription $subscription, CarbonImmutable $at, string $cause): ?SubscriptionStatusTransition
    {
        $status = $this->reader->statusOf($subscription, $at);
        $last = SubscriptionStatusTransition::query()->where('business_id', $subscription->business_id)->orderByDesc('sequence')->first();
        if ($last !== null && $last->to_state === $status->state && $last->subscription_id === $subscription->id) {
            return null;
        }
        $from = $last !== null && $last->subscription_id === $subscription->id ? $last->to_state : null;
        try {
            $transition = DB::transaction(fn () => SubscriptionStatusTransition::query()->create([
                'business_id' => $subscription->business_id, 'subscription_id' => $subscription->id,
                'sequence' => ($last?->sequence ?? 0) + 1, 'from_state' => $from, 'to_state' => $status->state,
                'cause' => $cause, 'at' => ($status->since ?? $at),
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;                                   // another runner recorded this change first
        }

        if ($status->state === SubscriptionState::CANCELLED && $subscription->current_guard !== null) {
            $subscription->forceFill(['current_guard' => null])->save();    // a cancelled subscription is closed: a new one may start later
        }
        // A subscription that has never been covered (assigned without a trial, awaiting its first payment) has no period to "end" and
        // nothing to "reactivate": its start and its first activation are not grace/reactivation events.
        $everCovered = SubscriptionStatusTransition::query()->where('subscription_id', $subscription->id)->where('sequence', '<', $transition->sequence)
            ->whereIn('to_state', [SubscriptionState::TRIALING, SubscriptionState::ACTIVE])->exists();
        $kind = $everCovered || $cause !== 'subscription_started' ? $this->eventKind($from, $status->state, $everCovered) : null;
        if ($kind === SubscriptionLifecycleEvent::CANCELLED && $cause === 'billing_model_transition') {
            // QA-BILL-2: a subscription closed by a switch to PAYG was not "cancelled" by the customer; the switch raises its own notice.
            $kind = null;
        }
        if ($kind !== null) {
            $key = "{$kind}:{$subscription->id}:{$transition->sequence}";
            $facts = ['from_state' => $from, 'to_state' => $status->state, 'sequence' => $transition->sequence, 'cause' => $cause, 'grace_ends_at' => $status->graceEndsAt?->toIso8601String()];
            DB::afterCommit(fn () => event(new SubscriptionLifecycleEvent($kind, (string) $subscription->business_id, (string) $subscription->id, (string) $transition->id, $key, $at, $facts)));
        }

        return $transition;
    }

    private function eventKind(?string $from, string $to, bool $everCovered): ?string
    {
        return match (true) {
            $to === SubscriptionState::GRACE => SubscriptionLifecycleEvent::GRACE_STARTED,
            $to === SubscriptionState::EXPIRED => SubscriptionLifecycleEvent::EXPIRED,
            $to === SubscriptionState::CANCELLED => SubscriptionLifecycleEvent::CANCELLED,
            $to === SubscriptionState::ACTIVE && $everCovered && in_array($from, [SubscriptionState::GRACE, SubscriptionState::EXPIRED], true) => SubscriptionLifecycleEvent::REACTIVATED,
            default => null,
        };
    }
}
