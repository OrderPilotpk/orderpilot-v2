<?php

namespace App\Domain\CommercialBilling\Subscriptions\Admin;

use App\Domain\CommercialBilling\Transitions\PendingTransitionGuard as TransitionGuard;

/** The SuperAdmin controls' guard delegates to the transition feature's single definition of "pending" (scheduled, blocked or failed). */
final class TableBackedPendingTransitionGuard implements PendingTransitionGuard
{
    public function hasPending(string $businessId): bool
    {
        return TransitionGuard::pendingFor($businessId) !== null;
    }
}
