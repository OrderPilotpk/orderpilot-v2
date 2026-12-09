<?php

namespace Tests\Feature\MonthlyPhase3\Invoices;

use App\Domain\CommercialBilling\Subscriptions\Invoices\InvoiceReversalOutcome;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The reversal rule: paid -> open only when no other invoice is open; otherwise the paid invoice stays paid, marked, and the open one stands in. */
class InvoiceReversalTest extends TestCase
{
    use InvoiceFixtures;
    use RefreshDatabase;

    private SubscriptionInvoiceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(SubscriptionInvoiceService::class);
    }

    /** A paid renewal invoice (period 1 Jan - 1 Feb paid early on 26 Dec) of a subscription covered 1 Dec - 1 Jan. */
    private function paidInvoice(): array
    {
        $sub = $this->subscription($this->makeBusiness(), $this->plan());
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        $invoice = $this->service->issueDue($sub->id, $this->at('2026-12-25 00:00:00'));
        $payment = $this->verify($this->pendingPayment($invoice), '2026-12-26 10:00:00');

        return [$sub, $invoice->refresh(), $payment];
    }

    public function test_with_no_other_open_invoice_the_paid_invoice_reopens_and_keeps_its_original_terms(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        $this->assertSame('paid', $invoice->status);
        $this->reverse($payment);

        $outcome = DB::transaction(fn () => $this->service->reopenOrReplaceAfterReversal($payment->refresh(), (string) Str::uuid(), $this->at('2026-12-27 00:00:00')));

        $this->assertSame(InvoiceReversalOutcome::REOPENED, $outcome->action);
        $invoice->refresh();
        $this->assertSame('open', $invoice->status);
        $this->assertNull($invoice->paid_at);
        $this->assertTrue($invoice->due_at->equalTo($this->at('2027-01-01 00:00:00')), 'due date unchanged: it shows overdue');
        $this->assertSame(450000, $invoice->amount_minor);
        $this->assertNotNull($invoice->reversed_at, 'the marker survives the reopening');
        $this->assertSame($payment->id, $invoice->reversed_payment_id);
        $this->assertNull($invoice->replaced_by_invoice_id);
        $this->assertSame(1, SubscriptionInvoice::where('subscription_id', $sub->id)->where('status', 'open')->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.reopened_after_reversal')->count());
    }

    public function test_a_second_call_for_the_same_reversal_changes_nothing(): void
    {
        [, $invoice, $payment] = $this->paidInvoice();
        $this->reverse($payment);
        DB::transaction(fn () => $this->service->reopenOrReplaceAfterReversal($payment->refresh()));
        $again = DB::transaction(fn () => $this->service->reopenOrReplaceAfterReversal($payment->refresh()));

        $this->assertSame(InvoiceReversalOutcome::NOOP, $again->action);
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.reopened_after_reversal')->count());
        $this->assertSame('open', $invoice->refresh()->status);
    }

    public function test_with_another_open_invoice_the_paid_invoice_stays_paid_marked_and_linked_to_the_replacement(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        // The January period is paid and covered until 1 Feb; the February renewal went out on 25 Jan.
        $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', $payment);
        $next = $this->service->issueDue($sub->id, $this->at('2027-01-25 00:00:00'));
        $this->assertNotNull($next);
        $this->reverse($payment, '2027-01-26 00:00:00');

        $outcome = DB::transaction(fn () => $this->service->reopenOrReplaceAfterReversal($payment->refresh(), (string) Str::uuid(), $this->at('2027-01-26 00:00:00')));

        $this->assertSame(InvoiceReversalOutcome::KEPT_PAID_REPLACED, $outcome->action);
        $this->assertSame($next->id, $outcome->replacement->id);
        $invoice->refresh();
        $this->assertSame('paid', $invoice->status, 'never two open invoices, never a paid invoice reopened over an open one');
        $this->assertSame($payment->id, $invoice->reversed_payment_id);
        $this->assertNotNull($invoice->reversed_at);
        $this->assertSame($next->id, $invoice->replaced_by_invoice_id);
        $this->assertSame('open', $next->refresh()->status);
        $this->assertSame(1, SubscriptionInvoice::where('subscription_id', $sub->id)->where('status', 'open')->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.reversed_replaced')->count());
    }

    public function test_voiding_the_replacement_reopens_the_original_so_the_restaurant_always_has_one_invoice_to_pay(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', $payment);
        $next = $this->service->issueDue($sub->id, $this->at('2027-01-25 00:00:00'));
        $this->reverse($payment, '2027-01-26 00:00:00');
        DB::transaction(fn () => $this->service->reopenOrReplaceAfterReversal($payment->refresh()));

        $this->service->voidOpenInvoice($next->id, (string) Str::uuid(), 'Replaced after the reversal');

        $this->assertSame('void', $next->refresh()->status);
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame(1, SubscriptionInvoice::where('subscription_id', $sub->id)->where('status', 'open')->count());
    }

    public function test_a_paid_replacement_leaves_the_original_paid_forever_and_nothing_is_open(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', $payment);
        $next = $this->service->issueDue($sub->id, $this->at('2027-01-25 00:00:00'));
        $this->reverse($payment, '2027-01-26 00:00:00');
        DB::transaction(fn () => $this->service->reopenOrReplaceAfterReversal($payment->refresh()));
        $this->verify($this->pendingPayment($next), '2027-01-27 00:00:00');

        $this->assertSame(['paid', 'paid'], SubscriptionInvoice::where('subscription_id', $sub->id)->orderBy('issued_at')->pluck('status')->all());
        $this->assertSame($next->id, $invoice->refresh()->replaced_by_invoice_id);
    }

    public function test_it_refuses_a_payment_that_is_not_reversed_yet(): void
    {
        [, , $payment] = $this->paidInvoice();
        $this->expectException(\InvalidArgumentException::class);
        $this->service->reopenOrReplaceAfterReversal($payment);
    }

    public function test_a_void_invoice_is_never_touched_by_a_reversal(): void
    {
        [, $invoice, $payment] = $this->paidInvoice();
        $this->reverse($payment);
        DB::table('subscription_invoices')->where('id', $invoice->id)->update(['status' => 'open']);   // paid -> open is allowed by the guard; now void it
        DB::table('subscription_payments')->where('id', $payment->id)->update(['status' => 'reversed']);
        DB::table('subscription_invoices')->where('id', $invoice->id)->update(['status' => 'void']);

        $outcome = DB::transaction(fn () => $this->service->reopenOrReplaceAfterReversal($payment->refresh()));
        $this->assertSame(InvoiceReversalOutcome::NOOP, $outcome->action);
        $this->assertSame('void', $invoice->refresh()->status);
    }

    public function test_the_database_keeps_refusing_what_the_rule_avoids(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', $payment);
        $next = $this->service->issueDue($sub->id, $this->at('2027-01-25 00:00:00'));
        $this->reverse($payment, '2027-01-26 00:00:00');

        // Reopening the paid invoice while another is open would break the one-open-invoice index: the DB says no.
        $this->expectException(QueryException::class);
        try {
            DB::table('subscription_invoices')->where('id', $invoice->id)->update(['status' => 'open']);
        } finally {
            $this->assertSame('paid', $invoice->refresh()->status);
            $this->assertSame('open', $next->refresh()->status);
        }
    }
}
