<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;

/** Authoritative access decision for the isolated Monthly billing domain. */
final class BusinessServiceAccessPolicy
{
    public const CAPABILITY_NEW_MANAGED_ORDER = 'new_managed_order';

    public const CAPABILITY_AI_AUTOMATION = 'ai_automation';

    public function __construct(private readonly BillingContractResolver $contracts, private readonly SubscriptionLifecycleService $lifecycle) {}

    /** @return array{allowed:bool,reason_code:?string,safe_message:?string} */
    public function decide(Business $business, string $capability, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $contract = $this->contracts->resolveForBusinessAt($business->id, $at);

        // Contractless and PPO businesses retain their established behavior. They are
        // never inferred to be Monthly from legacy trial/subscription columns.
        if ($contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        if (! in_array($capability, [self::CAPABILITY_NEW_MANAGED_ORDER, self::CAPABILITY_AI_AUTOMATION], true)) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        $subscription = BusinessSubscription::query()
            ->where('business_id', $business->id)
            ->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)
            ->orderByDesc('created_at')
            ->first();

        if ($subscription && $this->hasCurrentMonthlyAccess($subscription, $at)) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        return [
            'allowed' => false,
            'reason_code' => self::reasonFor($subscription?->status),
            'safe_message' => MonthlySubscriptionAccessDeniedException::SAFE_MESSAGE,
        ];
    }

    public function assertAllowed(Business $business, string $capability, ?CarbonImmutable $at = null): void
    {
        $decision = $this->decide($business, $capability, $at);
        if (! $decision['allowed']) {
            throw new MonthlySubscriptionAccessDeniedException($decision['reason_code'].': '.$decision['safe_message']);
        }
    }

    public function usesMonthlyLifecycle(Business $business, ?CarbonImmutable $at = null): bool
    {
        return $this->contracts->resolveForBusinessAt($business->id, $at ?? CarbonImmutable::now())?->billing_model
            === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION;
    }

    private static function reasonFor(?string $status): string
    {
        return $status === 'suspended' ? 'MONTHLY_PAYMENT_REQUIRED' : 'MONTHLY_SUBSCRIPTION_REQUIRED';
    }

    private function hasCurrentMonthlyAccess(BusinessSubscription $subscription, CarbonImmutable $at): bool
    {
        if ($subscription->cancel_at_period_end
            && $subscription->current_period_end !== null
            && $at->greaterThanOrEqualTo($subscription->current_period_end)) {
            return false;
        }

        if ($subscription->status === 'suspended') {
            return false;
        }

        if ($subscription->status === 'grace_period') {
            if ($subscription->grace_ends_at === null) {
                return false;
            }
            if ($at->lessThan($subscription->grace_ends_at)) {
                return true;
            }

            return $this->lifecycle->hasTimelyFullPendingClaim($subscription, $at);
        }

        if ($subscription->status === 'trialing') {
            if ($subscription->trial_ends_at === null || $at->lessThan($subscription->trial_ends_at)) {
                return true;
            }
            $initial = $this->initialInvoice($subscription);
            if ($initial && (int) $initial->outstanding_minor === 0 && $subscription->current_period_end !== null && $at->lessThan($subscription->current_period_end)) {
                return true;
            }

            if (! $initial || (int) $initial->outstanding_minor > 0) {
                return $this->accessThroughGrace($subscription, CarbonImmutable::instance($subscription->trial_ends_at), $at);
            }

            return $this->accessAfterCurrentPeriod($subscription, $at);
        }

        if ($subscription->status !== 'active' || $subscription->current_period_end === null || $at->lessThan($subscription->current_period_end)) {
            return $subscription->status === 'active';
        }

        return $this->accessAfterCurrentPeriod($subscription, $at);
    }

    private function accessAfterCurrentPeriod(BusinessSubscription $subscription, CarbonImmutable $at): bool
    {
        $renewal = $this->renewalInvoice($subscription);
        if ($renewal && (int) $renewal->outstanding_minor === 0 && $at->lessThan($renewal->period_end)) {
            return true;
        }

        $boundary = $renewal && (int) $renewal->outstanding_minor === 0
            ? CarbonImmutable::instance($renewal->period_end)
            : CarbonImmutable::instance($subscription->current_period_end);

        return $this->accessThroughGrace($subscription, $boundary, $at);
    }

    private function accessThroughGrace(BusinessSubscription $subscription, CarbonImmutable $dueAt, CarbonImmutable $at): bool
    {
        $graceEndsAt = $dueAt->setTimezone($subscription->business()->value('timezone') ?: 'UTC')->addDays(SubscriptionLifecycleService::GRACE_DAYS)->utc();
        if ($at->lessThan($graceEndsAt)) {
            return true;
        }

        $snapshot = $subscription->replicate();
        $snapshot->grace_ends_at = $graceEndsAt;

        return $this->lifecycle->hasTimelyFullPendingClaim($snapshot, $at);
    }

    private function initialInvoice(BusinessSubscription $subscription): ?SubscriptionInvoice
    {
        return SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('period_start', $subscription->current_period_start)->first();
    }

    private function renewalInvoice(BusinessSubscription $subscription): ?SubscriptionInvoice
    {
        return SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('period_start', $subscription->current_period_end)->first();
    }
}
