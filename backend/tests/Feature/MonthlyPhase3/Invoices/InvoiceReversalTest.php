<?php

namespace Tests\Feature\MonthlyPhase3\Invoices;

use App\Domain\CommercialBilling\Subscriptions\Invoices\InvoiceReversalOutcome;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceException;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The reversal rule at the invoice-service level (the payment-service and HTTP levels are covered by SubscriptionPaymentVerificationTest and
 * the scenario matrix): the reversed invoice ALWAYS comes back as open with its original terms; a later unpaid open invoice is voided by the
 * system; one with a pending payment refuses; nothing ever "stands in" for a reversed invoice.
 */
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

    private function raw(SubscriptionInvoice $invoice): array
    {
        return (array) collect((array) DB::table('subscription_invoices')->where('id', $invoice->id)->first())
            ->only(['invoice_number', 'plan_version_id', 'plan_snapshot', 'amount_minor', 'currency', 'kind', 'expected_period_start', 'issued_at', 'due_at', 'terms_changed', 'issue_key', 'receiving_accounts_snapshot'])->all();
    }

    public function test_with_no_other_open_invoice_the_paid_invoice_reopens_and_keeps_its_original_terms(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        $before = $this->raw($invoice);
        $this->assertSame('paid', $invoice->status);
        $this->reverse($payment);

        $outcome = DB::transaction(fn () => $this->service->reopenAfterReversal($payment->refresh(), (string) Str::uuid(), $this->at('2026-12-27 00:00:00')));

        $this->assertSame(InvoiceReversalOutcome::REOPENED, $outcome->action);
        $invoice->refresh();
        $this->assertSame('open', $invoice->status);
        $this->assertNull($invoice->paid_at);
        $this->assertTrue($invoice->due_at->equalTo($this->at('2027-01-01 00:00:00')), 'due date unchanged: it shows overdue');
        $this->assertSame($before, $this->raw($invoice), 'amount, version, snapshot, dates and key are exactly as issued');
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
        DB::transaction(fn () => $this->service->reopenAfterReversal($payment->refresh()));
        $again = DB::transaction(fn () => $this->service->reopenAfterReversal($payment->refresh()));

        $this->assertSame(InvoiceReversalOutcome::NOOP, $again->action);
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.reopened_after_reversal')->count());
        $this->assertSame('open', $invoice->refresh()->status);
    }

    public function test_a_later_unpaid_open_invoice_is_voided_by_the_system_and_the_reversed_invoice_reopens(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        $before = $this->raw($invoice);
        // The January period is paid and covered until 1 Feb; the February renewal went out on 25 Jan.
        $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', $payment);
        $next = $this->service->issueDue($sub->id, $this->at('2027-01-25 00:00:00'));
        $this->assertNotNull($next);
        $nextBefore = $this->raw($next);
        $this->reverse($payment, '2027-01-26 00:00:00');

        $outcome = DB::transaction(fn () => $this->service->reopenAfterReversal($payment->refresh(), (string) Str::uuid(), $this->at('2027-01-26 00:00:00')));

        $this->assertSame(InvoiceReversalOutcome::REOPENED_SUPERSEDING, $outcome->action);
        $this->assertSame([$next->id], array_map(fn ($i) => $i->id, $outcome->superseded));
        $invoice->refresh();
        $this->assertSame('open', $invoice->status, 'the reversed obligation is the one that comes back');
        $this->assertSame($before, $this->raw($invoice));
        $this->assertNull($invoice->replaced_by_invoice_id, 'nothing stands in for the reversed invoice');
        $next->refresh();
        $this->assertSame('void', $next->status);
        $this->assertNull($next->void_by, 'a system void');
        $this->assertSame($nextBefore, $this->raw($next), 'a voided invoice keeps its snapshot');
        $this->assertSame(1, SubscriptionInvoice::where('subscription_id', $sub->id)->where('status', 'open')->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.voided_superseded')->count());
    }

    public function test_it_refuses_while_the_later_open_invoice_has_a_pending_payment_and_changes_nothing(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', $payment);
        $next = $this->service->issueDue($sub->id, $this->at('2027-01-25 00:00:00'));
        $this->pendingPayment($next);
        $this->reverse($payment, '2027-01-26 00:00:00');

        try {
            DB::transaction(fn () => $this->service->reopenAfterReversal($payment->refresh()));
            $this->fail('the reversal must be refused');
        } catch (SubscriptionInvoiceException $e) {
            $this->assertSame('SUBSCRIPTION_REVERSAL_BLOCKED', $e->errorCode);
            $this->assertSame((string) $next->id, $e->details['blocking_invoice_id']);
        }
        $this->assertSame('paid', $invoice->refresh()->status);
        $this->assertSame('open', $next->refresh()->status);
    }

    public function test_voiding_the_reopened_invoice_is_an_explicit_administrator_decision_and_a_fresh_invoice_follows(): void
    {
        [$sub, $invoice, $payment] = $this->paidInvoice();
        $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', $payment);
        $this->service->issueDue($sub->id, $this->at('2027-01-25 00:00:00'));
        $this->reverse($payment, '2027-01-26 00:00:00');
        DB::table('subscription_periods')->where('subscription_payment_id', $payment->id)->update(['voided_at' => now(), 'void_reason' => 'reversed']);   // what the period writer does
        DB::transaction(fn () => $this->service->reopenAfterReversal($payment->refresh()));

        $actor = (string) Str::uuid();
        $this->service->voidOpenInvoice($invoice->id, $actor, 'Customer left; no longer billed');

        $voided = $invoice->refresh();
        $this->assertSame('void', $voided->status);
        $this->assertSame($actor, $voided->void_by);
        // Nothing is open any more, so the next issuance derives a fresh invoice from the corrected coverage (lapsed: a reactivation).
        $fresh = $this->service->issueDue($sub->id, $this->at('2027-01-27 00:00:00'));
        $this->assertNotNull($fresh);
        $this->assertSame('reactivation', $fresh->kind);
        $this->assertSame(1, SubscriptionInvoice::where('subscription_id', $sub->id)->where('status', 'open')->count());
    }

    public function test_a_system_voided_renewal_is_reissued_under_a_revision_key_but_an_administrator_void_never_is(): void
    {
        $sub = $this->subscription($this->makeBusiness(), $this->plan());
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        $first = $this->service->issueDue($sub->id, $this->at('2026-12-25 00:00:00'));
        $this->assertSame($sub->id.':2027-01-01T00:00:00Z:renewal', $first->issue_key);
        DB::table('subscription_invoices')->where('id', $first->id)->update(['status' => 'void', 'void_reason' => 'Superseded by a reversal', 'void_by' => null, 'voided_at' => now()]);

        $second = $this->service->issueDue($sub->id, $this->at('2026-12-26 00:00:00'));
        $this->assertNotNull($second, 'a system-voided invoice leaves the period free to be billed again');
        $this->assertSame($first->issue_key.':r2', $second->issue_key);
        $this->assertNull($this->service->issueDue($sub->id, $this->at('2026-12-26 01:00:00')), 'one open invoice: no third');

        DB::table('subscription_invoices')->where('id', $second->id)->update(['status' => 'void', 'void_reason' => 'Wrong plan', 'void_by' => (string) Str::uuid(), 'voided_at' => now()]);
        $this->assertNull($this->service->issueDue($sub->id, $this->at('2026-12-27 00:00:00')), 'an administrator void is deliberate: never re-issued automatically');
    }

    public function test_it_refuses_a_payment_that_is_not_reversed_yet(): void
    {
        [, , $payment] = $this->paidInvoice();
        $this->expectException(\InvalidArgumentException::class);
        $this->service->reopenAfterReversal($payment);
    }

    public function test_a_void_invoice_is_never_touched_by_a_reversal(): void
    {
        [, $invoice, $payment] = $this->paidInvoice();
        $this->reverse($payment);
        DB::table('subscription_invoices')->where('id', $invoice->id)->update(['status' => 'open']);   // paid -> open is allowed by the guard; now void it
        DB::table('subscription_invoices')->where('id', $invoice->id)->update(['status' => 'void']);

        $outcome = DB::transaction(fn () => $this->service->reopenAfterReversal($payment->refresh()));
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
