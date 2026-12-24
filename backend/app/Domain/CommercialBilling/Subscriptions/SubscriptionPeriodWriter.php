<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;

/**
 * The seam between payment verification and the coverage calendar. The payment service calls it INSIDE its verification transaction,
 * already holding the lock chain (business -> reference -> subscription -> invoice -> payment); the implementation owns the period
 * arithmetic (spec §8.3) and must never take those locks in another order.
 */
interface SubscriptionPeriodWriter
{
    /**
     * Creates the one coverage period a verified payment buys: starts_at = max(verifiedAt, covered_until), ends_at = the next calendar
     * month boundary from the stored anchor (anchor resets to the local day of verifiedAt when verification is late). Idempotent per
     * payment: a second call returns the existing period. Never overlaps another live period.
     */
    public function activateForPayment(SubscriptionPayment $payment, CarbonImmutable $verifiedAt): SubscriptionPeriod;

    /**
     * Voids the period created by a payment that is being reversed. Access is re-derived from the remaining live periods. Idempotent.
     */
    public function voidForPayment(SubscriptionPayment $payment, string $reason, string $actorId, CarbonImmutable $at): ?SubscriptionPeriod;
}
