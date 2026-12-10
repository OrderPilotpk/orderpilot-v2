<?php

namespace Tests\Feature\MonthlyPhase3\Invoices;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionDocumentService;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceException;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

/** The invoice and receipt PDFs: what they say, from which data, and that they say nothing about tax. */
class InvoiceDocumentsTest extends TestCase
{
    use InvoiceFixtures;
    use RefreshDatabase;

    /** Words that would make a document read as a statutory tax invoice. */
    private const TAX_WORDS = '/\b(tax|taxes|vat|gst|ntn|strn|fbr|sales tax|tax invoice|registration number)\b/i';

    private function text(string $pdf): string
    {
        return preg_replace('/\s+/', ' ', (new Parser)->parseContent($pdf)->getText());
    }

    private function invoice(): SubscriptionInvoice
    {
        CommercialReceivingAccount::create(['method' => 'bank_transfer', 'label' => 'Meezan', 'provider_name' => 'Meezan Bank', 'account_title' => 'OrderPilot', 'account_number' => '0101-55', 'iban' => 'PK00MEZN55', 'is_active' => true, 'display_order' => 1]);
        $business = $this->makeBusiness();
        $business->update(['name' => 'Karachi Kebab House', 'timezone' => 'Asia/Karachi']);
        $sub = $this->subscription($business, $this->plan(450000, 'Growth'));
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');

        return app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->at('2026-12-26 00:00:00'));
    }

    public function test_the_invoice_pdf_shows_the_billing_facts_from_the_snapshot_and_no_tax_wording(): void
    {
        $invoice = $this->invoice();
        $pdf = app(SubscriptionDocumentService::class)->renderInvoice($invoice, Business::find($invoice->business_id));
        $text = $this->text($pdf);

        $this->assertStringStartsWith('%PDF', $pdf);
        foreach (['Invoice', $invoice->invoice_number, 'Karachi Kebab House', 'Growth (version 1)', 'PKR 4,500.00', 'Payment due', '26 Dec 2026', '1 Jan 2027', 'Meezan Bank', 'PK00MEZN55', 'AI assistant replies per day: 500'] as $needle) {
            $this->assertStringContainsString($needle, $text, "the invoice should show: {$needle}");
        }
        $this->assertDoesNotMatchRegularExpression(self::TAX_WORDS, $text);
        $this->assertStringNotContainsString('Payment receipt', $text);
    }

    public function test_the_invoice_html_never_mentions_tax_for_any_status_or_kind(): void
    {
        $invoice = $this->invoice();
        $documents = app(SubscriptionDocumentService::class);
        $business = Business::find($invoice->business_id);
        foreach (['open', 'paid', 'void'] as $status) {
            foreach (['initial', 'renewal', 'reactivation'] as $kind) {
                foreach ([false, true] as $changed) {
                    $copy = $invoice->replicate()->forceFill(['status' => $status, 'kind' => $kind, 'terms_changed' => $changed]);
                    $this->assertDoesNotMatchRegularExpression(self::TAX_WORDS, $documents->invoiceHtml($copy, $business));
                }
            }
        }
    }

    public function test_a_void_invoice_says_so_and_a_changed_terms_invoice_warns(): void
    {
        $invoice = $this->invoice();
        $documents = app(SubscriptionDocumentService::class);
        $business = Business::find($invoice->business_id);

        $this->assertStringContainsString('This invoice is void', $this->text($documents->renderInvoice($invoice->replicate()->forceFill(['status' => 'void']), $business)));
        $changed = $this->text($documents->renderInvoice($invoice->replicate()->forceFill(['terms_changed' => true]), $business));
        $this->assertStringContainsString('Your plan terms have changed', $changed);
        $this->assertStringNotContainsString('This invoice is void', $this->text($documents->renderInvoice($invoice, $business)));
    }

    /** Found by visual inspection of the generated PDFs: a void or paid invoice must not invite payment. */
    public function test_a_void_or_paid_invoice_offers_no_payment_instructions_and_no_total_due(): void
    {
        $invoice = $this->invoice();
        $documents = app(SubscriptionDocumentService::class);
        $business = Business::find($invoice->business_id);

        $open = $this->text($documents->renderInvoice($invoice->forceFill(['terms_changed' => true]), $business));
        $this->assertStringContainsStringIgnoringCase('How to pay', $open);
        $this->assertStringContainsString('Total due', $open);

        foreach (['void', 'paid'] as $status) {
            $text = $this->text($documents->renderInvoice($invoice->replicate()->forceFill(['status' => $status, 'terms_changed' => true]), $business));
            $this->assertStringNotContainsStringIgnoringCase('How to pay', $text, $status);
            $this->assertStringNotContainsString('Total due', $text, $status);
            $this->assertStringNotContainsString('Review them before you pay', $text, $status);
            $this->assertStringNotContainsString('activated once the payment has been verified', $text, $status);
        }
    }

    public function test_the_receipt_shows_the_actual_activated_period_reference_and_verification_date(): void
    {
        $invoice = $this->invoice();
        $business = Business::find($invoice->business_id);
        $payment = $this->pendingPayment($invoice, 'MZN-7788');
        $payment = $this->verify($payment, '2027-01-04 10:30:00');
        // Paid late: the period is NOT the invoice's expected start (1 Jan) but starts at verification (4 Jan, 15:30 Karachi).
        $period = $this->period(BusinessSubscription::find($invoice->subscription_id), '2027-01-04 10:30:00', '2027-02-04 10:30:00', $payment);

        $documents = app(SubscriptionDocumentService::class);
        $pdf = $documents->renderReceipt($invoice->refresh(), $payment, $period, $business);
        $text = $this->text($pdf);

        foreach (['Payment receipt', $invoice->invoice_number, 'MZN-7788', 'Bank Transfer', 'PKR 4,500.00', 'Growth (version 1)', '4 Jan 2027, 15:30', '4 Jan 2027 to 4 Feb 2027'] as $needle) {
            $this->assertStringContainsString($needle, $text, "the receipt should show: {$needle}");
        }
        $this->assertStringNotContainsString('1 Jan 2027 to', $text, 'the expected start is not the activated period');
        $this->assertDoesNotMatchRegularExpression(self::TAX_WORDS, $text);
        $this->assertStringNotContainsString('This invoice is void', $text);
    }

    public function test_a_receipt_is_refused_for_unverified_payments_and_for_a_period_of_another_payment(): void
    {
        $invoice = $this->invoice();
        $business = Business::find($invoice->business_id);
        $documents = app(SubscriptionDocumentService::class);
        $pending = $this->pendingPayment($invoice);
        $sub = BusinessSubscription::find($invoice->subscription_id);
        $period = $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', $pending);

        try {
            $documents->renderReceipt($invoice, $pending, $period, $business);
            $this->fail('pending payments have no receipt');
        } catch (SubscriptionInvoiceException $e) {
            $this->assertSame('SUBSCRIPTION_RECEIPT_UNAVAILABLE', $e->errorCode);
        }
        $verified = $this->verify($pending);
        $other = $this->period($sub, '2027-02-01 00:00:00', '2027-03-01 00:00:00');       // complimentary: not this payment's period
        $this->expectException(SubscriptionInvoiceException::class);
        $documents->renderReceipt($invoice, $verified, $other, $business);
    }

    public function test_minor_units_format_without_floats(): void
    {
        $documents = app(SubscriptionDocumentService::class);
        $this->assertSame('PKR 0.05', $documents->money(5));
        $this->assertSame('PKR 4,500.00', $documents->money(450000));
        $this->assertSame('PKR 1,234,567.89', $documents->money(123456789));
        $this->assertSame('PKR 9,007,199,254,740.99', $documents->money(900719925474099));
    }

    public function test_the_sample_command_renders_real_documents(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'op-invoice-samples-'.uniqid();
        $this->artisan('subscriptions:render-sample-documents', ['--path' => $dir])->assertSuccessful();
        try {
            foreach (['invoice-open-renewal.pdf', 'invoice-open-terms-changed.pdf', 'invoice-void.pdf', 'payment-receipt.pdf'] as $file) {
                $bytes = file_get_contents($dir.DIRECTORY_SEPARATOR.$file);
                $this->assertStringStartsWith('%PDF', $bytes);
                $this->assertDoesNotMatchRegularExpression(self::TAX_WORDS, $this->text($bytes));
            }
            $this->assertStringContainsString('Payment receipt', $this->text(file_get_contents($dir.'/payment-receipt.pdf')));
            $this->assertStringContainsString('Your plan terms have changed', $this->text(file_get_contents($dir.'/invoice-open-terms-changed.pdf')));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_no_tax_column_or_wording_exists_in_the_invoice_tables_views_or_services(): void
    {
        foreach (['subscription_invoices', 'subscription_payments'] as $table) {
            foreach (\Illuminate\Support\Facades\Schema::getColumnListing($table) as $column) {
                $this->assertDoesNotMatchRegularExpression('/tax|vat|gst|ntn|strn/i', $column, "{$table}.{$column}");
            }
        }
        $files = array_merge(File::allFiles(resource_path('views/subscription_billing')), File::allFiles(app_path('Domain/CommercialBilling/Subscriptions/Invoices')));
        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression(self::TAX_WORDS, File::get($file->getPathname()), $file->getFilename());
        }
    }
}
