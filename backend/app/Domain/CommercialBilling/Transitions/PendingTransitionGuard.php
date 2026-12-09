<?php

namespace App\Domain\CommercialBilling\Transitions;

use App\Models\BusinessCommercialModelTransition as Transition;

/**
 * MT-5 / MT-6: while a billing-model transition is pending (scheduled, blocked or failed) the restaurant's model and subscription are
 * frozen. Subscription commands that would change the subscription's future refuse with COMMERCIAL_MODEL_TRANSITION_PENDING, and the
 * invoice issuer skips the restaurant: a customer who is leaving at this boundary is never billed for the next one.
 *
 * Reads only. Callers that must be atomic call these inside the transaction that holds the business row lock.
 */
final class PendingTransitionGuard
{
    public static function pendingFor(string $businessId): ?Transition
    {
        return Transition::query()->where('business_id', $businessId)->whereIn('status', Transition::PENDING)->orderByDesc('created_at')->first();
    }

    /** Whether a pending monthly -> PAYG transition keeps this restaurant from being invoiced (cheap exists query). */
    public static function suppressesInvoicing(string $businessId): bool
    {
        return Transition::query()->where('business_id', $businessId)->whereIn('status', Transition::PENDING)->where('from_model', 'monthly_subscription')->exists();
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
