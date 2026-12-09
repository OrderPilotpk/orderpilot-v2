<?php

namespace App\Domain\CommercialBilling\Subscriptions\Payments;

use App\Models\SubscriptionPayment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * THE definition of "collected" subscription money. A payment is collected only while it is verified and has not been reversed:
 * pending, rejected and reversed payments are claims or history, never revenue; a payment turned into a payment exception is rejected,
 * so it is not collected either. Every report, total or finance query that needs subscription revenue MUST go through this class
 * (`CollectedPaymentsTest` fails the build when other code aggregates `subscription_payments` itself).
 *
 * Collected money is counted at the instant it was verified. A reversal removes it from every window it was counted in, because the
 * row stops matching: there is no netting and no negative line, so a reversed payment can never inflate a report.
 */
final class CollectedPayments
{
    /** @return Builder<SubscriptionPayment> */
    public static function query(): Builder
    {
        return self::apply(SubscriptionPayment::query());
    }

    /**
     * @param  Builder<SubscriptionPayment>  $query
     * @return Builder<SubscriptionPayment>
     */
    public static function apply(Builder $query): Builder
    {
        return $query->where('subscription_payments.status', SubscriptionPayment::VERIFIED)->whereNull('subscription_payments.reversed_at');
    }

    /** The same definition for a row already in memory (ledger checks, presenters). */
    public static function isCollected(SubscriptionPayment $payment): bool
    {
        return $payment->status === SubscriptionPayment::VERIFIED && $payment->reversed_at === null;
    }

    /** Collected minor units, optionally for one restaurant and/or a half-open verification window [from, to). */
    public static function totalMinor(?string $businessId = null, ?CarbonInterface $from = null, ?CarbonInterface $to = null): int
    {
        return (int) self::query()
            ->when($businessId !== null, fn (Builder $q) => $q->where('business_id', $businessId))
            ->when($from !== null, fn (Builder $q) => $q->where('verified_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('verified_at', '<', $to))
            ->sum('verified_amount_minor');
    }

    /** Collected minor units behind one invoice (zero for an open, void or reopened invoice). */
    public static function totalForInvoice(string $invoiceId): int
    {
        return (int) self::query()->where('subscription_invoice_id', $invoiceId)->sum('verified_amount_minor');
    }
}
