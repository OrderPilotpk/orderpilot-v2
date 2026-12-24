<?php

namespace App\Domain\CommercialBilling\Transitions;

use App\Models\BusinessCommercialModelTransition as Transition;
use Carbon\CarbonImmutable;

/**
 * MT-5 / MT-6: while a billing-model transition is pending (scheduled, blocked or failed) the restaurant's model and subscription are
 * frozen: subscription commands that would change the subscription's future refuse with COMMERCIAL_MODEL_TRANSITION_PENDING.
 *
 * Invoicing is narrower (founder decision): ONLY a confirmed transition, i.e. status `scheduled` (it passed readiness and the consent
 * check when it was created, and re-passes readiness when it runs), suppresses the renewal invoice for its boundary. A transition that
 * is blocked or failed has NOT been confirmed to leave: invoicing resumes (a lapsed subscription gets a reactivation invoice, keyed by
 * issue_key so it is never duplicated), and a cancelled, superseded or executed one never suppresses anything. A request that was
 * refused by readiness is never stored, so it cannot suppress either. Nothing here voids an invoice that was already issued.
 *
 * Suppression is BOUNDED (stale scheduled transition): a scheduled row stops suppressing `grace_hours` after its effective time (the
 * existing subscription grace, the point at which access would lapse anyway), even if the executor never ran, so a transition that
 * did not execute can never hold renewal invoicing back indefinitely. The executor recovers the row at the same point.
 *
 * Reads only. Callers that must be atomic call these inside the transaction that holds the business row lock.
 */
final class PendingTransitionGuard
{
    public static function pendingFor(string $businessId): ?Transition
    {
        return Transition::query()->where('business_id', $businessId)->whereIn('status', Transition::PENDING)->orderByDesc('created_at')->first();
    }

    /** The moment a scheduled transition stops being "in time": its effective time plus the subscription grace (the existing constant). */
    public static function staleAfter(CarbonImmutable $effectiveAt): CarbonImmutable
    {
        return $effectiveAt->addHours(max(0, (int) config('commercial_billing.subscription.grace_hours', 72)));
    }

    /** Whether a CONFIRMED (scheduled), not yet stale, monthly -> PAYG transition keeps this restaurant from being invoiced (cheap exists query). */
    public static function suppressesInvoicing(string $businessId, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        $cutoff = $now->subHours(max(0, (int) config('commercial_billing.subscription.grace_hours', 72)));

        return Transition::query()->where('business_id', $businessId)->where('status', Transition::STATUS_SCHEDULED)->where('from_model', 'monthly_subscription')
            ->where(fn ($q) => $q->whereNull('effective_at')->orWhere('effective_at', '>', $cutoff))->exists();
    }

    /** @throws TransitionException COMMERCIAL_MODEL_TRANSITION_PENDING */
    public static function assertNone(string $businessId, string $doing): void
    {
        $pending = self::pendingFor($businessId);
        if ($pending !== null) {
            throw new TransitionException('COMMERCIAL_MODEL_TRANSITION_PENDING', "A billing-model transition is {$pending->status} for this restaurant, so {$doing} is refused. Cancel or finish the transition first.", 409, [
                'transition_id' => (string) $pending->id, 'status' => $pending->status, 'to_model' => $pending->to_model, 'effective_at' => $pending->effective_at?->toIso8601String(),
            ]);
        }
    }
}
