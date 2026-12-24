<?php

namespace Tests\Feature\MonthlyPhase3\Reversal;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionDocumentService;
use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentRefusal;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Payment reversal scenario matrix R1-R8 (docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md), SQLite, real services, controlled clock.
 * Every scenario asserts the ledger invariants (invoice status vs verified payments, periods vs payments, no overlap, collected money =
 * paid invoices) after each financial step, that reversed money is never collected, and that issued snapshots never change.
 *
 * Reference timeline (UTC, no trial unless stated): subscription starts 2026-03-05 09:00; the initial invoice (500000) is paid at once, so
 * period 1 = 5 Mar 09:00 -> 5 Apr 09:00; renewal invoices are issued from 7 days before the end (29 Mar 09:00).
 */
class ReversalScenarioMatrixTest extends TestCase
{
    use RefreshDatabase;
    use ReversalHarness;

    protected function tearDown(): void
    {
        $this->tearDownScenario();
        parent::tearDown();
    }

    private function assertRefused(string $code, callable $action): void
    {
        try {
            $action();
            $this->fail("expected refusal {$code}");
        } catch (PaymentRefusal $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    /** @return array<string, mixed> the columns an issued invoice may never change */
    private function frozen(SubscriptionInvoice $invoice): array
    {
        return (array) collect((array) \Illuminate\Support\Facades\DB::table('subscription_invoices')->where('id', $invoice->id)->first())
            ->only(['invoice_number', 'plan_version_id', 'plan_snapshot', 'amount_minor', 'currency', 'kind', 'expected_period_start', 'issued_at', 'due_at', 'terms_changed', 'issue_key', 'receiving_accounts_snapshot'])->all();
    }

    // ---- R1 ---------------------------------------------------------------------------------------------------------------------

    public function test_r1_reversal_before_any_renewal_invoice_reopens_the_same_invoice(): void
    {
        $this->bootScenario();
        $i1 = $this->issue();
        $frozen = $this->frozen($i1);
        [$i1, $p1] = $this->payAndVerify($i1);
        $this->assertSame('paid', $i1->status);
        $this->assertSame(500000, $this->collected());
        $this->assertSame('active', $this->state());
        $this->assertLedger('after verification');

        $this->reversePayment($p1, '2026-03-06 09:00:00');

        $i1->refresh();
        $this->assertSame('open', $i1->status, 'the obligation is unpaid again');
        $this->assertNull($i1->paid_at);
        $this->assertSame((string) $p1->id, (string) $i1->reversed_payment_id);
        $this->assertSame($frozen, $this->frozen($i1), 'purchased terms are immutable');
        $this->assertNotNull($this->periodOf($p1)->voided_at);
        $this->assertSame(0, $this->collected(), 'reversed money is never collected');
        $this->assertSame('grace', $this->state(), 'access is re-derived from the remaining coverage: none, so grace from the start (A-1)');
        $this->assertNull($this->issue('2026-03-29 09:00:00'), 'one open invoice: nothing else is issued while it is unpaid');
        $this->assertSame(1, SubscriptionInvoice::query()->count());
        $this->assertLedger('after reversal');
    }

    // ---- R2 ---------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: int|null}> the price of a scheduled new version (null = no plan change) */
    public static function renewalVariants(): array
    {
        return ['same price, same version' => [null], 'higher price, scheduled new version' => [650000], 'same price, scheduled new version' => [500000]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('renewalVariants')]
    public function test_r2_reversal_after_an_unpaid_renewal_was_issued_voids_the_renewal_and_reopens_the_original(?int $scheduledPrice): void
    {
        $this->bootScenario();
        $v2 = $scheduledPrice === null ? null : $this->scheduleV2('2026-04-05 09:00:00', $scheduledPrice);
        $i1 = $this->issue();
        [$i1, $p1] = $this->payAndVerify($i1);
        $frozen1 = $this->frozen($i1);

        $i2 = $this->issue('2026-03-29 09:00:00');
        $this->assertSame('renewal', $i2->kind);
        $this->assertSame((string) ($v2?->id ?? $this->v1->id), (string) $i2->plan_version_id, 'the renewal carries the scheduled version once its period reaches the effective start');
        $frozen2 = $this->frozen($i2);

        $this->reversePayment($p1, '2026-03-30 09:00:00');

        $i1->refresh();
        $i2->refresh();
        $this->assertSame('open', $i1->status);
        $this->assertSame($frozen1, $this->frozen($i1), 'the reopened invoice keeps its exact snapshot (and so the customer\'s consent)');
        $this->assertSame((string) $this->v1->id, (string) $i1->plan_version_id);
        $this->assertSame('void', $i2->status, 'the later invoice had no money attached: it is voided, never a stand-in');
        $this->assertNull($i2->void_by);
        $this->assertSame($frozen2, $this->frozen($i2), 'a voided invoice keeps its snapshot too');
        $this->assertSame(0, $this->collected());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.voided_superseded')->where('auditable_id', $i2->id)->count());
        $this->assertLedger('after reversal');

        // The scheduled change is neither lost nor applied twice: still pending, pointer still on the version the customer actually holds.
        $sub = $this->sub->fresh();
        $this->assertSame((string) $this->v1->id, (string) $sub->plan_version_id);
        $this->assertSame($v2?->id, $sub->scheduled_plan_version_id);

        // Consent is per invoice: the reopened invoice cannot be paid with the voided renewal's terms.
        if ($v2 !== null) {
            $this->assertRefused('SUBSCRIPTION_TERMS_CHANGED', fn () => $this->pay($i1, null, ['accepted_plan_version_id' => (string) $v2->id, 'accepted_amount_minor' => $scheduledPrice]));
        }
        $this->assertNull($this->issue('2026-03-31 09:00:00'));

        // Settling the reopened invoice buys exactly what that invoice sold, and the renewal is derived afresh from the new coverage.
        [, $p1b] = $this->payAndVerify($i1, '2026-03-31 10:00:00', 'TRX-REPAY-R2');
        $this->assertSame((string) $this->v1->id, (string) $this->periodOf($p1b)->plan_version_id);
        $this->assertSame('2026-03-31 10:00', $this->utc($this->periodOf($p1b)->starts_at));
        $this->assertSame('2026-04-30 10:00', $this->utc($this->periodOf($p1b)->ends_at), 'an unpaid gap is not credited: the period starts at verification, the anchor resets');
        $this->assertSame(500000, $this->collected());
        $fresh = $this->issue('2026-04-23 10:00:00');
        $this->assertNotNull($fresh);
        $this->assertSame('renewal', $fresh->kind);
        $this->assertSame('2026-04-30 10:00', $this->utc($fresh->expected_period_start));
        $this->assertSame((string) ($v2?->id ?? $this->v1->id), (string) $fresh->plan_version_id, 'a still-pending scheduled change applies to the NEXT renewal, once');
        $this->assertLedger('after settlement');
    }

    public function test_r2_the_reversal_response_and_audit_trail_name_every_invoice_it_touched(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $i2 = $this->issue('2026-03-29 09:00:00');
        $this->reversePayment($p1, '2026-03-30 09:00:00');

        $reopened = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.reopened_after_reversal')->sole();
        $this->assertSame([(string) $i2->id], $reopened->new_values['superseded_invoice_ids']);
        $this->assertSame((string) $p1->id, $reopened->new_values['reversed_payment_id']);
        $reversal = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_payment_reversed')->sole();
        $this->assertSame((string) $i1->id, (string) $reversal->new_values['open_invoice_id']);
    }

    // ---- R3 ---------------------------------------------------------------------------------------------------------------------

    public function test_r3_reversal_after_the_renewal_was_also_verified_leaves_a_gap_and_the_reopened_invoice_buys_the_next_month(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $i2 = $this->issue('2026-03-29 09:00:00');
        [$i2, $p2] = $this->payAndVerify($i2, '2026-03-30 09:00:00');
        $period2 = $this->periodOf($p2);
        $this->assertSame('2026-04-05 09:00', $this->utc($period2->starts_at), 'early renewal starts where period 1 ends');
        $this->assertSame('2026-05-05 09:00', $this->utc($period2->ends_at));
        $this->assertSame(1000000, $this->collected());
        $frozen2 = $this->frozen($i2);

        $this->reversePayment($p1, '2026-03-31 09:00:00');

        $this->assertSame('open', $i1->refresh()->status);
        $this->assertSame('paid', $i2->refresh()->status, 'the later invoice IS paid and stays paid: its money is intact');
        $this->assertSame($frozen2, $this->frozen($i2));
        $this->assertNull($period2->refresh()->voided_at, 'its coverage is untouched');
        $this->assertSame(500000, $this->collected(), 'only the still-valid payment is collected');
        $this->assertSame('expired', $this->state('2026-03-31 09:00:00'), 'period 1 was voided: the gap 5 Mar -> 5 Apr is uncovered');
        $this->assertSame('active', $this->state('2026-04-06 09:00:00'), 'the verified renewal covers 5 Apr -> 5 May');
        $this->assertLedger('after reversal');

        // Paying the reopened invoice buys a period AFTER the live coverage: no overlap, no credit for the gap.
        [, $p1b] = $this->payAndVerify($i1, '2026-04-01 09:00:00', 'TRX-REPAY-R3');
        $period = $this->periodOf($p1b);
        $this->assertSame('2026-05-05 09:00', $this->utc($period->starts_at));
        $this->assertSame('2026-06-05 09:00', $this->utc($period->ends_at));
        $this->assertSame(1000000, $this->collected());
        $this->assertCount(2, $this->livePeriods(), 'two live periods: the renewal and the repaid invoice, back to back');
        $this->assertLedger('after settlement');
    }

    // ---- R4 ---------------------------------------------------------------------------------------------------------------------

    public function test_r4_a_renewal_with_a_pending_payment_blocks_the_reversal_until_that_payment_is_decided(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $i2 = $this->issue('2026-03-29 09:00:00');
        $p2 = $this->pay($i2, 'TRX-PENDING-R4');
        $this->clock('2026-03-30 09:00:00');

        $this->assertRefused('SUBSCRIPTION_REVERSAL_BLOCKED', fn () => $this->reversePayment($p1));

        $this->assertSame('verified', $p1->refresh()->status);
        $this->assertNull($this->periodOf($p1)->voided_at);
        $this->assertSame('paid', $i1->refresh()->status);
        $this->assertSame('open', $i2->refresh()->status);
        $this->assertSame('pending_verification', $p2->refresh()->status);
        $this->assertSame(500000, $this->collected());
        $this->assertLedger('after the refused reversal');

        // Rejecting the pending payment unblocks it; the renewal then has no money and is superseded.
        app(\App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService::class)->reject((string) $p2->id, 'Not on the statement', (string) $this->verifier->id);
        $this->reversePayment($p1);
        $this->assertSame('open', $i1->refresh()->status);
        $this->assertSame('void', $i2->refresh()->status);
        $this->assertLedger('after the unblocked reversal');
    }

    public function test_r4_verifying_the_pending_renewal_first_turns_it_into_the_r3_case(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $i2 = $this->issue('2026-03-29 09:00:00');
        $p2 = $this->pay($i2, 'TRX-PENDING-R4B');
        $this->assertRefused('SUBSCRIPTION_REVERSAL_BLOCKED', fn () => $this->reversePayment($p1, '2026-03-30 09:00:00'));
        $this->verifyPayment($p2, '2026-03-30 10:00:00');
        $this->reversePayment($p1, '2026-03-30 11:00:00');
        $this->assertSame(['open', 'paid'], [$i1->refresh()->status, $i2->refresh()->status]);
        $this->assertLedger();
    }

    // ---- R5 ---------------------------------------------------------------------------------------------------------------------

    public function test_r5_a_reopened_invoice_paid_after_the_trial_starts_at_verification_resets_the_anchor_and_the_receipt_shows_it(): void
    {
        $this->bootScenario(trialEnds: '2026-03-12 09:00:00');
        $i1 = $this->issue();
        $this->assertSame('2026-03-12 09:00', $this->utc($i1->expected_period_start), 'the first coverage begins when the trial ends');
        [$i1, $p1] = $this->payAndVerify($i1);
        $this->assertSame('2026-03-12 09:00', $this->utc($this->periodOf($p1)->starts_at));
        $this->reversePayment($p1, '2026-03-20 09:00:00');                   // after the trial ended: nothing covers the restaurant any more
        $this->assertSame('open', $i1->refresh()->status);

        [$i1, $p1b] = $this->payAndVerify($i1, '2026-03-22 15:30:00', 'TRX-REPAY-R5');
        $period = $this->periodOf($p1b);
        $this->assertSame('2026-03-22 15:30', $this->utc($period->starts_at), 'late: the period starts at verification, not at the invoice\'s expected start');
        $this->assertSame('2026-04-22 15:30', $this->utc($period->ends_at));
        $this->assertSame(22, (int) $this->sub->fresh()->anchor_day, 'late payment: the anchor resets to the day of verification');
        $this->assertSame('2026-03-12 09:00', $this->utc($i1->expected_period_start), 'the invoice itself still says what it said');

        $receipt = app(SubscriptionDocumentService::class)->receiptViewData($i1, $p1b->refresh(), $period, $this->business)['receipt'];
        $this->assertStringContainsString('22 Mar 2026', $receipt['period_from'], 'the receipt shows the ACTUAL activated period');
        $this->assertStringContainsString('22 Apr 2026', $receipt['period_to']);
        $this->assertLedger();
    }

    public function test_r5_a_reopened_invoice_paid_again_inside_the_trial_keeps_the_trial_end_and_the_anchor(): void
    {
        $this->bootScenario(trialEnds: '2026-03-12 09:00:00');
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $this->reversePayment($p1, '2026-03-06 09:00:00');
        $this->assertSame('trialing', $this->state());

        [, $p1b] = $this->payAndVerify($i1, '2026-03-08 09:00:00', 'TRX-REPAY-R5B');
        $period = $this->periodOf($p1b);
        $this->assertSame('2026-03-12 09:00', $this->utc($period->starts_at), 'on time: the purchased days are kept and the period starts at the end of the trial');
        $this->assertSame('2026-04-12 09:00', $this->utc($period->ends_at));
        $this->assertSame(12, (int) $this->sub->fresh()->anchor_day);
        $this->assertLedger();
    }

    public function test_r5_the_reversed_transfer_can_never_be_used_again(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $this->reversePayment($p1, '2026-03-06 09:00:00');
        $this->assertRefused('PAYMENT_REFERENCE_ALREADY_CLAIMED', fn () => $this->pay($i1, (string) $p1->external_reference));
        $this->assertSame(1, SubscriptionPayment::query()->count());
    }

    // ---- R6 ---------------------------------------------------------------------------------------------------------------------

    public function test_r6_reversing_a_period_that_consumed_a_scheduled_change_keeps_the_pointer_and_neither_loses_nor_reapplies_it(): void
    {
        $this->bootScenario();
        $v2 = $this->scheduleV2('2026-04-05 09:00:00', 650000);
        [, $p1] = $this->payAndVerify($this->issue());
        $i2 = $this->issue('2026-03-29 09:00:00');
        $this->assertSame((string) $v2->id, (string) $i2->plan_version_id);
        $this->assertTrue((bool) $i2->terms_changed);
        [$i2, $p2] = $this->payAndVerify($i2, '2026-03-30 09:00:00');
        $sub = $this->sub->fresh();
        $this->assertSame([(string) $v2->id, null], [(string) $sub->plan_version_id, $sub->scheduled_plan_version_id], 'verification consumed the change');
        $frozen2 = $this->frozen($i2);

        $this->reversePayment($p2, '2026-04-01 09:00:00');

        $this->assertSame('open', $i2->refresh()->status);
        $this->assertSame($frozen2, $this->frozen($i2), 'the reopened invoice still carries the accepted new version and price');
        $sub = $this->sub->fresh();
        $this->assertSame([(string) $v2->id, null], [(string) $sub->plan_version_id, $sub->scheduled_plan_version_id], 'derived from the records: the pointer stays on the reopened invoice\'s version; nothing re-scheduled');
        $this->assertSame(0, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.plan_pointer_reconciled')->count(), 'nothing needed correcting');
        $this->assertSame((string) $this->v1->id, (string) $this->periodOf($p1)->plan_version_id, 'period 1 keeps the version it was bought on');

        [, $p2b] = $this->payAndVerify($i2, '2026-04-02 09:00:00', 'TRX-REPAY-R6');
        $this->assertSame((string) $v2->id, (string) $this->periodOf($p2b)->plan_version_id);
        $this->assertSame('2026-04-05 09:00', $this->utc($this->periodOf($p2b)->starts_at), 'still within period 1: the repaid renewal starts where it ends');
        $next = $this->issue('2026-04-28 09:00:00');
        $this->assertSame((string) $v2->id, (string) $next->plan_version_id, 'the next renewal is on the new version, applied once');
        $this->assertFalse((bool) $next->terms_changed, 'the customer already holds the new version');
        $this->assertLedger();
    }

    public function test_r6_a_pointer_that_disagrees_with_the_records_is_re_derived_not_rolled_back(): void
    {
        $this->bootScenario();
        $v2 = $this->scheduleV2('2026-04-05 09:00:00', 650000);
        [, $p1] = $this->payAndVerify($this->issue());
        [$i2, $p2] = $this->payAndVerify($this->issue('2026-03-29 09:00:00'), '2026-03-30 09:00:00');
        // Corrupt the pointer the way a naive rollback would (back to the old version): the reversal must repair it from the records.
        \Illuminate\Support\Facades\DB::table('business_subscriptions')->where('id', $this->sub->id)->update(['plan_version_id' => $this->v1->id]);

        $this->reversePayment($p2, '2026-04-01 09:00:00');

        $this->assertSame((string) $v2->id, (string) $this->sub->fresh()->plan_version_id, 'the reopened invoice (new version) is the latest record, so the pointer is derived from it');
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.plan_pointer_reconciled')->sole();
        $this->assertSame((string) $v2->id, $audit->new_values['plan_version_id']);
        $this->assertNotNull($p1->id);
    }

    // ---- R7 ---------------------------------------------------------------------------------------------------------------------

    public function test_r7_reversal_after_a_period_end_cancellation_ends_the_subscription_with_no_grace_and_the_reopened_invoice_cannot_activate(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        app(SubscriptionService::class)->cancelAtPeriodEnd((string) $this->sub->id, 'Customer is leaving', (string) $this->verifier->id, null, $this->clock('2026-03-10 09:00:00'));
        $this->assertSame('active', $this->state());

        $this->reversePayment($p1, '2026-03-11 09:00:00');

        $this->assertSame('open', $i1->refresh()->status, 'the invoice is unpaid whatever happened to the subscription');
        $this->assertSame('cancelled', $this->state(), 'a deliberate cancellation never gets grace (A-3), and the coverage that was cancelled is gone');
        $this->assertSame(0, $this->collected());

        // Paying it can buy nothing: the money becomes an audited exception instead of waiting forever.
        $late = $this->pay($i1, 'TRX-LATE-R7');
        $this->assertSame('rejected', $late->status);
        $this->assertSame('cannot_activate', $late->reject_reason);
        $exception = SubscriptionPaymentException::query()->sole();
        $this->assertSame(['payment_not_activatable', 500000, 'open', (string) $late->id, (string) $i1->id], [$exception->kind, $exception->amount_minor, $exception->status, $exception->related_payment_id, $exception->related_invoice_id]);
        $this->assertSame(0, $this->livePeriods()->count());
        $this->assertSame(0, $this->collected());
        $this->assertLedger();
    }

    public function test_r7_reversal_after_expiry_reopens_the_invoice_and_grace_is_re_derived_from_the_remaining_coverage(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $this->assertSame('grace', $this->state('2026-04-06 09:00:00'), 'before the reversal the period end gives 72 hours of grace');

        $this->reversePayment($p1, '2026-04-06 09:00:00');

        $this->assertSame('open', $i1->refresh()->status);
        $this->assertSame('expired', $this->state('2026-04-06 09:00:00'), 'with period 1 voided nothing was paid: grace ran from the start of the subscription and is over');
        $this->assertSame('expired', $this->state('2026-04-20 09:00:00'));

        [, $p1b] = $this->payAndVerify($i1, '2026-04-21 09:00:00', 'TRX-REPAY-R7');
        $this->assertSame('2026-04-21 09:00', $this->utc($this->periodOf($p1b)->starts_at));
        $this->assertSame('active', $this->state('2026-04-22 09:00:00'));
        $this->assertLedger();
    }

    // ---- R8 ---------------------------------------------------------------------------------------------------------------------

    public function test_r8_a_repeated_reversal_changes_nothing_and_audits_once(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $this->issue('2026-03-29 09:00:00');
        $this->reversePayment($p1, '2026-03-30 09:00:00');
        $snapshot = [SubscriptionInvoice::query()->orderBy('invoice_number')->pluck('status', 'invoice_number')->all(), CommercialAuditRecord::withoutGlobalScopes()->count()];

        $again = $this->reversePayment($p1, '2026-03-30 10:00:00', 'second click');

        $this->assertSame('reversed', $again->status);
        $this->assertSame($snapshot, [SubscriptionInvoice::query()->orderBy('invoice_number')->pluck('status', 'invoice_number')->all(), CommercialAuditRecord::withoutGlobalScopes()->count()]);
        $this->assertSame('Bank recalled the transfer', $p1->refresh()->reverse_reason);
        $this->assertLedger();
    }

    public function test_r8_a_reversed_payment_cannot_be_verified_or_rejected_and_a_pending_one_cannot_be_reversed(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $this->reversePayment($p1, '2026-03-06 09:00:00');
        $this->assertRefused('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', fn () => $this->verifyPayment($p1));
        $this->assertRefused('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', fn () => app(\App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService::class)->reject((string) $p1->id, 'x', (string) $this->verifier->id));
        $pending = $this->pay($i1, 'TRX-PENDING-R8');
        $this->assertRefused('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', fn () => $this->reversePayment($pending));
    }
}
