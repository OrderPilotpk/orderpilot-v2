<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Transitions\CommercialModelHistoryWriter;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Domain\CommercialBilling\Transitions\PendingTransitionGuard;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Founder decisions 1 and 2: an owner-confirmed monthly -> PAYG request survives a TEMPORARY blocker at the boundary (no renewal invoice,
 * no access added, re-checked on a bounded cadence), a stale scheduled row is recovered after the grace (executed if eligible, otherwise
 * blocked so renewal invoicing resumes exactly once), and an unused unpaid reactivation invoice never traps the customer: it is closed
 * (existing audited cancellation void) when the transition executes, and never when a payment is pending or verified.
 * Timeline: t0 = 2027-02-10 09:00, boundary = 02-11 09:00, stale after boundary + 72 h grace = 02-14 09:00.
 */
class ScheduledTransitionRecoveryTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    private ModelTransitionService $service;

    private string $admin;

    private const BOUNDARY_PLUS_30M = '2027-02-11 09:30:00';

    private const PAST_STALE = '2027-02-14 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze();
        $this->enable();
        $this->service = app(ModelTransitionService::class);
        $this->admin = (string) $this->admin()->id;
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function scheduled(): array
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->service->schedule($b->id, $this->admin, 'Leaving at the end of the paid period', 'rk', 'payg_terms')['transition'];

        return [$b, $sub, $row];
    }

    private function audits(string $action): int
    {
        return CommercialAuditRecord::withoutGlobalScopes()->where('action', $action)->count();
    }

    private function model(string $businessId): string
    {
        return app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($businessId);
    }

    private function finishOrders(): void
    {
        DB::table('restaurant_orders')->update(['status' => 'cancelled']);
    }

    public function test_a_temporary_blocker_at_the_boundary_keeps_the_request_scheduled_without_invoicing_or_extra_access(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::BOUNDARY_PLUS_30M);
        $this->makeOrder($b, ['status' => 'preparing']);

        $summary = $this->service->executeDue();

        $this->assertSame(1, $summary['due']);
        $this->assertSame(0, $summary['blocked'] + $summary['executed'] + $summary['failed']);
        $row = $row->fresh();
        $this->assertSame(Transition::STATUS_SCHEDULED, $row->status, 'the confirmed intent is kept');
        $this->assertSame(['IN_PROGRESS_ORDERS'], array_column($row->blocked_reasons, 'code'));
        $this->assertSame(1, $row->block_attempts);
        $this->assertSame(1, $this->audits('billing_model.transition_deferred'));
        $this->assertSame(0, $this->audits('billing_model.transition_blocked'));
        $this->assertNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0), 'no monthly invoice for the period being left');
        $this->assertSame(0, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame(1, $sub->fresh()->periods()->count(), 'no access beyond what was paid');
        $this->assertSame('monthly_subscription', $this->model($b->id));
    }

    public function test_the_deferred_request_is_rechecked_on_the_cadence_and_runs_once_the_blocker_clears_without_ever_invoicing(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::BOUNDARY_PLUS_30M);
        $order = $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();

        $this->assertSame(0, $this->service->executeDue()['due'], 'not again inside the cadence');
        $this->assertSame(Transition::STATUS_SCHEDULED, $this->service->execute($row->id, $this->t0, null, false, null, null)->status);
        $this->assertSame(1, $row->fresh()->block_attempts, 'a direct run inside the cadence is a no-op too');

        $this->advanceTo('2027-02-11 09:46:00');                                          // 16 minutes later: still blocked
        $this->assertSame(1, $this->service->executeDue()['due']);
        $this->assertSame(2, $row->fresh()->block_attempts);
        $this->assertSame(Transition::STATUS_SCHEDULED, $row->fresh()->status);
        $this->assertSame(1, $this->audits('billing_model.transition_deferred'), 'one audit record for the deferral, not one per attempt');

        DB::table('restaurant_orders')->where('id', $order->id)->update(['status' => 'completed', 'completed_at' => $this->t0->subDay()]);
        $this->advanceTo('2027-02-11 10:05:00');
        $this->assertSame(1, $this->service->executeDue()['executed']);

        $this->assertSame(Transition::STATUS_EXECUTED, $row->fresh()->status);
        $this->assertSame('payg', $this->model($b->id));
        $this->assertSame(0, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count(), 'the customer never had to buy another monthly period');
        $this->assertNull($sub->fresh()->current_guard);
    }

    public function test_a_structural_blocker_blocks_at_once_and_restores_invoicing(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::BOUNDARY_PLUS_30M);
        \App\Models\SubscriptionPaymentException::query()->create(['business_id' => $b->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 100, 'reference_key' => 'bank_transfer:EX9', 'status' => 'open', 'reason' => 'x', 'created_by_id' => $this->admin]);

        $this->assertSame(1, $this->service->executeDue()['blocked']);
        $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status);
        $this->assertSame(0, $this->audits('billing_model.transition_stale_recovered'), 'not stale: it was blocked for a structural reason');
        $this->assertNotNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0), 'renewal behaviour restored');
    }

    public function test_a_stale_scheduled_request_that_still_cannot_run_is_blocked_with_an_alarm_and_invoicing_resumes_exactly_once(): void
    {
        Log::spy();
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::BOUNDARY_PLUS_30M);
        $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();
        $this->assertFalse(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0) !== null, 'still suppressed inside the grace');

        $this->advanceTo(self::PAST_STALE);
        $summary = $this->service->executeDue();

        $this->assertSame(1, $summary['blocked']);
        $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status);
        $this->assertSame(1, $this->audits('billing_model.transition_stale_recovered'));
        $this->assertSame(1, $this->audits('billing_model.transition_blocked'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === 'billing_model.transition_stale')->once();
        $invoices = app(SubscriptionInvoiceService::class);
        $first = $invoices->issueDue($sub->id, $this->t0);
        $this->assertNotNull($first, 'renewal behaviour restored');
        $this->assertSame('reactivation', $first->kind);
        $this->assertNull($invoices->issueDue($sub->id, $this->t0), 'exactly once');
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame(1, $sub->fresh()->periods()->count(), 'still no free access');
    }

    public function test_two_recovery_runs_at_the_stale_moment_recover_once(): void
    {
        [$b, , $row] = $this->scheduled();
        $this->advanceTo(self::PAST_STALE);
        $this->makeOrder($b, ['status' => 'preparing']);

        $a = $this->service->execute($row->id, $this->t0, null, false, null, null);
        $c = $this->service->execute($row->id, $this->t0, null, false, null, null);

        $this->assertSame(Transition::STATUS_BLOCKED, $a->status);
        $this->assertSame(Transition::STATUS_BLOCKED, $c->status);
        $this->assertSame(1, $this->audits('billing_model.transition_stale_recovered'));
        $this->assertSame(1, $this->audits('billing_model.transition_blocked'));
        $this->assertSame(1, $row->fresh()->block_attempts);
    }

    public function test_the_suppression_is_time_bounded_even_if_the_executor_never_runs_and_the_unused_reactivation_invoice_is_closed_when_it_finally_runs(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo('2027-02-13 09:00:00');                                          // inside the grace
        $this->assertTrue(PendingTransitionGuard::suppressesInvoicing($b->id, $this->t0));
        $this->assertNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0));

        $this->advanceTo(self::PAST_STALE);                                              // the executor never ran
        $this->assertFalse(PendingTransitionGuard::suppressesInvoicing($b->id, $this->t0), 'a stale scheduled row no longer suppresses');
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0);
        $this->assertNotNull($invoice);
        $this->assertNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0), 'one invoice');
        $this->assertSame(Transition::STATUS_SCHEDULED, $row->fresh()->status);

        $summary = $this->service->executeDue();

        $this->assertSame(1, $summary['executed']);
        $this->assertSame('payg', $this->model($b->id));
        $invoice = $invoice->fresh();
        $this->assertSame('void', $invoice->status, 'the unused, unpaid reactivation invoice does not trap the customer');
        $this->assertNull($invoice->void_by, 'closed by the system through the existing cancellation void');
        $this->assertSame(1, $this->audits('subscription_invoice.voided'));
        $this->assertSame([(string) $invoice->id], $row->fresh()->result['closed_invoice_ids']);
        $this->assertNull($sub->fresh()->current_guard);
        $this->assertSame(1, $sub->fresh()->periods()->count(), 'no coverage was added');
    }

    public function test_a_reactivation_invoice_with_a_pending_payment_is_never_closed_and_the_transition_stays_blocked(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::PAST_STALE);
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0);
        $payment = SubscriptionPayment::create([
            'business_id' => $b->id, 'subscription_invoice_id' => $invoice->id, 'amount_minor' => (int) $invoice->amount_minor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'RP1', 'reference_key' => 'bank_transfer:RP1',
            'status' => SubscriptionPayment::PENDING, 'accepted_plan_version_id' => $invoice->plan_version_id, 'accepted_amount_minor' => (int) $invoice->amount_minor, 'accepted_at' => now(), 'submitted_by_id' => (string) Str::uuid(), 'submitted_at' => now(), 'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->assertSame(1, $this->service->executeDue()['blocked']);

        $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status);
        $this->assertSame('open', $invoice->fresh()->status, 'the invoice with a pending payment is untouched');
        $this->assertSame(SubscriptionPayment::PENDING, $payment->fresh()->status);
        $this->assertSame(0, $this->audits('subscription_invoice.voided'));
        $this->assertSame('monthly_subscription', $this->model($b->id));
    }

    public function test_an_open_invoice_that_is_not_an_unused_reactivation_invoice_is_never_closed(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $renewal = SubscriptionInvoice::create([
            'invoice_number' => 'OPS-T-'.Str::upper(Str::random(8)), 'business_id' => $b->id, 'subscription_id' => $sub->id, 'plan_version_id' => $sub->plan_version_id, 'plan_snapshot' => ['name' => 'x'],
            'amount_minor' => 500000, 'currency' => 'PKR', 'kind' => 'renewal', 'expected_period_start' => $this->t0->addDays(1), 'issued_at' => $this->t0, 'due_at' => $this->t0->addDays(5), 'status' => 'open', 'issue_key' => 'ik-'.Str::random(6),
        ]);
        $this->advanceTo(self::BOUNDARY_PLUS_30M);

        $this->assertSame(1, $this->service->executeDue()['blocked']);

        $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status);
        $this->assertSame('open', $renewal->fresh()->status);
    }

    public function test_a_blocked_row_is_rechecked_automatically_and_runs_when_the_blocker_clears_closing_the_unused_reactivation_invoice(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::PAST_STALE);
        $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();
        $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status);
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0);
        $this->assertNotNull($invoice, 'blocked: invoicing resumed');
        $this->assertSame(0, $this->service->executeDue()['due'], 'not again inside the cadence');

        $this->advanceTo('2027-02-14 10:20:00');                                          // still blocked (an order and an open invoice): a quiet re-check
        $this->assertSame(1, $this->service->executeDue()['blocked']);
        $this->assertSame(2, $row->fresh()->block_attempts);
        $this->assertSame(1, $this->audits('billing_model.transition_blocked'), 'no audit record per automatic attempt');
        $this->assertSame('open', $invoice->fresh()->status, 'an order in progress is another blocker: nothing is closed');

        $this->finishOrders();
        $this->advanceTo('2027-02-14 10:40:00');
        $this->assertSame(1, $this->service->executeDue()['executed']);

        $this->assertSame(Transition::STATUS_EXECUTED, $row->fresh()->status);
        $this->assertSame('payg', $this->model($b->id));
        $this->assertSame('void', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->void_by);
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count(), 'no second invoice');
    }

    public function test_a_failed_row_restores_invoicing_once_and_is_left_for_a_superadmin(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::BOUNDARY_PLUS_30M);
        $this->mock(CommercialModelHistoryWriter::class, fn ($m) => $m->shouldReceive('append')->andThrow(new \RuntimeException('disk full')));

        $this->assertSame(1, app(ModelTransitionService::class)->executeDue()['failed']);

        $this->assertSame(Transition::STATUS_FAILED, $row->fresh()->status);
        $this->assertFalse(PendingTransitionGuard::suppressesInvoicing($b->id, $this->t0));
        $invoices = app(SubscriptionInvoiceService::class);
        $this->assertNotNull($invoices->issueDue($sub->id, $this->t0));
        $this->assertNull($invoices->issueDue($sub->id, $this->t0));
        $this->advanceTo('2027-02-11 12:00:00');
        $this->assertSame(0, app(ModelTransitionService::class)->executeDue()['due'], 'failed rows are never retried automatically');
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
    }

    public function test_an_invoice_count_mismatch_while_closing_blocks_the_row_with_no_partial_void_and_recovers_on_the_next_check(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::PAST_STALE);
        $real = app(SubscriptionInvoiceService::class);
        $invoice = $real->issueDue($sub->id, $this->t0);
        $this->assertNotNull($invoice);
        // The void runs (and is then rolled back with the savepoint) but reports fewer closed invoices than were to be released.
        $this->mock(SubscriptionInvoiceService::class, fn ($m) => $m->shouldReceive('voidOpenInvoicesForCancellation')->andReturnUsing(function (...$args) use ($real) {
            $real->voidOpenInvoicesForCancellation(...$args);

            return [];
        }));

        $summary = $this->service->executeDue();

        $this->assertSame(0, $summary['failed']);
        $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status, 'recoverable: blocked (re-checked automatically), not failed for a SuperAdmin');
        $this->assertSame('open', $invoice->fresh()->status, 'no partial void: the savepoint rolled it back');
        $this->assertSame('monthly_subscription', $this->model($b->id));
        $this->assertSame(1, $this->audits('billing_model.transition_blocked'));
        $this->assertSame(0, $this->audits('billing_model.transition_failed'));
        $this->assertSame(0, $this->audits('subscription_invoice.voided'));
        $codes = array_column($row->fresh()->blocked_reasons, 'code');
        $this->assertContains('RELEASABLE_INVOICE_MISMATCH', $codes);
        $this->assertContains('OPEN_SUBSCRIPTION_INVOICE', $codes);

        $this->app->instance(SubscriptionInvoiceService::class, $real);
        $this->advanceTo('2027-02-14 10:20:00');
        $this->assertSame(1, $this->service->executeDue()['executed'], 'the automatic re-check completes it');
        $this->assertSame('void', $invoice->fresh()->status);
        $this->assertSame('payg', $this->model($b->id));
    }

    public function test_a_structural_blocker_tells_the_superadmin_the_code_and_the_next_action_in_the_row_the_audit_and_the_api(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::BOUNDARY_PLUS_30M);
        \App\Models\SubscriptionPaymentException::query()->create(['business_id' => $b->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 100, 'reference_key' => 'bank_transfer:EX8', 'status' => 'open', 'reason' => 'x', 'created_by_id' => $this->admin]);

        $this->service->executeDue();

        $row = $row->fresh();
        $this->assertSame(Transition::STATUS_BLOCKED, $row->status);
        $this->assertSame('OPEN_PAYMENT_EXCEPTION', $row->blocked_reasons[0]['code']);
        $this->assertStringContainsString('Resolve the open subscription payment exception', $row->blocked_reasons[0]['next_action']);
        $this->assertStringContainsString('[OPEN_PAYMENT_EXCEPTION] Resolve the open subscription payment exception', $row->recovery_notes);
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'billing_model.transition_blocked')->firstOrFail();
        $this->assertContains('OPEN_PAYMENT_EXCEPTION', $audit->new_values['blockers']);

        $api = $this->actingAs(\App\Models\User::find($this->admin))->getJson("/api/v1/superadmin/billing-model/businesses/{$b->id}/history")->assertOk();
        $api->assertJsonPath('data.pending.blocked_reasons.0.code', 'OPEN_PAYMENT_EXCEPTION')
            ->assertJsonPath('data.pending.recovery.blockers.0.code', 'OPEN_PAYMENT_EXCEPTION');
        $this->assertStringContainsString('payment exception', $api->json('data.pending.recovery.blockers.0.next_action'));
        $this->assertStringContainsString('OPEN_PAYMENT_EXCEPTION', $api->json('data.pending.recovery_notes'));
    }

    public function test_cancelling_a_deferred_request_restores_invoicing_exactly_once(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::BOUNDARY_PLUS_30M);
        $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();
        $this->assertNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0));

        $this->service->cancel($row->id, $this->admin, 'Customer keeps the monthly plan');

        $invoices = app(SubscriptionInvoiceService::class);
        $first = $invoices->issueDue($sub->id, $this->t0);
        $this->assertNotNull($first);
        $this->assertNull($invoices->issueDue($sub->id, $this->t0));
        $this->assertSame(1, SubscriptionInvoice::query()->where('issue_key', $first->issue_key)->count());
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame('monthly_subscription', $this->model($b->id));
    }

    public function test_a_deferred_row_whose_coverage_was_extended_meanwhile_is_superseded_and_never_executes(): void
    {
        [$b, $sub, $row] = $this->scheduled();
        $this->advanceTo(self::BOUNDARY_PLUS_30M);
        $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();
        $this->coverage($sub->fresh(), $this->t0->subMinutes(30), $this->t0->addDays(30));        // a payment for the next period was verified

        $this->advanceTo('2027-02-11 09:50:00');
        $this->assertSame(1, $this->service->executeDue()['superseded']);
        $this->assertSame('coverage_extended', $row->fresh()->supersede_reason);
        $this->assertSame('monthly_subscription', $this->model($b->id));
    }
}
