<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Domain\CommercialBilling\Transitions\CommercialModelHistoryWriter;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Domain\CommercialBilling\Transitions\TransitionException;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialNotificationEvent;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Scheduled monthly -> PAYG: lifecycle, executor, blocked recovery, cancel, reschedule, supersede, renewal skipping (MT-4..MT-6). */
class ScheduledTransitionTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    private ModelTransitionService $service;

    private string $admin;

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

    private function schedule(string $businessId, string $key = 'sk'): Transition
    {
        return $this->service->schedule($businessId, $this->admin, 'Leaving at the end of the paid period', $key, 'payg_terms')['transition'];
    }

    private function refused(string $code, callable $fn): TransitionException|SubscriptionException
    {
        try {
            $fn();
        } catch (TransitionException|SubscriptionException $e) {
            $this->assertSame($code, $e->errorCode);

            return $e;
        }
        $this->fail("expected {$code}");
    }

    public function test_scheduling_uses_the_end_of_the_paid_period_and_is_idempotent_and_audited(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $row = $this->schedule($b->id);

        $this->assertSame(Transition::STATUS_SCHEDULED, $row->status);
        $this->assertSame('scheduled', $row->kind);
        $this->assertSame($this->t0->addDays(10)->toDateTimeString(), $row->effective_at->utc()->toDateTimeString(), 'MT-4: the end of the latest paid period, not a chosen date');
        $this->assertSame('payg_terms', $row->pricing_choice);
        $this->assertSame(0, (int) $row->lock_version);
        $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($b->id), 'scheduling changes no model');
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $b->id)->count(), 'the history is untouched until execution');
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'billing_model.transition_scheduled')->count());

        $again = $this->service->schedule($b->id, $this->admin, 'Leaving at the end of the paid period', 'sk', 'payg_terms');
        $this->assertTrue($again['replayed']);
        $this->assertSame(1, Transition::query()->count());
    }

    public function test_a_second_schedule_and_an_immediate_switch_are_refused_while_one_is_pending(): void
    {
        [$b] = $this->monthlyWithPeriod();
        $this->schedule($b->id);
        $e = $this->refused('COMMERCIAL_MODEL_NOT_READY', fn () => $this->service->schedule($b->id, $this->admin, 'A second schedule', 'sk2', 'payg_terms'));
        $this->assertContains('TRANSITION_PENDING', array_column($e->details['blockers'], 'code'));
        $this->refused('COMMERCIAL_MODEL_TRANSITION_PENDING', fn () => $this->service->switchNow($b->id, 'payg', $this->admin, 'Switch right now', 'k', null, 'payg_terms'));
    }

    public function test_mt5_subscription_commands_are_refused_while_a_transition_is_pending(): void
    {
        [$b, $sub, $version] = $this->monthlyWithPeriod();
        $other = $this->publishedVersion();
        $this->schedule($b->id);
        $subs = app(SubscriptionService::class);

        $this->refused('COMMERCIAL_MODEL_TRANSITION_PENDING', fn () => $subs->cancelAtPeriodEnd($sub->id, 'customer asked', $this->admin));
        $this->refused('COMMERCIAL_MODEL_TRANSITION_PENDING', fn () => $subs->cancelImmediately($sub->id, 'customer asked', $this->admin));
        $this->refused('COMMERCIAL_MODEL_TRANSITION_PENDING', fn () => $subs->grantComplimentary($sub->id, 1, 'goodwill month', $this->admin));
        $this->refused('COMMERCIAL_MODEL_TRANSITION_PENDING', fn () => $subs->schedulePlanChange($sub->id, $other->id, $this->t0->addDays(40), 'plan assignment', $this->admin, 'consent-1'));
        $this->assertNull($sub->fresh()->cancelled_at);
    }

    public function test_those_commands_work_again_after_the_transition_is_cancelled(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod();
        $row = $this->schedule($b->id);
        $this->service->cancel($row->id, $this->admin, 'Customer changed their mind');
        $cancelled = app(SubscriptionService::class)->cancelAtPeriodEnd($sub->id, 'customer asked later', $this->admin);
        $this->assertTrue($cancelled->cancel_at_period_end);
    }

    public function test_mt6_no_renewal_invoice_is_issued_for_a_boundary_with_a_pending_transition(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $invoices = app(SubscriptionInvoiceService::class);
        $inLeadWindow = $this->t0->addDays(5);                                        // 7 days before the boundary starts at t0+3d

        $row = $this->schedule($b->id);
        $this->assertNull($invoices->issueDue($sub->id, $inLeadWindow), 'skipped while scheduled');
        $this->assertNull($invoices->issueDue($sub->id, $this->t0->addDays(11)), 'and still after the boundary while the transition is pending');
        $this->assertSame(0, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());

        $this->service->cancel($row->id, $this->admin, 'Customer stays on monthly');
        $this->assertNotNull($invoices->issueDue($sub->id, $inLeadWindow), 'invoicing resumes once the transition is cancelled');
    }

    public function test_scheduling_is_refused_while_an_invoice_for_the_boundary_is_open(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $this->advanceTo('2027-02-15 09:00:00');                                          // inside the 7-day lead window
        $this->assertNotNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0));
        $e = $this->refused('COMMERCIAL_MODEL_NOT_READY', fn () => $this->service->schedule($b->id, $this->admin, 'Leave at boundary', 'k', 'payg_terms'));
        $this->assertContains('OPEN_SUBSCRIPTION_INVOICE', array_column($e->details['blockers'], 'code'));
        $this->assertSame(0, Transition::query()->count());
    }

    public function test_execution_waits_for_the_boundary_then_switches_once_and_double_execution_is_a_noop(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $row = $this->schedule($b->id);

        $this->assertSame(0, $this->service->executeDue($this->t0->addDays(9))['due'], 'not due before the paid period ends');
        $this->advanceTo('2027-02-20 09:00:30');
        $first = $this->service->executeDue();
        $this->assertSame(1, $first['executed']);
        $second = $this->service->executeDue();
        $this->assertSame(0, $second['due'], 'an executed row is never picked again');
        $this->assertSame(Transition::STATUS_EXECUTED, $this->service->execute($row->id, CarbonImmutable::now(), null, false, null, null)->status, 'a direct second execution is a no-op');

        $row = $row->fresh();
        $this->assertSame(Transition::STATUS_EXECUTED, $row->status);
        $this->assertSame('payg', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($b->id));
        $history = BusinessCommercialModel::query()->where('business_id', $b->id)->orderByDesc('sequence')->first();
        $this->assertSame('payg', $history->model);
        $this->assertSame($this->t0->toDateTimeString(), $history->effective_from->utc()->toDateTimeString(), 'the real execution time, not the boundary');
        $this->assertSame($row->id, $history->source_transition_id);
        $this->assertNull($sub->fresh()->current_guard, 'the subscription is closed');
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $b->id)->where('model', 'payg')->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'billing_model.transition_executed')->count());
        $this->assertSame(0, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count(), 'no renewal invoice was ever generated');
    }

    public function test_the_executor_leaves_rows_scheduled_while_transitions_or_servicing_are_off(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->advanceTo('2027-02-12 09:00:00');
        $this->enable(false, true);
        $this->assertTrue($this->service->executeDue()['disabled']);
        $this->enable(true, false);
        $this->assertTrue($this->service->executeDue()['disabled']);
        $this->assertSame(Transition::STATUS_SCHEDULED, $row->fresh()->status);
        $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($b->id));
        $this->artisan('commercial:execute-transitions')->assertSuccessful();
        $this->enable();
        $this->artisan('commercial:execute-transitions')->assertSuccessful();
        $this->assertSame(Transition::STATUS_EXECUTED, $row->fresh()->status, 'the command runs the due row once enabled');
    }

    public function test_a_blocked_transition_records_every_reason_raises_a_superadmin_event_and_is_never_retried_automatically(): void
    {
        config(['commercial_billing.monthly.notices_mode' => 'observe']);
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->advanceTo('2027-02-14 10:00:00');  // past the stale deadline (effective + 72 h grace): see the deferral tests
        $this->makeOrder($b, ['status' => 'preparing']);
        $this->enable();
        Event::fake([SubscriptionLifecycleEvent::class]);

        $summary = $this->service->executeDue();

        $this->assertSame(1, $summary['blocked']);
        $row = $row->fresh();
        $this->assertSame(Transition::STATUS_BLOCKED, $row->status);
        $this->assertSame(['IN_PROGRESS_ORDERS'], array_column($row->blocked_reasons, 'code'));
        $this->assertSame(1, $row->block_attempts);
        $this->assertNotNull($row->blocked_at);
        $this->assertNotEmpty($row->recovery_notes);
        $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($b->id), 'never half-switched');
        $this->assertSame(1, BusinessSubscription::query()->where('business_id', $b->id)->where('current_guard', 'current')->count());
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $b->id)->count());
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::MODEL_TRANSITION_BLOCKED && $e->entityId === $row->id);
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'billing_model.transition_blocked')->count());

        $again = $this->service->executeDue();
        $this->assertSame(0, $again['due'], 'no automatic retry');
        $this->assertSame(1, $row->fresh()->block_attempts);
    }

    public function test_the_blocked_event_lands_in_the_outbox_for_the_superadmin_audience_with_delivery_disabled(): void
    {
        config(['commercial_billing.monthly.notices_mode' => 'observe']);
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->advanceTo('2027-02-14 10:00:00');  // past the stale deadline (effective + 72 h grace): see the deferral tests
        $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();

        $event = CommercialNotificationEvent::query()->where('kind', SubscriptionLifecycleEvent::MODEL_TRANSITION_BLOCKED)->sole();
        $this->assertSame('superadmin', $event->facts['audience']);
        $this->assertSame($row->id, $event->facts['entity_id']);
        $this->assertSame('IN_PROGRESS_ORDERS', $event->facts['blocker_codes']);
        $this->assertNull(\Illuminate\Support\Facades\DB::table('commercial_notification_deliveries')->where('event_id', $event->id)->value('next_attempt_at'), 'delivery stays disabled');
    }

    public function test_recovery_retry_after_the_blockers_are_resolved_executes_and_a_second_retry_is_idempotent(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->advanceTo('2027-02-14 10:00:00');  // past the stale deadline (effective + 72 h grace): see the deferral tests
        $order = $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();
        $blocked = $row->fresh();

        $still = $this->service->retry($blocked->id, $this->admin, 'Trying again', (int) $blocked->lock_version);
        $this->assertSame(Transition::STATUS_BLOCKED, $still->status, 'blockers remain: it stays blocked');
        $this->assertSame(2, $still->block_attempts);

        \Illuminate\Support\Facades\DB::table('restaurant_orders')->where('id', $order->id)->update(['status' => 'completed', 'completed_at' => $this->t0->subDay()]);
        $done = $this->service->retry($row->id, $this->admin, 'Order finished, retrying', (int) $still->lock_version);

        $this->assertSame(Transition::STATUS_EXECUTED, $done->status);
        $this->assertSame($this->admin, $done->executed_by_id);
        $this->assertSame('payg', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($b->id));
        $this->assertSame($done->id, $this->service->retry($row->id, $this->admin, null)->id, 'idempotent');
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $b->id)->where('model', 'payg')->count());
    }

    public function test_retry_with_a_stale_lock_version_is_refused(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->advanceTo('2027-02-14 10:00:00');  // past the stale deadline (effective + 72 h grace): see the deferral tests
        $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();
        $this->refused('COMMERCIAL_MODEL_TRANSITION_VERSION_CONFLICT', fn () => $this->service->retry($row->id, $this->admin, null, 0));
    }

    public function test_blocked_with_a_lapsed_subscription_explains_the_recovery_and_is_invoiced_once_not_suppressed(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->advanceTo('2027-02-14 10:00:00');                                          // the paid period ended yesterday; no renewal invoice was generated  // past the stale deadline (effective + 72 h grace): see the deferral tests
        $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();
        $blocked = $row->fresh();
        $this->assertStringContainsString('lapsed', $blocked->recovery_notes);

        $plan = $this->service->recoveryPlan($blocked);
        $this->assertTrue($plan['subscription_lapsed']);
        $actions = collect($plan['actions'])->keyBy('action');
        $this->assertFalse($actions['retry']['available'], 'not while an order is in progress');
        $this->assertFalse($actions['reschedule']['available'], 'there is no later boundary: the period already ended');
        $this->assertTrue($actions['cancel']['available']);
        $this->assertTrue($actions['switch_now']['available']);
        $this->refused('COMMERCIAL_MODEL_RESCHEDULE_NOT_APPLICABLE', fn () => $this->service->reschedule($row->id, $this->admin, 'Try a later date', 'rk'));

        // Founder decision: a BLOCKED transition is not confirmed, so it no longer suppresses invoicing: the lapsed period is billed once.
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0);
        $this->assertNotNull($invoice, 'a blocked transition does not suppress invoicing: the lapsed subscription is invoiced');
        $this->assertSame('reactivation', $invoice->kind);
        $this->assertNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0), 'one open invoice: never a duplicate');
        $cancelled = $this->service->cancel($row->id, $this->admin, 'Keep the restaurant monthly');
        $this->assertSame(Transition::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame('open', $invoice->fresh()->status, 'cancelling never voids an invoice that was issued');
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame($cancelled->id, $this->service->cancel($row->id, $this->admin, 'Keep the restaurant monthly')->id, 'cancel is idempotent');
    }

    public function test_immediate_switch_fallback_cancels_a_blocked_transition_in_one_step_but_not_a_scheduled_one(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->refused('COMMERCIAL_MODEL_TRANSITION_NOT_BLOCKED', fn () => $this->service->switchNow($b->id, 'payg', $this->admin, 'Switch now please', 'k0', null, 'payg_terms', $row->id));
        $this->advanceTo('2027-02-14 10:00:00');  // past the stale deadline (effective + 72 h grace): see the deferral tests
        $order = $this->makeOrder($b, ['status' => 'preparing']);
        $this->service->executeDue();
        $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status);
        $this->refused('COMMERCIAL_MODEL_NOT_READY', fn () => $this->service->switchNow($b->id, 'payg', $this->admin, 'Switch now please', 'k1', null, 'payg_terms', $row->id));
        $this->assertSame(Transition::STATUS_BLOCKED, $row->fresh()->status, 'a refused fallback rolls the cancel back too');

        \Illuminate\Support\Facades\DB::table('restaurant_orders')->where('id', $order->id)->update(['status' => 'cancelled']);
        $result = $this->service->switchNow($b->id, 'payg', $this->admin, 'Switch now please', 'k2', null, 'payg_terms', $row->id);
        $this->assertSame(Transition::STATUS_EXECUTED, $result['transition']->status);
        $this->assertSame(Transition::STATUS_CANCELLED, $row->fresh()->status);
        $this->assertSame('payg', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($b->id));
    }

    public function test_reschedule_keeps_the_old_row_and_points_both_ways(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $old = $this->schedule($b->id);
        $this->refused('COMMERCIAL_MODEL_RESCHEDULE_NOOP', fn () => $this->service->reschedule($old->id, $this->admin, 'Nothing changed', 'rk0'));

        // The paid period was extended (for example a late payment was verified): the boundary moved.
        $this->coverage($sub->fresh(), $this->t0->addDays(10), $this->t0->addDays(40));
        $new = $this->service->reschedule($old->id, $this->admin, 'Coverage was extended', 'rk1')['transition'];

        $this->assertSame(Transition::STATUS_SCHEDULED, $new->status);
        $this->assertSame($this->t0->addDays(40)->toDateTimeString(), $new->effective_at->utc()->toDateTimeString());
        $this->assertSame($old->id, $new->previous_transition_id);
        $oldNow = $old->fresh();
        $this->assertSame(Transition::STATUS_SUPERSEDED, $oldNow->status);
        $this->assertSame('rescheduled', $oldNow->supersede_reason);
        $this->assertSame($new->id, $oldNow->replaced_by_id);
        $this->assertSame(1, Transition::query()->whereIn('status', Transition::PENDING)->count());
        $this->assertTrue($this->service->reschedule($old->id, $this->admin, 'Coverage was extended', 'rk1')['replayed'] ?? false, 'idempotent on the key');
    }

    public function test_a_transition_whose_premise_is_gone_is_superseded_and_never_executes(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->coverage($sub->fresh(), $this->t0->addDays(1), $this->t0->addDays(31));        // coverage extended after scheduling
        $this->advanceTo('2027-02-12 09:00:00');

        $summary = $this->service->executeDue();

        $this->assertSame(1, $summary['superseded']);
        $this->assertSame('coverage_extended', $row->fresh()->supersede_reason);
        $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($b->id));
        $this->assertSame(1, BusinessSubscription::query()->where('current_guard', 'current')->count());
    }

    public function test_a_model_changed_underneath_supersedes(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->addHistory($b, 2, 'payg', $this->t0->subMinute());                                // someone else already moved it to PAYG
        $this->advanceTo('2027-02-12 09:00:00');
        $this->assertSame(1, $this->service->executeDue()['superseded']);
        $this->assertSame('model_changed', $row->fresh()->supersede_reason);
    }

    public function test_an_unexpected_error_marks_the_row_failed_and_rolls_the_whole_switch_back(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->advanceTo('2027-02-12 09:00:00');
        $this->mock(CommercialModelHistoryWriter::class, fn ($m) => $m->shouldReceive('append')->andThrow(new \RuntimeException('disk full')));
        $pricingBefore = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $b->id)->count();

        $summary = app(ModelTransitionService::class)->executeDue();

        $this->assertSame(1, $summary['failed']);
        $row = $row->fresh();
        $this->assertSame(Transition::STATUS_FAILED, $row->status);
        $this->assertSame('RuntimeException', $row->blocked_reasons[0]['code']);
        $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($b->id));
        $this->assertSame('current', $sub->fresh()->current_guard, 'the subscription was not closed');
        $this->assertSame($pricingBefore, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $b->id)->count(), 'the pricing written before the failure was rolled back');
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $b->id)->count());
        $this->refused('COMMERCIAL_MODEL_TRANSITION_PENDING', fn () => app(SubscriptionService::class)->cancelImmediately($sub->id, 'customer asked', $this->admin));
    }

    public function test_cancel_works_while_transitions_are_switched_off_but_reschedule_and_retry_do_not(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $row = $this->schedule($b->id);
        $this->enable(false, true);
        $this->refused('COMMERCIAL_MODEL_TRANSITIONS_DISABLED', fn () => $this->service->retry($row->id, $this->admin));
        $this->refused('COMMERCIAL_MODEL_TRANSITIONS_DISABLED', fn () => $this->service->reschedule($row->id, $this->admin, 'Move the date', 'rk'));
        $this->assertSame(Transition::STATUS_CANCELLED, $this->service->cancel($row->id, $this->admin, 'Switching the feature off')->status);
    }

    public function test_only_a_superadmin_can_cancel_and_a_finished_transition_cannot_be_cancelled(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $row = $this->schedule($b->id);
        $this->refused('COMMERCIAL_MODEL_FORBIDDEN', fn () => $this->service->cancel($row->id, (string) \App\Models\User::factory()->create()->id, 'Not an admin at all'));
        $this->advanceTo('2027-02-12 09:00:00');
        $this->service->executeDue();
        $this->refused('COMMERCIAL_MODEL_TRANSITION_NOT_PENDING', fn () => $this->service->cancel($row->id, $this->admin, 'Too late to cancel'));
    }

    public function test_a_payg_restaurant_is_unaffected_by_any_of_this(): void
    {
        $payg = $this->paygBusiness();
        $this->assertNull(\App\Domain\CommercialBilling\Transitions\PendingTransitionGuard::pendingFor($payg->id));
        $this->assertSame(['disabled' => false, 'due' => 0, 'executed' => 0, 'blocked' => 0, 'superseded' => 0, 'failed' => 0], $this->service->executeDue());
        $this->assertSame('payg', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelFor($payg->id));
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $this->assertNotNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0->addDays(5)), 'a monthly restaurant with no transition is invoiced exactly as before');
    }
}
