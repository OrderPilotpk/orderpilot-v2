<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionDocumentService;
use App\Models\Business;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Renders sample invoice and receipt PDFs with the REAL document code, from in-memory records (nothing is read from or written to the
 * database), so a reviewer can see exactly what a restaurant would download. Output defaults to docs/billing/phase3-examples/.
 */
class SubscriptionsRenderSampleDocumentsCommand extends Command
{
    protected $signature = 'subscriptions:render-sample-documents {--path= : Output directory (default docs/billing/phase3-examples)}';

    protected $description = 'Render sample subscription invoice and payment receipt PDFs for review.';

    public function handle(SubscriptionDocumentService $documents): int
    {
        $dir = (string) ($this->option('path') ?: base_path('../docs/billing/phase3-examples'));
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $this->error("Cannot create {$dir}");

            return self::FAILURE;
        }

        $business = new Business(['name' => 'Karachi Kebab House', 'phone' => '+92 300 1234567', 'timezone' => 'Asia/Karachi']);
        $accounts = [
            ['method' => 'bank_transfer', 'label' => 'Meezan Bank', 'provider_name' => 'Meezan Bank', 'account_title' => 'OrderPilot (Pvt) Ltd', 'account_number' => '0101-0123456789', 'iban' => 'PK00MEZN0001010123456789', 'raast_id' => null, 'instructions' => 'Use the invoice number as the transfer reference.'],
            ['method' => 'easypaisa', 'label' => 'Easypaisa', 'provider_name' => null, 'account_title' => 'OrderPilot', 'account_number' => '0300-0000000', 'iban' => null, 'raast_id' => null, 'instructions' => null],
        ];
        $snapshot = [
            'plan_id' => 'sample', 'plan_version_id' => 'sample', 'name' => 'Growth', 'version' => 3, 'description' => 'WhatsApp ordering for growing restaurants', 'price_minor' => 450000, 'currency' => 'PKR', 'interval' => 'month',
            'features' => [['key' => 'order_placement', 'label' => 'WhatsApp AI ordering'], ['key' => 'web_ordering', 'label' => 'Online ordering page'], ['key' => 'analytics', 'label' => 'Analytics']],
            'limits' => [['key' => 'ai_daily_runs', 'label' => 'AI assistant replies per day', 'value' => 500, 'unit' => 'runs per day']],
        ];
        $make = fn (array $over) => new SubscriptionInvoice(array_merge([
            'invoice_number' => 'OPS-202612-000042', 'plan_snapshot' => $snapshot, 'amount_minor' => 450000, 'currency' => 'PKR', 'kind' => 'renewal', 'status' => 'open', 'terms_changed' => false,
            'expected_period_start' => CarbonImmutable::parse('2027-01-10 00:00:00', 'Asia/Karachi')->utc(), 'issued_at' => CarbonImmutable::parse('2027-01-03 00:00:00', 'Asia/Karachi')->utc(),
            'due_at' => CarbonImmutable::parse('2027-01-10 00:00:00', 'Asia/Karachi')->utc(), 'receiving_accounts_snapshot' => $accounts,
        ], $over));

        $paid = $make(['invoice_number' => 'OPS-202612-000041', 'kind' => 'initial', 'status' => 'paid']);
        $payment = new SubscriptionPayment([
            'status' => 'verified', 'amount_minor' => 450000, 'verified_amount_minor' => 450000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'MZN-88231907',
            'verified_at' => CarbonImmutable::parse('2027-01-04 15:20:00', 'Asia/Karachi')->utc(),
        ]);
        $payment->id = 'sample-payment';
        $period = new SubscriptionPeriod(['starts_at' => CarbonImmutable::parse('2027-01-10 00:00:00', 'Asia/Karachi')->utc(), 'ends_at' => CarbonImmutable::parse('2027-02-10 00:00:00', 'Asia/Karachi')->utc(), 'subscription_payment_id' => 'sample-payment']);

        $files = [
            'invoice-open-renewal.pdf' => $documents->renderInvoice($make([]), $business),
            'invoice-open-terms-changed.pdf' => $documents->renderInvoice($make(['terms_changed' => true, 'amount_minor' => 520000, 'plan_snapshot' => array_merge($snapshot, ['version' => 4, 'price_minor' => 520000])]), $business),
            'invoice-void.pdf' => $documents->renderInvoice($make(['status' => 'void', 'invoice_number' => 'OPS-202612-000040', 'kind' => 'reactivation']), $business),
            'payment-receipt.pdf' => $documents->renderReceipt($paid, $payment, $period, $business),
        ];
        foreach ($files as $name => $bytes) {
            file_put_contents($dir.DIRECTORY_SEPARATOR.$name, $bytes);
            $this->line($name.' ('.strlen($bytes).' bytes)');
        }

        return self::SUCCESS;
    }
}
