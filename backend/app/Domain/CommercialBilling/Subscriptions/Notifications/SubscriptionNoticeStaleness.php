<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Domain\CommercialBilling\BillingModeService;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessCommercialModelTransition;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Re-checks, against the CURRENT rows, that the fact behind a notice is still true. Read only. Returns null while the notice still
 * applies, otherwise a short reason code. A notice that is stale is suppressed, never delivered late. Every check is tenant-scoped:
 * an entity that belongs to another business is `tenant_mismatch`.
 *
 * Coverage facts (grace / expired / reactivated) are derived here from the non-voided periods and the clock, the same way the
 * lifecycle derives them (half-open [starts_at, ends_at); grace = `commercial_billing.subscription.grace_hours` after coverage ends).
 */
final class SubscriptionNoticeStaleness
{
    public static function reason(string $kind, string $businessId, string $subscriptionId, string $entityId, array $facts, ?CarbonInterface $now = null): ?string
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $subscription = BusinessSubscription::withoutGlobalScopes()->find($subscriptionId);
        if ($subscription === null) {
            return 'subscription_missing';
        }
        if ((string) $subscription->business_id !== $businessId) {
            return 'tenant_mismatch';
        }
        if (in_array($kind, [E::MODEL_SWITCHED_TO_PAYG, E::MODEL_SWITCHED_TO_MONTHLY], true)) {
            return self::modelSwitched($kind, $businessId, $entityId);
        }
        // §25.3 / QA-BILL-2: no cross-model notices. A monthly notice is dropped once the restaurant is on PAYG, whenever it is checked
        // (at recording and again at send time). The SuperAdmin transition alarm is about the switch itself and is exempt.
        if ($kind !== E::MODEL_TRANSITION_BLOCKED && app(BillingModeService::class)->modelOrNull($businessId) === BusinessCommercialModel::MODEL_PAYG) {
            return 'billing_model_changed';
        }

        return match ($kind) {
            E::INVOICE_ISSUED, E::INVOICE_DUE_REMINDER => self::invoice($kind, $businessId, $subscriptionId, $entityId, $facts, $now),
            E::PAYMENT_SUBMITTED, E::PAYMENT_VERIFIED, E::PAYMENT_REJECTED, E::PAYMENT_REVERSED => self::payment($kind, $businessId, $subscriptionId, $entityId),
            E::GRACE_STARTED, E::EXPIRED, E::REACTIVATED => self::coverage($kind, $subscription, $facts, $now),
            E::CANCELLED => ($subscription->cancelled_at !== null || $subscription->cancel_at_period_end) ? null : 'cancellation_withdrawn',
            E::PLAN_CHANGE_SCHEDULED => self::planChangeScheduled($subscription, $entityId, $facts),
            E::PLAN_CHANGE_CANCELLED => (string) $subscription->scheduled_plan_version_id === $entityId ? 'rescheduled' : null,
            E::MODEL_TRANSITION_BLOCKED => \App\Models\BusinessCommercialModelTransition::query()->whereKey($entityId)->where('business_id', $businessId)->whereIn('status', [\App\Models\BusinessCommercialModelTransition::STATUS_BLOCKED, \App\Models\BusinessCommercialModelTransition::STATUS_FAILED])->exists() ? null : 'transition_resolved',
            default => 'unknown_kind',
        };
    }

    private static function invoice(string $kind, string $businessId, string $subscriptionId, string $invoiceId, array $facts, CarbonImmutable $now): ?string
    {
        $invoice = SubscriptionInvoice::withoutGlobalScopes()->find($invoiceId);
        if ($invoice === null) {
            return 'invoice_missing';
        }
        if ((string) $invoice->business_id !== $businessId || (string) $invoice->subscription_id !== $subscriptionId) {
            return 'tenant_mismatch';
        }
        if ($invoice->status !== SubscriptionInvoice::STATUS_OPEN) {
            return 'invoice_not_open';
        }
        if ($kind === E::INVOICE_DUE_REMINDER) {
            // A reminder is only for a still-future due date, and for the due date it was raised for.
            if (isset($facts['due_at']) && CarbonImmutable::parse((string) $facts['due_at'])->getTimestamp() !== $invoice->due_at->getTimestamp()) {
                return 'due_date_changed';
            }
            if (! $invoice->due_at->isAfter($now)) {
                return 'invoice_past_due';
            }
        }

        return null;
    }

    private static function payment(string $kind, string $businessId, string $subscriptionId, string $paymentId): ?string
    {
        $payment = SubscriptionPayment::withoutGlobalScopes()->find($paymentId);
        if ($payment === null) {
            return 'payment_missing';
        }
        $invoice = SubscriptionInvoice::withoutGlobalScopes()->find($payment->subscription_invoice_id);
        if ((string) $payment->business_id !== $businessId || $invoice === null || (string) $invoice->subscription_id !== $subscriptionId) {
            return 'tenant_mismatch';
        }
        $expected = match ($kind) {
            E::PAYMENT_SUBMITTED => SubscriptionPayment::PENDING,
            E::PAYMENT_VERIFIED => SubscriptionPayment::VERIFIED,
            E::PAYMENT_REJECTED => SubscriptionPayment::REJECTED,
            default => SubscriptionPayment::REVERSED,
        };

        return $payment->status === $expected ? null : 'payment_status_changed';
    }

    private static function coverage(string $kind, BusinessSubscription $subscription, array $facts, CarbonImmutable $now): ?string
    {
        $periods = SubscriptionPeriod::withoutGlobalScopes()->where('subscription_id', $subscription->id)->whereNull('voided_at');
        if ($kind === E::REACTIVATED) {
            return (clone $periods)->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->exists() ? null : 'not_covered';
        }
        $end = (clone $periods)->orderByDesc('ends_at')->value('ends_at');
        if ($end === null) {
            return 'no_coverage';
        }
        $end = CarbonImmutable::parse($end, 'UTC');
        if (isset($facts['covered_until']) && CarbonImmutable::parse((string) $facts['covered_until'])->getTimestamp() !== $end->getTimestamp()) {
            return 'coverage_changed';   // renewed, extended or reversed since
        }
        $graceEnds = $end->addHours((int) config('commercial_billing.subscription.grace_hours'));
        if ($kind === E::GRACE_STARTED) {
            return ($now->gte($end) && $now->lt($graceEnds)) ? null : ($now->lt($end) ? 'not_in_grace' : 'grace_ended');
        }

        // EXPIRED
        return $now->gte($graceEnds) ? null : 'not_expired';
    }

    /** The switch notice holds while the switch is executed and the restaurant is still on the model it moved to. */
    private static function modelSwitched(string $kind, string $businessId, string $transitionId): ?string
    {
        $row = BusinessCommercialModelTransition::query()->whereKey($transitionId)->where('business_id', $businessId)->first();
        if ($row === null) {
            return 'transition_missing';
        }
        if ($row->status !== BusinessCommercialModelTransition::STATUS_EXECUTED) {
            return 'transition_not_executed';
        }
        $target = $kind === E::MODEL_SWITCHED_TO_PAYG ? BusinessCommercialModel::MODEL_PAYG : BusinessCommercialModel::MODEL_MONTHLY;

        return $row->to_model === $target && app(BillingModeService::class)->modelOrNull($businessId) === $target ? null : 'billing_model_changed';
    }

    private static function planChangeScheduled(BusinessSubscription $subscription, string $targetVersionId, array $facts): ?string
    {
        if ((string) $subscription->scheduled_plan_version_id !== $targetVersionId) {
            return 'superseded';   // cancelled, replaced by another target, or already applied
        }
        if (isset($facts['effective_period_start']) && $subscription->scheduled_effective_period_start !== null
            && CarbonImmutable::parse((string) $facts['effective_period_start'])->getTimestamp() !== $subscription->scheduled_effective_period_start->getTimestamp()) {
            return 'superseded';
        }

        return null;
    }
}
