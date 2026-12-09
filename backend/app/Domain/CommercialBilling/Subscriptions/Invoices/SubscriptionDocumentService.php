<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use App\Models\Business;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use RuntimeException;

/**
 * The invoice and the payment receipt as PDF (spec §15). Both are rendered from immutable data only: the invoice from its own
 * snapshots, the receipt from the verified payment and the coverage period that payment ACTUALLY activated. They are plain billing
 * documents titled "Invoice" and "Payment receipt": no statutory fields, rates or registration numbers are stored or printed. Rendering is
 * deterministic and cheap, so it happens on request (nothing is stored; there is nothing to recover).
 */
class SubscriptionDocumentService
{
    /** @return array<string, mixed> */
    public function invoiceViewData(SubscriptionInvoice $invoice, Business $business): array
    {
        $tz = $this->timezone($business);
        $plan = (array) $invoice->plan_snapshot;

        return [
            'invoice' => [
                'number' => (string) $invoice->invoice_number,
                'status' => (string) $invoice->status,
                'status_label' => ['open' => 'Payment due', 'paid' => 'Paid', 'void' => 'Void'][$invoice->status] ?? ucfirst((string) $invoice->status),
                'issued_on' => $this->date($invoice->issued_at, $tz),
                'due_on' => $this->date($invoice->due_at, $tz),
                'service_starts_on' => $this->date($invoice->expected_period_start, $tz),
                'amount' => $this->money((int) $invoice->amount_minor, (string) $invoice->currency),
                'kind_label' => ['initial' => 'First subscription invoice', 'renewal' => 'Monthly renewal', 'reactivation' => 'Reactivation'][$invoice->kind] ?? '',
                'terms_changed' => (bool) $invoice->terms_changed,
            ],
            'business' => ['name' => (string) $business->name, 'phone' => $business->phone],
            'plan' => [
                'name' => (string) ($plan['name'] ?? ''), 'version' => $plan['version'] ?? null, 'description' => $plan['description'] ?? null,
                'features' => array_map(fn ($f) => (string) ($f['label'] ?? $f['key'] ?? ''), (array) ($plan['features'] ?? [])),
                'limits' => array_map(fn ($l) => trim(($l['label'] ?? $l['key'] ?? '').': '.($l['value'] ?? '').' '.($l['unit'] ?? '')), (array) ($plan['limits'] ?? [])),
            ],
            'accounts' => (array) ($invoice->receiving_accounts_snapshot ?? []),
        ];
    }

    /** @return array<string, mixed> */
    public function receiptViewData(SubscriptionInvoice $invoice, SubscriptionPayment $payment, SubscriptionPeriod $period, Business $business): array
    {
        if ($payment->status !== SubscriptionPayment::VERIFIED || $payment->verified_at === null) {
            throw new SubscriptionInvoiceException('SUBSCRIPTION_RECEIPT_UNAVAILABLE', 'A receipt exists only for a verified payment.');
        }
        if ($period->voided_at !== null || (string) $period->subscription_payment_id !== (string) $payment->id) {
            throw new SubscriptionInvoiceException('SUBSCRIPTION_RECEIPT_UNAVAILABLE', 'The coverage period of this payment is not available.');
        }
        $tz = $this->timezone($business);
        $plan = (array) $invoice->plan_snapshot;
        $periodEnd = CarbonImmutable::instance($period->ends_at)->subSecond();

        return [
            'receipt' => [
                'invoice_number' => (string) $invoice->invoice_number,
                'amount' => $this->money((int) ($payment->verified_amount_minor ?? $payment->amount_minor), (string) $payment->currency),
                'method' => ucwords(str_replace('_', ' ', (string) $payment->payment_method)),
                'reference' => (string) $payment->external_reference,
                'verified_on' => CarbonImmutable::instance($payment->verified_at)->setTimezone($tz)->format('j M Y, H:i').' ('.$tz.')',
                'period_from' => $this->date($period->starts_at, $tz),
                'period_to' => $this->date($periodEnd, $tz),
            ],
            'business' => ['name' => (string) $business->name, 'phone' => $business->phone],
            'plan' => ['name' => (string) ($plan['name'] ?? ''), 'version' => $plan['version'] ?? null],
        ];
    }

    public function invoiceHtml(SubscriptionInvoice $invoice, Business $business): string
    {
        return view('subscription_billing.invoice_pdf', $this->invoiceViewData($invoice, $business))->render();
    }

    public function receiptHtml(SubscriptionInvoice $invoice, SubscriptionPayment $payment, SubscriptionPeriod $period, Business $business): string
    {
        return view('subscription_billing.receipt_pdf', $this->receiptViewData($invoice, $payment, $period, $business))->render();
    }

    public function renderInvoice(SubscriptionInvoice $invoice, Business $business): string
    {
        return $this->pdf($this->invoiceHtml($invoice, $business));
    }

    public function renderReceipt(SubscriptionInvoice $invoice, SubscriptionPayment $payment, SubscriptionPeriod $period, Business $business): string
    {
        return $this->pdf($this->receiptHtml($invoice, $payment, $period, $business));
    }

    private function pdf(string $html): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Helvetica');
        $options->set('isHtml5ParserEnabled', true);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $output = $dompdf->output();
        if ($output === '') {
            throw new RuntimeException('SUBSCRIPTION_PDF_EMPTY: the renderer produced no output.');
        }

        return $output;
    }

    /** Integer minor units to "PKR 2,500.00" without floats. */
    public function money(int $minor, string $currency = 'PKR'): string
    {
        return strtoupper($currency).' '.number_format(intdiv($minor, 100), 0, '.', ',').'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function date(mixed $moment, string $tz): string
    {
        return CarbonImmutable::instance($moment)->setTimezone($tz)->format('j M Y');
    }

    private function timezone(Business $business): string
    {
        $tz = (string) ($business->timezone ?: 'UTC');

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }
}
