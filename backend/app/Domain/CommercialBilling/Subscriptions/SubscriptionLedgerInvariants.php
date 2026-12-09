<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Domain\CommercialBilling\Subscriptions\Payments\CollectedPayments;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;

/**
 * The financial invariants of one subscription's ledger, checked from the records alone (never from a cached or derived flag). Used by
 * the reversal scenario tests after every step and available to operators: an empty result means the books agree with each other.
 *
 *  I1 an invoice is `paid` exactly when one verified (not reversed) payment backs it; `open` and `void` invoices have none
 *  I2 a verified payment has exactly one live period, and a live payment period always belongs to a verified payment
 *  I3 at most one open invoice per subscription; at most one non-void invoice per expected period
 *  I4 live periods never overlap
 *  I5 collected money (verified, not reversed) equals the sum of the paid invoices' amounts
 */
final class SubscriptionLedgerInvariants
{
    /** @return list<string> human-readable violations (empty = consistent) */
    public static function violations(string $subscriptionId): array
    {
        $out = [];
        $invoices = SubscriptionInvoice::query()->where('subscription_id', $subscriptionId)->get();
        $payments = SubscriptionPayment::query()->whereIn('subscription_invoice_id', $invoices->pluck('id'))->get();
        $periods = SubscriptionPeriod::query()->where('subscription_id', $subscriptionId)->get();

        foreach ($invoices as $invoice) {
            $verified = $payments->where('subscription_invoice_id', $invoice->id)->where('status', SubscriptionPayment::VERIFIED)->count();
            $expected = $invoice->status === SubscriptionInvoice::STATUS_PAID ? 1 : 0;
            if ($verified !== $expected) {
                $out[] = "I1: invoice {$invoice->invoice_number} is {$invoice->status} with {$verified} verified payment(s)";
            }
        }
        foreach ($payments as $payment) {
            $live = $periods->where('subscription_payment_id', $payment->id)->whereNull('voided_at')->count();
            $expected = $payment->status === SubscriptionPayment::VERIFIED ? 1 : 0;
            if ($live !== $expected) {
                $out[] = "I2: payment {$payment->id} is {$payment->status} with {$live} live period(s)";
            }
        }
        if ($invoices->where('status', SubscriptionInvoice::STATUS_OPEN)->count() > 1) {
            $out[] = 'I3: more than one open invoice';
        }
        foreach ($invoices->where('status', '!=', SubscriptionInvoice::STATUS_VOID)->groupBy(fn ($i) => $i->expected_period_start->toIso8601String()) as $start => $group) {
            if ($group->count() > 1) {
                $out[] = "I3: {$group->count()} live invoices for the period starting {$start}";
            }
        }
        $live = $periods->whereNull('voided_at')->sortBy('starts_at')->values();
        for ($i = 1; $i < $live->count(); $i++) {
            if ($live[$i]->starts_at->lt($live[$i - 1]->ends_at)) {
                $out[] = 'I4: live periods overlap';
            }
        }
        $collected = 0;
        foreach ($payments as $payment) {
            $collected += CollectedPayments::isCollected($payment) ? (int) $payment->verified_amount_minor : 0;
        }
        $paid = 0;
        foreach ($invoices as $invoice) {
            $paid += $invoice->status === SubscriptionInvoice::STATUS_PAID ? (int) $invoice->amount_minor : 0;
        }
        if ($collected !== $paid) {
            $out[] = "I5: collected {$collected} differs from paid invoices {$paid}";
        }

        return $out;
    }
}
