<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\ReferenceClaimLock;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Transitions\PendingTransitionGuard;
use App\Domain\CommercialBilling\Transitions\TransitionException;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\ActivationBlocker;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionReconciliationService;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Subscription lifecycle commands (spec §8): start, cancellation (at period end, or exceptionally at once), complimentary periods and the
 * scheduled plan change. Every command runs in one transaction that takes business -> subscription locks, re-reads under them, checks
 * the caller's lock_version when one is given, writes with an optimistic version bump, audits, and raises its events after commit.
 *
 * No endpoint creates a subscription or makes a restaurant monthly (Phase 4). The rollout gate (`servicing_enabled`) is enforced at the
 * jobs and the HTTP mutations that call these commands, not here, so a rollback or a payment already verified is never stranded.
 */
class SubscriptionService
{
    public function __construct(
        private readonly SubscriptionPeriodAppender $appender,
        private readonly SubscriptionTransitionRecorder $recorder,
        private readonly SubscriptionStatusReader $reader,
        private readonly CommercialAuditService $audit,
        private readonly BillingModeService $modes,
        private readonly SubscriptionInvoiceService $invoices,
        private readonly SubscriptionReconciliationService $exceptions,
        private readonly ReferenceClaimLock $referenceLocks,
    ) {}

    /** Starts the restaurant's subscription on a published plan version. Grace is granted once per restaurant (A-2). */
    public function start(Business $business, SubscriptionPlanVersion $version, ?CarbonImmutable $now = null, ?string $actorId = null): BusinessSubscription
    {
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($business, $version, $now, $actorId): BusinessSubscription {
            $business = SubscriptionLocks::lockBusiness((string) $business->id);
            if (! $this->modes->isMonthly((string) $business->id)) {
                throw new SubscriptionException('SUBSCRIPTION_NOT_MONTHLY', 'Only a restaurant on the monthly model can have a subscription.', 409);
            }
            if (BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->exists()) {
                throw new SubscriptionException('SUBSCRIPTION_ALREADY_CURRENT', 'The restaurant already has a current subscription.', 409);
            }
            $version = SubscriptionPlanVersion::query()->findOrFail($version->id);
            if ($version->status !== SubscriptionPlanVersion::STATUS_PUBLISHED) {
                throw new SubscriptionException('PLAN_VERSION_NOT_PUBLISHED', 'A subscription can only start on a published plan version.', 422);
            }
            $timezone = $this->validTimezone((string) ($business->timezone ?: 'Asia/Karachi'));
            $trialEnds = $business->trial_ends_at ? CarbonImmutable::instance($business->trial_ends_at) : null;
            // The anchor is the instant the first coverage begins: the end of a running trial, otherwise the start itself.
            $anchor = CalendarBillingAnchor::anchorOf($trialEnds !== null && $trialEnds->greaterThan($now) ? $trialEnds : $now, $timezone);
            $repeat = BusinessSubscription::query()->where('business_id', $business->id)->exists();

            $subscription = BusinessSubscription::query()->create([
                'business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'started_at' => $now, 'trial_ends_at' => $trialEnds,
                'anchor_day' => $anchor['day'], 'anchor_time' => $anchor['time'], 'grace_allowed' => ! $repeat, 'timezone' => $timezone,
                'cancel_at_period_end' => false, 'current_guard' => BusinessSubscription::GUARD_CURRENT, 'lock_version' => 0,
            ]);
            $this->audit->record((string) $business->id, 'subscription.started', $subscription, $actorId ? 'user' : 'system', $actorId, null, null, null, [
                'plan_version_id' => $version->id, 'grace_allowed' => ! $repeat, 'started_at' => $now->toIso8601String(), 'anchor_day' => $anchor['day'],
            ]);
            $this->recorder->record($subscription, $now, 'subscription_started');

            return $subscription->fresh();
        });
    }

    /** Cancels at the end of everything covered. Deliberate: no grace afterwards (A-3). Idempotent. */
    public function cancelAtPeriodEnd(string $subscriptionId, string $reason, string $actorId, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null): BusinessSubscription
    {
        $now ??= CarbonImmutable::now();
        $this->requireReason($reason);

        return DB::transaction(function () use ($subscriptionId, $reason, $actorId, $expectedLockVersion, $now): BusinessSubscription {
            [, $subscription] = $this->lockForCancellation($subscriptionId);
            SubscriptionLocks::assertVersion($subscription, $expectedLockVersion);
            if ($subscription->cancel_at_period_end || $subscription->cancelled_at !== null) {
                return $subscription;                                                   // already cancelling or cancelled
            }
            $this->assertNoPendingTransition((string) $subscription->business_id, 'a cancellation change');
            $covered = $this->appender->coveredUntil($subscription);
            $effective = $covered !== null && $covered->greaterThan($now) ? $covered : $now;       // nothing left to wait for: effective at once
            $attributes = ['cancel_at_period_end' => true, 'cancelled_at' => $effective, 'cancel_reason' => mb_substr($reason, 0, 500)];
            $droppedPlanChange = $this->clearScheduledChange($subscription, $attributes);
            $updated = SubscriptionLocks::mutate($subscription, $attributes);
            $this->audit->record((string) $updated->business_id, 'subscription.cancel_at_period_end', $updated, 'user', $actorId, $reason, null, null, [
                'effective_at' => $effective->toIso8601String(), 'scheduled_change_dropped' => $droppedPlanChange,
            ]);
            if ($droppedPlanChange) {
                $this->raise(SubscriptionLifecycleEvent::PLAN_CHANGE_CANCELLED, $updated, "plan-change-cancelled:{$updated->id}:{$updated->lock_version}", $now, ['reason' => 'subscription_cancelled']);
            }
            $this->recorder->record($updated, $now, 'cancel_at_period_end');
            $this->settleMoneyOnCancellation($updated, $reason, $actorId, $now);

            return $updated;
        });
    }

    /** Exceptional immediate cancellation: coverage ends now. No refund and no other money movement happens here. */
    public function cancelImmediately(string $subscriptionId, string $reason, string $actorId, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null): BusinessSubscription
    {
        $now ??= CarbonImmutable::now();
        $this->requireReason($reason);

        return DB::transaction(function () use ($subscriptionId, $reason, $actorId, $expectedLockVersion, $now): BusinessSubscription {
            [, $subscription] = $this->lockForCancellation($subscriptionId);
            SubscriptionLocks::assertVersion($subscription, $expectedLockVersion);
            if ($subscription->cancelled_at !== null && CarbonImmutable::instance($subscription->cancelled_at)->lessThanOrEqualTo($now)) {
                return $subscription;                                                   // already ended
            }
            $this->assertNoPendingTransition((string) $subscription->business_id, 'an immediate cancellation');
            $attributes = ['cancel_at_period_end' => false, 'cancelled_at' => $now, 'cancel_reason' => mb_substr($reason, 0, 500)];
            $droppedPlanChange = $this->clearScheduledChange($subscription, $attributes);
            $updated = SubscriptionLocks::mutate($subscription, $attributes);
            $this->audit->record((string) $updated->business_id, 'subscription.cancelled_immediately', $updated, 'user', $actorId, $reason, null, null, [
                'effective_at' => $now->toIso8601String(), 'money_movement' => 'none', 'scheduled_change_dropped' => $droppedPlanChange,
            ]);
            if ($droppedPlanChange) {
                $this->raise(SubscriptionLifecycleEvent::PLAN_CHANGE_CANCELLED, $updated, "plan-change-cancelled:{$updated->id}:{$updated->lock_version}", $now, ['reason' => 'subscription_cancelled']);
            }
            $this->recorder->record($updated, $now, 'cancelled_immediately');
            $this->settleMoneyOnCancellation($updated, $reason, $actorId, $now);

            return $updated;
        });
    }

    /**
     * Withdraws a cancellation that is still pending (spec A-3). Allowed only while `cancel_at_period_end` is set and the cancellation has not
     * taken effect: after the effective instant the subscription is closed and a deliberate cancellation is never resurrected (a new
     * subscription is the answer). An immediate cancellation is final the same way. It restores only what the cancellation took (the three
     * cancellation columns); a scheduled plan change the cancellation dropped is NOT restored: it must be scheduled again, with its notice.
     * Idempotent: a subscription that is not cancelling is returned unchanged.
     */
    public function uncancel(string $subscriptionId, string $reason, string $actorId, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null): BusinessSubscription
    {
        $now ??= CarbonImmutable::now();
        $this->requireReason($reason);

        return DB::transaction(function () use ($subscriptionId, $reason, $actorId, $expectedLockVersion, $now): BusinessSubscription {
            [, $subscription] = SubscriptionLocks::lock($subscriptionId);
            SubscriptionLocks::assertVersion($subscription, $expectedLockVersion);
            $effective = $subscription->cancelled_at ? CarbonImmutable::instance($subscription->cancelled_at) : null;
            if ($subscription->current_guard !== BusinessSubscription::GUARD_CURRENT || ($effective !== null && $effective->lessThanOrEqualTo($now))) {
                throw new SubscriptionException('SUBSCRIPTION_CLOSED', 'The cancellation already took effect and the subscription is closed. A closed subscription is not resurrected: start a new subscription instead.', 409);
            }
            if (! $subscription->cancel_at_period_end) {
                if ($effective !== null) {
                    throw new SubscriptionException('CANCELLATION_NOT_WITHDRAWABLE', 'Only a cancellation at period end can be withdrawn.', 409);
                }

                return $subscription;                                                   // not cancelling: nothing to withdraw
            }
            $updated = SubscriptionLocks::mutate($subscription, ['cancel_at_period_end' => false, 'cancelled_at' => null, 'cancel_reason' => null]);
            $this->audit->record((string) $updated->business_id, 'subscription.cancellation_withdrawn', $updated, 'user', $actorId, $reason, null, [
                'cancel_at_period_end' => true, 'effective_at' => $effective?->toIso8601String(), 'cancel_reason' => $subscription->cancel_reason,
            ], ['cancel_at_period_end' => false, 'scheduled_plan_change_restored' => false]);
            $this->recorder->record($updated, $now, 'cancellation_withdrawn');

            return $updated;
        });
    }

    /**
     * The cancellation lock chain: business -> reference advisory locks of every pending payment of the subscription -> subscription. The
     * payment paths take the reference lock between the business and the subscription row (spec section 17), so a cancellation that may have to
     * move pending payments to exceptions must take those locks first, in key order. The pending set is stable here: submit, verify and
     * reject all need the business lock this transaction already holds.
     *
     * @return array{0: Business, 1: BusinessSubscription}
     */
    private function lockForCancellation(string $subscriptionId): array
    {
        $businessId = BusinessSubscription::query()->whereKey($subscriptionId)->value('business_id');
        if ($businessId === null) {
            throw new SubscriptionException('SUBSCRIPTION_NOT_FOUND', 'The subscription does not exist.', 404);
        }
        SubscriptionLocks::lockBusiness((string) $businessId);
        $pending = SubscriptionPayment::query()->whereIn('subscription_invoice_id', SubscriptionInvoice::query()->where('subscription_id', $subscriptionId)->select('id'))
            ->where('status', SubscriptionPayment::PENDING)->get(['payment_method', 'external_reference', 'reference_key'])->sortBy('reference_key');
        foreach ($pending as $payment) {
            $this->referenceLocks->acquire((string) $payment->payment_method, (string) $payment->external_reference);
        }

        return SubscriptionLocks::lock($subscriptionId);
    }

    /**
     * A cancelled subscription cannot be activated by money, so nothing may keep waiting for it (docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md R7):
     *  - an open invoice with no payment is voided by the system (it is no longer an obligation anyone can settle);
     *  - when the cancellation is already in effect (immediate), every PENDING payment becomes an audited `payment_not_activatable`
     *    exception that keeps its amount and its bank reference. A cancellation at period end leaves a pending payment alone: until the
     *    end it still extends coverage (SubscriptionPeriodAppender).
     * Runs inside the caller's transaction after business -> reference -> subscription; invoices, then payments, in id order.
     */
    private function settleMoneyOnCancellation(BusinessSubscription $subscription, string $reason, string $actorId, CarbonImmutable $now): void
    {
        SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', SubscriptionInvoice::STATUS_OPEN)->orderBy('id')->lockForUpdate()->get();   // invoices before payments
        if (ActivationBlocker::reason($subscription, $now) !== null) {
            $payments = SubscriptionPayment::query()->whereIn('subscription_invoice_id', SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->select('id'))
                ->where('status', SubscriptionPayment::PENDING)->orderBy('id')->lockForUpdate()->get();
            foreach ($payments as $payment) {
                $this->exceptions->openForUnactivatablePayment($payment, ActivationBlocker::REASON_CANCELLED, $actorId, $actorId, $now);
            }
        }
        $this->invoices->voidOpenInvoicesForCancellation($subscription, 'Subscription cancelled: '.mb_substr($reason, 0, 400), $actorId, $now);
    }

    /** An audited free period: source complimentary, starting at max(now, covered_until), `months` calendar months long. */
    public function grantComplimentary(string $subscriptionId, int $months, string $reason, string $actorId, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null): SubscriptionPeriod
    {
        $now ??= CarbonImmutable::now();
        $this->requireReason($reason);
        if ($months < 1 || $months > 12) {
            throw new SubscriptionException('COMPLIMENTARY_MONTHS_INVALID', 'A complimentary period is 1 to 12 months.', 422);
        }

        return DB::transaction(function () use ($subscriptionId, $months, $reason, $actorId, $expectedLockVersion, $now): SubscriptionPeriod {
            [, $subscription] = SubscriptionLocks::lock($subscriptionId);
            SubscriptionLocks::assertVersion($subscription, $expectedLockVersion);
            $this->assertNoPendingTransition((string) $subscription->business_id, 'a complimentary period');
            [$period, $updated] = $this->appender->append($subscription, $now, (string) $subscription->plan_version_id, SubscriptionPeriod::SOURCE_COMPLIMENTARY, null, mb_substr($reason, 0, 500), $actorId, $months);
            $this->audit->record((string) $updated->business_id, 'subscription.complimentary_period_granted', $period, 'user', $actorId, $reason, null, null, [
                'subscription_id' => $updated->id, 'starts_at' => $period->starts_at->toIso8601String(), 'ends_at' => $period->ends_at->toIso8601String(), 'months' => $months,
            ]);
            $this->recorder->record($updated, $now, 'complimentary_period');

            return $period;
        });
    }

    /**
     * Schedules a plan version for a later renewal (D-7). The effective start must be at least the notice period away (30 days, or now when
     * the customer's written consent is recorded, A-4), later than the start of any issued invoice and of any existing period, so an issued
     * invoice or a paid period is never replaced.
     */
    public function schedulePlanChange(string $subscriptionId, string $versionId, CarbonImmutable $effectiveStart, string $reason, string $actorId, ?string $consentReference = null, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null): BusinessSubscription
    {
        $now ??= CarbonImmutable::now();
        $this->requireReason($reason);

        return DB::transaction(function () use ($subscriptionId, $versionId, $effectiveStart, $reason, $actorId, $consentReference, $expectedLockVersion, $now): BusinessSubscription {
            [, $subscription] = SubscriptionLocks::lock($subscriptionId);
            SubscriptionLocks::assertVersion($subscription, $expectedLockVersion);
            $this->assertNoPendingTransition((string) $subscription->business_id, 'a plan assignment');
            if ($subscription->cancel_at_period_end || $subscription->cancelled_at !== null) {
                throw new SubscriptionException('SUBSCRIPTION_CANCELLING', 'A cancelled or cancelling subscription cannot be moved to another plan.', 409);
            }
            if ($subscription->scheduled_plan_version_id !== null) {
                throw new SubscriptionException('PLAN_CHANGE_ALREADY_SCHEDULED', 'A plan change is already scheduled. Cancel it first.', 409);
            }
            $version = SubscriptionPlanVersion::query()->find($versionId);
            if ($version === null || $version->status !== SubscriptionPlanVersion::STATUS_PUBLISHED
                || SubscriptionPlan::query()->whereKey($version->plan_id)->value('status') === SubscriptionPlan::STATUS_ARCHIVED) {
                throw new SubscriptionException('PLAN_VERSION_NOT_AVAILABLE', 'The target plan version is not published, or its plan is archived.', 422);
            }
            if ($version->id === $subscription->plan_version_id) {
                throw new SubscriptionException('PLAN_CHANGE_SAME_VERSION', 'The subscription is already on this plan version.', 422);
            }
            $consented = $consentReference !== null && trim($consentReference) !== '';
            $earliest = $consented ? $now : $now->addDays((int) config('commercial_billing.subscription.plan_change_notice_days', 30));
            if ($effectiveStart->lessThan($earliest)) {
                throw new SubscriptionException('PLAN_CHANGE_NOTICE_TOO_SHORT', 'The change must take effect at least '.(int) config('commercial_billing.subscription.plan_change_notice_days', 30).' days after the notice, unless the customer\'s consent is recorded.', 422, ['earliest' => $earliest->toIso8601String()]);
            }
            $issued = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', '<>', 'void')->max('expected_period_start');
            $latestPeriod = SubscriptionPeriod::query()->where('subscription_id', $subscription->id)->whereNull('voided_at')->max('starts_at');
            $floor = collect([$issued, $latestPeriod])->filter()->map(fn ($v) => CarbonImmutable::parse($v, 'UTC'))->max();
            if ($floor !== null && $effectiveStart->lessThanOrEqualTo($floor)) {
                throw new SubscriptionException('PLAN_CHANGE_TOO_EARLY', 'The change must take effect after the start of every invoice already issued and every period already paid.', 422, ['after' => $floor->toIso8601String()]);
            }
            $updated = SubscriptionLocks::mutate($subscription, ['scheduled_plan_version_id' => $version->id, 'scheduled_effective_period_start' => $effectiveStart, 'scheduled_notice_at' => $now]);
            $this->audit->record((string) $updated->business_id, 'subscription.plan_change_scheduled', $updated, 'user', $actorId, $reason, $consented ? $consentReference : null, [
                'plan_version_id' => $subscription->plan_version_id,
            ], ['scheduled_plan_version_id' => $version->id, 'effective_period_start' => $effectiveStart->toIso8601String(), 'customer_consent_recorded' => $consented]);
            $this->raise(SubscriptionLifecycleEvent::PLAN_CHANGE_SCHEDULED, $updated, "plan-change-scheduled:{$updated->id}:{$updated->lock_version}", $now, [
                'from_version_id' => $subscription->plan_version_id, 'to_version_id' => $version->id, 'effective_period_start' => $effectiveStart->toIso8601String(),
            ]);

            return $updated;
        });
    }

    /** Cancels a scheduled change while no issued invoice carries it yet. Audited. */
    public function cancelScheduledPlanChange(string $subscriptionId, string $reason, string $actorId, ?int $expectedLockVersion = null, ?CarbonImmutable $now = null): BusinessSubscription
    {
        $now ??= CarbonImmutable::now();
        $this->requireReason($reason);

        return DB::transaction(function () use ($subscriptionId, $reason, $actorId, $expectedLockVersion, $now): BusinessSubscription {
            [, $subscription] = SubscriptionLocks::lock($subscriptionId);
            SubscriptionLocks::assertVersion($subscription, $expectedLockVersion);
            if ($subscription->scheduled_plan_version_id === null) {
                throw new SubscriptionException('PLAN_CHANGE_NOT_SCHEDULED', 'No plan change is scheduled.', 409);
            }
            $effective = CarbonImmutable::instance($subscription->scheduled_effective_period_start);
            $applied = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', '<>', 'void')->where('expected_period_start', '>=', $effective)->exists();
            if ($applied) {
                throw new SubscriptionException('PLAN_CHANGE_ALREADY_APPLIED', 'An invoice for the new plan version was already issued; the change can no longer be cancelled.', 409);
            }
            $attributes = [];
            $this->clearScheduledChange($subscription, $attributes);
            $updated = SubscriptionLocks::mutate($subscription, $attributes);
            $this->audit->record((string) $updated->business_id, 'subscription.plan_change_cancelled', $updated, 'user', $actorId, $reason, null, [
                'scheduled_plan_version_id' => $subscription->scheduled_plan_version_id, 'effective_period_start' => $effective->toIso8601String(),
            ], null);
            $this->raise(SubscriptionLifecycleEvent::PLAN_CHANGE_CANCELLED, $updated, "plan-change-cancelled:{$updated->id}:{$updated->lock_version}", $now, ['reason' => 'cancelled_by_admin']);

            return $updated;
        });
    }

    /** The version a period starting at `$periodStart` must be invoiced on: the scheduled version once its effective start has been reached. */
    public function versionForPeriodStart(BusinessSubscription $subscription, \Carbon\CarbonInterface $periodStart): string
    {
        if ($subscription->scheduled_plan_version_id !== null && $subscription->scheduled_effective_period_start !== null
            && CarbonImmutable::instance($periodStart)->greaterThanOrEqualTo(CarbonImmutable::instance($subscription->scheduled_effective_period_start))) {
            return (string) $subscription->scheduled_plan_version_id;
        }

        return (string) $subscription->plan_version_id;
    }

    /** @param array<string, mixed> $attributes receives the column resets; returns whether a change was actually dropped */
    private function clearScheduledChange(BusinessSubscription $subscription, array &$attributes): bool
    {
        $attributes += ['scheduled_plan_version_id' => null, 'scheduled_effective_period_start' => null, 'scheduled_notice_at' => null];

        return $subscription->scheduled_plan_version_id !== null;
    }

    /** @param array<string, mixed> $facts */
    private function raise(string $kind, BusinessSubscription $subscription, string $dedupeKey, CarbonImmutable $at, array $facts): void
    {
        $businessId = (string) $subscription->business_id;
        $id = (string) $subscription->id;
        DB::afterCommit(fn () => event(new SubscriptionLifecycleEvent($kind, $businessId, $id, $id, $dedupeKey, $at, $facts)));
    }

    /** MT-5: a pending billing-model transition freezes the subscription's future (the caller holds the business lock). */
    private function assertNoPendingTransition(string $businessId, string $doing): void
    {
        try {
            PendingTransitionGuard::assertNone($businessId, $doing);
        } catch (TransitionException $e) {
            throw new SubscriptionException($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
    }

    private function requireReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new SubscriptionException('REASON_REQUIRED', 'A reason is required.', 422);
        }
    }

    private function validTimezone(string $timezone): string
    {
        return in_array($timezone, \DateTimeZone::listIdentifiers(), true) ? $timezone : 'Asia/Karachi';
    }
}
