<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class SubscriptionLifecycleService
{
    public const GRACE_DAYS = 3;

    public function __construct(
        private readonly BillingContractResolver $contracts,
        private readonly SubscriptionAuditService $audit,
    ) {}

    public function evaluate(string $subscriptionId, CarbonInterface $at, ?string $actorId = null): BusinessSubscription
    {
        $at = CarbonImmutable::instance($at);

        return DB::transaction(function () use ($subscriptionId, $at, $actorId): BusinessSubscription {
            $businessId = BusinessSubscription::query()->whereKey($subscriptionId)->value('business_id');
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $subscription = BusinessSubscription::query()->lockForUpdate()->findOrFail($subscriptionId);

            // A historical PPO or contractless subscription row is not a Monthly
            // lifecycle authority. Do not create a cross-model fallback.
            if ($this->contracts->resolveForBusinessAt($business->id, $at)?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION
                && ! ($subscription->cancel_at_period_end && $subscription->current_period_end !== null && $at->greaterThanOrEqualTo($subscription->current_period_end))) {
                return $subscription;
            }

            if (in_array($subscription->status, ['cancelled', 'expired'], true)) {
                return $subscription;
            }

            if ($subscription->cancel_at_period_end && $subscription->current_period_end !== null && $at->greaterThanOrEqualTo($subscription->current_period_end)) {
                $prepaid = SubscriptionInvoice::query()
                    ->where('subscription_id', $subscription->id)
                    ->where('period_start', $subscription->current_period_end)
                    ->where('invoice_status', 'finalized')
                    ->where('collection_status', 'paid')
                    ->where('outstanding_minor', 0)
                    ->where('settled_minor', '>', 0)
                    ->get(['id', 'final_payable_minor']);

                return $this->transition($subscription, 'cancelled', $at, $actorId, 'subscription_cancelled', [
                    'cancelled_at' => $at,
                    'ended_at' => $at,
                    'current_guard' => null,
                ], [
                    'prepaid_renewal_invoice_ids' => $prepaid->pluck('id')->all(),
                    'prepaid_renewal_minor' => (int) $prepaid->sum('final_payable_minor'),
                ]);
            }

            if ($subscription->status === BusinessSubscription::STATUS_AWAITING_PAYMENT) {
                if ($this->initialInvoiceSettled($subscription)) {
                    return $this->transition($subscription, 'active', $at, $actorId, 'subscription_activated');
                }

                $timezone = $subscription->business()->value('timezone') ?: 'UTC';
                $graceEndsAt = CarbonImmutable::instance($subscription->current_period_start)->setTimezone($timezone)->addDays(self::GRACE_DAYS)->utc();

                if ($at->greaterThanOrEqualTo($graceEndsAt)) {
                    return $this->transition($subscription, 'suspended', $at, $actorId, 'subscription_suspended');
                }

                return $subscription;
            }

            if ($subscription->status === 'trialing' && $subscription->trial_ends_at !== null && $at->greaterThanOrEqualTo($subscription->trial_ends_at)) {
                if ($this->initialInvoiceSettled($subscription)) {
                    return $this->transition($subscription, 'active', $at, $actorId, 'subscription_activated');
                }

                return $this->enterGrace($subscription, CarbonImmutable::instance($subscription->trial_ends_at), $at, $actorId);
            }

            if ($subscription->status === 'active' && $subscription->trial_ends_at === null && ! $this->initialInvoiceSettled($subscription)) {
                return $this->enterGrace($subscription, CarbonImmutable::instance($subscription->current_period_start), $at, $actorId);
            }

            if ($subscription->status === 'active' && $subscription->current_period_end !== null && $at->greaterThanOrEqualTo($subscription->current_period_end)) {
                if (! $this->renewalInvoiceSettled($subscription)) {
                    return $this->enterGrace($subscription, CarbonImmutable::instance($subscription->current_period_end), $at, $actorId);
                }
                $this->advancePaidPeriods($subscription, $at, $actorId);
                $subscription->refresh();
                if ($subscription->current_period_end !== null && $at->greaterThanOrEqualTo($subscription->current_period_end)) {
                    return $this->enterGrace($subscription, CarbonImmutable::instance($subscription->current_period_end), $at, $actorId);
                }
            }

            if (in_array($subscription->status, ['grace_period', 'suspended'], true) && $this->requiredBalancesCleared($subscription, $at)) {
                if ($subscription->current_period_end !== null && $at->greaterThanOrEqualTo($subscription->current_period_end)) {
                    $this->advancePaidPeriods($subscription, $at, $actorId);
                    $subscription->refresh();
                    if ($subscription->current_period_end === null || $at->greaterThanOrEqualTo($subscription->current_period_end)) {
                        return $subscription;
                    }
                }

                return $this->transition($subscription, 'active', $at, $actorId, 'subscription_reactivated', ['grace_ends_at' => null]);
            }

            if ($subscription->status === 'grace_period' && $subscription->grace_ends_at !== null && $at->greaterThanOrEqualTo($subscription->grace_ends_at)) {
                return $this->transition($subscription, 'suspended', $at, $actorId, 'subscription_suspended');
            }

            return $subscription;
        }, 3);
    }

    public function requestCancellation(string $subscriptionId, CarbonInterface $at, ?string $actorId = null): BusinessSubscription
    {
        $at = CarbonImmutable::instance($at);

        return DB::transaction(function () use ($subscriptionId, $at, $actorId): BusinessSubscription {
            $subscription = BusinessSubscription::query()->lockForUpdate()->findOrFail($subscriptionId);
            if (! in_array($subscription->status, ['trialing', 'active', 'grace_period', BusinessSubscription::STATUS_AWAITING_PAYMENT], true)) {
                return $subscription;
            }
            if (! $subscription->cancel_at_period_end) {
                $subscription->update(['cancel_at_period_end' => true]);
                $this->audit->record($subscription->business_id, $subscription->id, 'cancellation_scheduled', $actorId, ['cancel_at_period_end' => false], ['cancel_at_period_end' => true], ['at' => $at->toIso8601String()]);
            }

            return $subscription->fresh();
        });
    }

    private function enterGrace(BusinessSubscription $subscription, CarbonImmutable $dueAt, CarbonImmutable $at, ?string $actorId): BusinessSubscription
    {
        $timezone = $subscription->business()->value('timezone') ?: 'UTC';
        $graceEndsAt = $dueAt->setTimezone($timezone)->addDays(self::GRACE_DAYS)->utc();

        return $this->transition($subscription, 'grace_period', $at, $actorId, 'grace_started', ['grace_ends_at' => $graceEndsAt]);
    }

    private function transition(BusinessSubscription $subscription, string $to, CarbonImmutable $at, ?string $actorId, string $event, array $attributes = [], array $metadata = []): BusinessSubscription
    {
        if ($subscription->status === $to) {
            return $subscription;
        }
        $old = ['status' => $subscription->status, 'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String()];
        $subscription->update(['status' => $to] + $attributes);
        $new = ['status' => $to, 'grace_ends_at' => $subscription->fresh()->grace_ends_at?->toIso8601String(), 'at' => $at->toIso8601String()];
        $this->audit->record($subscription->business_id, $subscription->id, $event, $actorId, $old, $new, $metadata ?: null);

        $fresh = $subscription->fresh();
        if ($to === 'suspended') {
            event(new \App\Domain\Billing\Events\MonthlySubscriptionSuspendedEvent($fresh, $event, $at, $actorId));
        }

        return $fresh;
    }

    private function advancePaidPeriods(BusinessSubscription $subscription, CarbonImmutable $at, ?string $actorId): void
    {
        while ($subscription->current_period_end !== null && $at->greaterThanOrEqualTo($subscription->current_period_end)) {
            $renewal = SubscriptionInvoice::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_start', $subscription->current_period_end)
                ->where('invoice_status', 'finalized')
                ->where('collection_status', 'paid')
                ->where('outstanding_minor', 0)
                ->where('settled_minor', '>', 0)
                ->orderBy('period_end')
                ->first();
            if (! $renewal || (int) $renewal->outstanding_minor !== 0) {
                return;
            }
            $oldEnd = CarbonImmutable::instance($subscription->current_period_end);
            $change = SubscriptionPlanChange::query()->where('subscription_id', $subscription->id)->where('pending_guard', 'pending')->lockForUpdate()->first();
            if ($change && (! $change->effective_at->equalTo($oldEnd) || $renewal->plan_version_id !== $change->to_version_id)) {
                throw new \LogicException('PLAN_CHANGE_RECONCILIATION_REQUIRED: Paid renewal and scheduled plan boundary differ.');
            }
            if ($change && (int) $renewal->settled_minor < (int) $renewal->final_payable_minor) {
                throw new \LogicException('PLAN_CHANGE_RECONCILIATION_REQUIRED: Target renewal is not fully settled.');
            }
            $subscription->update(['current_period_start' => $renewal->period_start, 'current_period_end' => $renewal->period_end, 'grace_ends_at' => null]);
            if ($change) {
                $subscription->update(['plan_id' => $change->to_plan_id, 'plan_version_id' => $change->to_version_id]);
                $change->update(['status' => 'applied', 'pending_guard' => null, 'applied_at' => $at]);
                $this->audit->record($subscription->business_id, $subscription->id, 'subscription_plan_change_applied', $actorId, ['plan_version_id' => $change->from_version_id], ['plan_version_id' => $change->to_version_id], ['change_id' => $change->id, 'invoice_id' => $renewal->id, 'effective_at' => $oldEnd->toIso8601String()]);
            }
            $this->audit->record($subscription->business_id, $subscription->id, 'subscription_period_advanced', $actorId, ['current_period_end' => $oldEnd->toIso8601String()], ['current_period_end' => $renewal->period_end->toIso8601String()]);
            $subscription->refresh();
            if ($subscription->current_period_end->greaterThan($at)) {
                return;
            }
        }
    }

    private function requiredBalancesCleared(BusinessSubscription $subscription, CarbonImmutable $at): bool
    {
        if ($subscription->current_period_end === null) {
            return false;
        }

        if ($at->lessThan($subscription->current_period_end)) {
            return $this->initialInvoiceSettled($subscription);
        }

        $coveredUntil = CarbonImmutable::instance($subscription->current_period_end);
        while ($at->greaterThanOrEqualTo($coveredUntil)) {
            $renewal = SubscriptionInvoice::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_start', $coveredUntil)
                ->where('invoice_status', 'finalized')
                ->where('collection_status', 'paid')
                ->where('outstanding_minor', 0)
                ->where('settled_minor', '>', 0)
                ->orderBy('period_end')
                ->first();
            if ($renewal === null || $renewal->period_end->lessThanOrEqualTo($coveredUntil)) {
                return false;
            }
            $coveredUntil = CarbonImmutable::instance($renewal->period_end);
        }

        return true;
    }

    private function isTrialGrace(BusinessSubscription $subscription): bool
    {
        if ($subscription->trial_ends_at === null || $subscription->grace_ends_at === null) {
            return false;
        }

        $timezone = $subscription->business()->value('timezone') ?: 'UTC';
        $trialGraceEndsAt = CarbonImmutable::instance($subscription->trial_ends_at)->setTimezone($timezone)->addDays(self::GRACE_DAYS)->utc();

        return $trialGraceEndsAt->equalTo($subscription->grace_ends_at);
    }

    private function initialInvoiceSettled(BusinessSubscription $subscription): bool
    {
        return SubscriptionInvoice::query()
            ->where('subscription_id', $subscription->id)
            ->where('period_start', $subscription->current_period_start)
            ->where('period_end', $subscription->current_period_end)
            ->where('invoice_status', 'finalized')
            ->where('collection_status', 'paid')
            ->where('outstanding_minor', 0)
            ->where('settled_minor', '>', 0)
            ->exists();
    }

    private function renewalInvoiceSettled(BusinessSubscription $subscription): bool
    {
        return SubscriptionInvoice::query()
            ->where('subscription_id', $subscription->id)
            ->where('period_start', $subscription->current_period_end)
            ->where('invoice_status', 'finalized')
            ->where('collection_status', 'paid')
            ->where('outstanding_minor', 0)
            ->where('settled_minor', '>', 0)
            ->exists();
    }

    public function hasTimelyFullPendingClaim(BusinessSubscription $subscription, CarbonImmutable $at): bool
    {
        $graceEndsAt = $subscription->grace_ends_at;
        if ($graceEndsAt === null || $at->lessThan($graceEndsAt)) {
            return false;
        }
        $outstanding = (int) SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('due_at', '<=', $graceEndsAt)->where('outstanding_minor', '>', 0)->sum('outstanding_minor');
        if ($outstanding <= 0) {
            return false;
        }
        $pending = (int) SubscriptionPayment::query()
            ->where('business_id', $subscription->business_id)
            ->where('currency', $subscription->currency)
            ->where('status', SubscriptionPayment::STATUS_PENDING)
            ->where('submitted_at', '<=', $graceEndsAt)
            ->whereHas('proof')
            ->sum('amount_minor');

        return $pending >= $outstanding;
    }
}
