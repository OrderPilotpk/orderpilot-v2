<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;

/** The API shape of an invoice. Never exposes proof storage or void actor ids to owners. */
final class InvoicePresenter
{
    /** @return array<string, mixed> */
    public static function invoice(SubscriptionInvoice $invoice, bool $detail = false, bool $admin = false): array
    {
        $payment = SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->whereIn('status', [SubscriptionPayment::PENDING, SubscriptionPayment::VERIFIED])->first();
        $row = [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'subscription_id' => $invoice->subscription_id,
            'kind' => $invoice->kind,
            'status' => $invoice->status,
            'amount_minor' => (int) $invoice->amount_minor,
            'currency' => $invoice->currency,
            'plan_version_id' => $invoice->plan_version_id,
            'plan_name' => $invoice->plan_snapshot['name'] ?? null,
            'plan_version' => $invoice->plan_snapshot['version'] ?? null,
            'expected_period_start' => $invoice->expected_period_start?->toIso8601String(),
            'issued_at' => $invoice->issued_at?->toIso8601String(),
            'due_at' => $invoice->due_at?->toIso8601String(),
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'terms_changed' => (bool) $invoice->terms_changed,
            'void_reason' => $invoice->status === SubscriptionInvoice::STATUS_VOID ? $invoice->void_reason : null,
            'voided_at' => $invoice->voided_at?->toIso8601String(),
            'reversed_at' => $invoice->reversed_at?->toIso8601String(),
            'replaced_by_invoice_id' => $invoice->replaced_by_invoice_id,
            'payment' => $payment === null ? null : ['id' => $payment->id, 'status' => $payment->status],
            'has_receipt' => $payment !== null && $payment->status === SubscriptionPayment::VERIFIED,
        ];
        if ($admin) {
            $row['business_id'] = $invoice->business_id;
            $row['void_by'] = $invoice->void_by;
        }
        if ($detail) {
            $row['plan_snapshot'] = $invoice->plan_snapshot;
            $row['receiving_accounts'] = $invoice->receiving_accounts_snapshot ?? [];
        }

        return $row;
    }
}
