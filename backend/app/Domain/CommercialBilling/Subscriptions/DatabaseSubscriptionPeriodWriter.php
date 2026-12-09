<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Domain\CommercialBilling\CommercialAuditService;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The real SubscriptionPeriodWriter (spec §8.3). Called by the payment service inside its verification and reversal transactions; it
 * re-takes the business and subscription locks (business -> subscription; a lock already held by the caller's transaction is re-entered)
 * and then re-validates under them. Idempotent per payment in both directions.
 */
class DatabaseSubscriptionPeriodWriter implements SubscriptionPeriodWriter
{
    public function __construct(
        private readonly SubscriptionPeriodAppender $appender,
        private readonly SubscriptionStatusReader $reader,
        private readonly SubscriptionTransitionRecorder $recorder,
        private readonly CommercialAuditService $audit,
    ) {}

    public function activateForPayment(SubscriptionPayment $payment, CarbonImmutable $verifiedAt): SubscriptionPeriod
    {
        return DB::transaction(function () use ($payment, $verifiedAt): SubscriptionPeriod {
            $existing = SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            $subscriptionId = SubscriptionInvoice::query()->whereKey($payment->subscription_invoice_id)->value('subscription_id');
            if ($subscriptionId === null) {
                throw new SubscriptionException('SUBSCRIPTION_NOT_FOUND', 'The payment does not belong to a subscription invoice.', 404);
            }
            [, $subscription] = SubscriptionLocks::lock((string) $subscriptionId);
            $existing = SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->first();   // re-read under the locks
            if ($existing !== null) {
                return $existing;
            }
            $before = $this->reader->statusOf($subscription, $verifiedAt);
            [$period, $subscription] = $this->appender->append(
                $subscription, $verifiedAt, (string) $payment->accepted_plan_version_id, SubscriptionPeriod::SOURCE_PAYMENT, (string) $payment->id, null, null,
            );
            $this->audit->record((string) $subscription->business_id, 'subscription.period_activated', $period, 'system', null, null, (string) $payment->id, null, [
                'subscription_id' => $subscription->id, 'starts_at' => $period->starts_at->toIso8601String(), 'ends_at' => $period->ends_at->toIso8601String(), 'state_before' => $before->state,
            ]);
            $this->recorder->record($subscription, $verifiedAt, 'payment_verified');

            return $period;
        });
    }

    public function voidForPayment(SubscriptionPayment $payment, string $reason, string $actorId, CarbonImmutable $at): ?SubscriptionPeriod
    {
        return DB::transaction(function () use ($payment, $reason, $actorId, $at): ?SubscriptionPeriod {
            $period = SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->first();
            if ($period === null) {
                return null;
            }
            [, $subscription] = SubscriptionLocks::lock((string) $period->subscription_id);
            $period = SubscriptionPeriod::query()->whereKey($period->id)->firstOrFail();   // re-read under the locks
            if ($period->voided_at !== null) {
                return $period;
            }
            $period->forceFill(['voided_at' => $at, 'voided_by_id' => $actorId, 'void_reason' => $reason])->save();

            // A cancellation at period end cannot outlive the coverage that is left: re-derive its effective instant from the remaining periods.
            $attributes = [];
            if ($subscription->cancel_at_period_end && $subscription->cancelled_at !== null) {
                $covered = $this->appender->coveredUntil($subscription);
                $cap = max($at->getTimestamp(), $covered?->getTimestamp() ?? 0);
                if (CarbonImmutable::instance($subscription->cancelled_at)->getTimestamp() > $cap) {
                    $attributes['cancelled_at'] = CarbonImmutable::createFromTimestampUTC($cap);
                }
            }
            $subscription = SubscriptionLocks::mutate($subscription, $attributes);
            $this->audit->record((string) $subscription->business_id, 'subscription.period_voided', $period, 'user', $actorId, $reason, (string) $payment->id, null, [
                'subscription_id' => $subscription->id, 'starts_at' => $period->starts_at->toIso8601String(), 'ends_at' => $period->ends_at->toIso8601String(),
            ]);
            $this->recorder->record($subscription, $at, 'payment_reversed');

            return $period->fresh();
        });
    }
}
