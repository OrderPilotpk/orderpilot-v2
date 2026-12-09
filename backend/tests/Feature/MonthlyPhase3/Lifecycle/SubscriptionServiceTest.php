<?php

namespace Tests\Feature\MonthlyPhase3\Lifecycle;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionState as S;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Subscription start, cancellation, complimentary periods, scheduled plan changes and optimistic locking (spec §8.1, §8.6, §8.7). */
class SubscriptionServiceTest extends TestCase
{
    use LifecycleFixtures, RefreshDatabase;

    private SubscriptionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setGrace(72);
        $this->service = app(SubscriptionService::class);
    }

    private function state(BusinessSubscription $s, string $utc): string
    {
        return app(SubscriptionStatusReader::class)->statusOf($s->fresh(), $this->at($utc))->state;
    }

    /** Asserts the callback throws a SubscriptionException with this stable code. */
    private function assertRefused(string $code, callable $fn): void
    {
        try {
            $fn();
        } catch (SubscriptionException $e) {
            $this->assertSame($code, $e->errorCode);

            return;
        }
        $this->fail("expected {$code}");
    }

    private function trialSub(string $start = '2026-01-01 00:00:00', string $trialEnd = '2026-01-15 00:00:00'): BusinessSubscription
    {
        return $this->startSubscription($this->monthlyBusiness($this->at($start), $this->at($trialEnd)), null, $this->at($start));
    }

    // --- start ---------------------------------------------------------------------------------------------------------------

    public function test_start_pins_the_version_the_trial_the_timezone_and_the_current_guard(): void
    {
        $sub = $this->trialSub();
        $this->assertSame('current', $sub->current_guard);
        $this->assertSame('2026-01-15 00:00:00', $sub->trial_ends_at->utc()->toDateTimeString());
        $this->assertSame('UTC', $sub->timezone);
        $this->assertTrue($sub->grace_allowed);
        $this->assertSame(['trialing'], $this->liveTransitions($sub->business_id));
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.started')->exists());
    }

    public function test_only_one_current_subscription_per_restaurant(): void
    {
        $sub = $this->trialSub();
        $this->assertRefused('SUBSCRIPTION_ALREADY_CURRENT', fn () => $this->service->start(\App\Models\Business::find($sub->business_id), $this->publishedVersion(), $this->at('2026-01-02 00:00:00')));
    }

    public function test_a_database_unique_guard_also_refuses_a_second_current_subscription(): void
    {
        $sub = $this->trialSub();
        $this->expectException(\Illuminate\Database\QueryException::class);
        BusinessSubscription::create(['business_id' => $sub->business_id, 'plan_id' => $sub->plan_id, 'plan_version_id' => $sub->plan_version_id, 'started_at' => now(),
            'anchor_day' => 1, 'anchor_time' => '00:00:00', 'timezone' => 'UTC', 'current_guard' => 'current']);
    }

    public function test_only_a_monthly_restaurant_can_have_a_subscription_and_the_version_must_be_published(): void
    {
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);
        try {
            $this->service->start($payg, $this->publishedVersion());
            $this->fail('payg must be refused');
        } catch (SubscriptionException $e) {
            $this->assertSame('SUBSCRIPTION_NOT_MONTHLY', $e->errorCode);
        }
        $plan = \App\Models\SubscriptionPlan::create(['slug' => 'draft-'.uniqid(), 'internal_name' => 'Draft', 'status' => 'draft']);
        $draft = \App\Models\SubscriptionPlanVersion::create(['plan_id' => $plan->id, 'version' => 1, 'name' => 'Draft', 'price_minor' => 1, 'features' => ['ai_bot'], 'limits' => [], 'status' => 'draft']);
        try {
            $this->service->start($this->monthlyBusiness(), $draft);
            $this->fail('a draft must be refused');
        } catch (SubscriptionException $e) {
            $this->assertSame('PLAN_VERSION_NOT_PUBLISHED', $e->errorCode);
        }
    }

    public function test_repeated_switching_never_grants_grace_twice_a2(): void
    {
        // First monthly stint: the trial ended long ago, so the restaurant gets the one grace window from the switch.
        $business = $this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00'));
        $first = $this->service->start($business, $this->publishedVersion(), $this->at('2026-03-10 09:00:00'));
        $this->assertTrue($first->grace_allowed);
        $this->assertSame(S::GRACE, $this->state($first, '2026-03-10 09:00:01'));
        $this->service->cancelImmediately($first->id, 'back to PAYG', $this->actor(), null, $this->at('2026-03-10 10:00:00'));

        // Switching back and forth again never renews the free window: the new subscription is created without grace.
        $second = $this->service->start($business, $this->publishedVersion(), $this->at('2026-05-01 09:00:00'));
        $this->assertFalse($second->grace_allowed);
        $this->assertSame(S::EXPIRED, $this->state($second, '2026-05-01 09:00:00'));
        $this->assertSame('2026-05-01 09:00:00', $second->started_at->utc()->toDateTimeString());
    }

    // --- cancellation --------------------------------------------------------------------------------------------------------

    public function test_cancel_at_period_end_keeps_access_until_the_end_then_cancelled_without_grace(): void
    {
        $sub = $this->trialSub();
        $payment = $this->verifiedPayment($sub);
        app(SubscriptionPeriodWriter::class)->activateForPayment($payment, $this->at('2026-01-05 00:00:00'));      // [Jan15, Feb15)

        $updated = $this->service->cancelAtPeriodEnd($sub->id, 'owner request', $this->actor(), null, $this->at('2026-01-20 00:00:00'));

        $this->assertTrue($updated->cancel_at_period_end);
        $this->assertSame('2026-02-15 00:00:00', $updated->cancelled_at->utc()->toDateTimeString());
        $this->assertSame(S::ACTIVE, $this->state($sub, '2026-02-14 23:59:59'));
        $this->assertSame(S::CANCELLED, $this->state($sub, '2026-02-15 00:00:00'));
        $this->assertSame(S::CANCELLED, $this->state($sub, '2026-02-15 00:00:01'));
        $this->assertSame(S::CANCELLED, $this->state($sub, '2026-02-16 00:00:00'));                                // never grace
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.cancel_at_period_end')->count());
    }

    public function test_cancel_at_period_end_is_idempotent_and_requires_a_reason(): void
    {
        $sub = $this->trialSub();
        $first = $this->service->cancelAtPeriodEnd($sub->id, 'once', $this->actor(), null, $this->at('2026-01-02 00:00:00'));
        $second = $this->service->cancelAtPeriodEnd($sub->id, 'twice', $this->actor(), null, $this->at('2026-01-03 00:00:00'));
        $this->assertSame($first->lock_version, $second->lock_version);
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.cancel_at_period_end')->count());
        $this->assertRefused('REASON_REQUIRED', fn () => $this->service->cancelAtPeriodEnd($sub->id, '  ', $this->actor()));
    }

    public function test_immediate_cancellation_ends_coverage_now_moves_no_money_and_closes_the_subscription(): void
    {
        $sub = $this->trialSub();
        app(SubscriptionPeriodWriter::class)->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-05 00:00:00'));
        $before = \Illuminate\Support\Facades\DB::table('subscription_payments')->count() + \Illuminate\Support\Facades\DB::table('subscription_refunds')->count();

        $this->service->cancelImmediately($sub->id, 'fraud review', $this->actor(), null, $this->at('2026-01-20 12:00:00'));

        $this->assertSame(S::ACTIVE, $this->state($sub, '2026-01-20 11:59:59'));
        $this->assertSame(S::CANCELLED, $this->state($sub, '2026-01-20 12:00:00'));
        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('subscription_payments')->count() + \Illuminate\Support\Facades\DB::table('subscription_refunds')->count());
        $this->assertNull($sub->fresh()->current_guard, 'a cancelled subscription is closed so a new one may start later');
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.cancelled_immediately')->first();
        $this->assertSame('none', $audit->new_values['money_movement']);
    }

    // --- complimentary -------------------------------------------------------------------------------------------------------

    public function test_a_complimentary_period_starts_at_max_of_now_and_covered_until_with_a_reason(): void
    {
        $sub = $this->trialSub();                                                                                    // trial ends Jan 15
        $early = $this->service->grantComplimentary($sub->id, 1, 'launch goodwill', $this->actor(), null, $this->at('2026-01-05 00:00:00'));
        $this->assertSame(['2026-01-15 00:00:00', '2026-02-15 00:00:00', 'complimentary'], [$early->starts_at->utc()->toDateTimeString(), $early->ends_at->utc()->toDateTimeString(), $early->source]);
        $this->assertNull($early->subscription_payment_id);

        $late = $this->service->grantComplimentary($sub->id, 2, 'apology credit', $this->actor(), null, $this->at('2026-03-01 08:00:00'));   // lapsed: starts now
        $this->assertSame(['2026-03-01 08:00:00', '2026-05-01 08:00:00'], [$late->starts_at->utc()->toDateTimeString(), $late->ends_at->utc()->toDateTimeString()]);
        $this->assertSame(S::ACTIVE, $this->state($sub, '2026-03-01 08:00:00'));
        $this->assertSame(2, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.complimentary_period_granted')->count());
        $this->assertSame('apology credit', $late->reason);
    }

    public function test_a_complimentary_period_needs_a_reason_and_sane_length(): void
    {
        $sub = $this->trialSub();
        foreach ([['', 1, 'REASON_REQUIRED'], ['ok', 0, 'COMPLIMENTARY_MONTHS_INVALID'], ['ok', 13, 'COMPLIMENTARY_MONTHS_INVALID']] as [$reason, $months, $code]) {
            try {
                $this->service->grantComplimentary($sub->id, $months, $reason, $this->actor());
                $this->fail($code);
            } catch (SubscriptionException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame(0, SubscriptionPeriod::where('subscription_id', $sub->id)->count());
    }

    // --- scheduled plan change -----------------------------------------------------------------------------------------------

    public function test_a_plan_change_needs_thirty_days_notice_unless_consent_is_recorded(): void
    {
        $sub = $this->trialSub();
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        $now = $this->at('2026-01-02 00:00:00');

        try {
            $this->service->schedulePlanChange($sub->id, $target->id, $now->addDays(29), 'upgrade', $this->actor(), null, null, $now);
            $this->fail('29 days is too short');
        } catch (SubscriptionException $e) {
            $this->assertSame('PLAN_CHANGE_NOTICE_TOO_SHORT', $e->errorCode);
        }
        $ok = $this->service->schedulePlanChange($sub->id, $target->id, $now->addDays(30), 'upgrade', $this->actor(), null, null, $now);      // exactly 30 days
        $this->assertSame($target->id, $ok->scheduled_plan_version_id);
        $this->assertSame('2026-02-01 00:00:00', $ok->scheduled_effective_period_start->utc()->toDateTimeString());
        $this->assertSame($sub->plan_version_id, $ok->plan_version_id, 'the pinned version does not change until the renewal');

        $this->service->cancelScheduledPlanChange($sub->id, 'changed mind', $this->actor(), null, $now);
        $consent = $this->service->schedulePlanChange($sub->id, $target->id, $now->addDays(10), 'customer asked in writing', $this->actor(), 'WA-msg-1234', null, $now);
        $this->assertSame('2026-01-12 00:00:00', $consent->scheduled_effective_period_start->utc()->toDateTimeString());
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.plan_change_scheduled')->where('reference', 'WA-msg-1234')->exists());
    }

    public function test_a_plan_change_must_come_after_every_issued_invoice_and_every_paid_period(): void
    {
        $sub = $this->trialSub();
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        $payment = $this->verifiedPayment($sub, null, $this->at('2026-03-15 00:00:00'));                              // an invoice issued for the period starting Mar 15
        $now = $this->at('2026-01-02 00:00:00');
        $this->assertSame(SubscriptionInvoice::find($payment->subscription_invoice_id)->expected_period_start->utc()->toDateTimeString(), '2026-03-15 00:00:00');

        foreach (['2026-03-14 00:00:00', '2026-03-15 00:00:00'] as $tooEarly) {                                      // earlier than, or equal to, the issued invoice's start
            try {
                $this->service->schedulePlanChange($sub->id, $target->id, $this->at($tooEarly), 'x', $this->actor(), null, null, $now);
                $this->fail("{$tooEarly} must be refused");
            } catch (SubscriptionException $e) {
                $this->assertSame('PLAN_CHANGE_TOO_EARLY', $e->errorCode);
            }
        }
        $this->assertSame($target->id, $this->service->schedulePlanChange($sub->id, $target->id, $this->at('2026-03-15 00:00:01'), 'x', $this->actor(), null, null, $now)->scheduled_plan_version_id);
    }

    public function test_a_plan_change_rules_one_at_a_time_published_target_not_same_version_not_when_cancelling(): void
    {
        $sub = $this->trialSub();
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        $now = $this->at('2026-01-02 00:00:00');
        $when = $now->addDays(40);
        $this->service->schedulePlanChange($sub->id, $target->id, $when, 'x', $this->actor(), null, null, $now);
        $codes = [];
        foreach ([[$target->id, 'PLAN_CHANGE_ALREADY_SCHEDULED']] as [$v, $c]) {
            try {
                $this->service->schedulePlanChange($sub->id, $v, $when, 'x', $this->actor(), null, null, $now);
            } catch (SubscriptionException $e) {
                $codes[] = $e->errorCode;
            }
        }
        $this->service->cancelScheduledPlanChange($sub->id, 'reset', $this->actor(), null, $now);
        try {
            $this->service->schedulePlanChange($sub->id, $sub->plan_version_id, $when, 'x', $this->actor(), null, null, $now);
        } catch (SubscriptionException $e) {
            $codes[] = $e->errorCode;
        }
        $archived = $this->publishedVersion();
        \Illuminate\Support\Facades\DB::table('subscription_plans')->where('id', $archived->plan_id)->update(['status' => 'archived']);
        try {
            $this->service->schedulePlanChange($sub->id, $archived->id, $when, 'x', $this->actor(), null, null, $now);
        } catch (SubscriptionException $e) {
            $codes[] = $e->errorCode;
        }
        $this->service->cancelAtPeriodEnd($sub->id, 'leaving', $this->actor(), null, $now);
        try {
            $this->service->schedulePlanChange($sub->id, $target->id, $when, 'x', $this->actor(), null, null, $now);
        } catch (SubscriptionException $e) {
            $codes[] = $e->errorCode;
        }
        $this->assertSame(['PLAN_CHANGE_ALREADY_SCHEDULED', 'PLAN_CHANGE_SAME_VERSION', 'PLAN_VERSION_NOT_AVAILABLE', 'SUBSCRIPTION_CANCELLING'], $codes);
    }

    public function test_scheduling_and_cancelling_a_plan_change_are_audited_and_raise_events_after_commit(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        $sub = $this->trialSub();
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        $now = $this->at('2026-01-02 00:00:00');
        $this->service->schedulePlanChange($sub->id, $target->id, $now->addDays(31), 'upgrade', $this->actor(), null, null, $now);
        $this->service->cancelScheduledPlanChange($sub->id, 'withdrawn', $this->actor(), null, $now);

        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PLAN_CHANGE_SCHEDULED && $e->subscriptionId === $sub->id);
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PLAN_CHANGE_CANCELLED && $e->businessId === $sub->business_id);
        $this->assertSame(['subscription.plan_change_cancelled', 'subscription.plan_change_scheduled'], CommercialAuditRecord::withoutGlobalScopes()->whereIn('action', ['subscription.plan_change_scheduled', 'subscription.plan_change_cancelled'])->orderBy('action')->pluck('action')->all());
        $this->assertNull($sub->fresh()->scheduled_plan_version_id);
    }

    public function test_a_scheduled_change_cannot_be_cancelled_once_an_invoice_for_it_was_issued(): void
    {
        $sub = $this->trialSub();
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        $now = $this->at('2026-01-02 00:00:00');
        $this->service->schedulePlanChange($sub->id, $target->id, $this->at('2026-03-01 00:00:00'), 'x', $this->actor(), null, null, $now);
        $this->verifiedPayment($sub, $target, $this->at('2026-03-01 00:00:00'));                                       // the renewal invoice for the new version exists
        $this->assertRefused('PLAN_CHANGE_ALREADY_APPLIED', fn () => $this->service->cancelScheduledPlanChange($sub->id, 'too late', $this->actor(), null, $now));
    }

    public function test_the_scheduled_version_becomes_the_pinned_one_when_a_period_at_or_after_its_start_is_paid(): void
    {
        $sub = $this->trialSub();
        $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
        $now = $this->at('2026-01-02 00:00:00');
        $this->service->schedulePlanChange($sub->id, $target->id, $this->at('2026-02-15 00:00:00'), 'x', $this->actor(), null, null, $now);
        $this->assertSame($sub->plan_version_id, $this->service->versionForPeriodStart($sub->fresh(), $this->at('2026-02-14 23:59:59')));
        $this->assertSame($target->id, $this->service->versionForPeriodStart($sub->fresh(), $this->at('2026-02-15 00:00:00')));

        $writer = app(SubscriptionPeriodWriter::class);
        $writer->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-05 00:00:00'));                    // [Jan15, Feb15) stays on the old version
        $this->assertSame($sub->plan_version_id, $sub->fresh()->plan_version_id);
        $renewal = $writer->activateForPayment($this->verifiedPayment($sub, $target), $this->at('2026-02-01 00:00:00'));  // starts Feb15 = effective start
        $fresh = $sub->fresh();
        $this->assertSame($target->id, $renewal->plan_version_id);
        $this->assertSame([$target->id, null, null], [$fresh->plan_version_id, $fresh->scheduled_plan_version_id, $fresh->scheduled_effective_period_start]);
        $this->assertSame($target->plan_id, $fresh->plan_id);
    }

    // --- optimistic locking and races (logic; the PostgreSQL race test proves row locks) ---------------------------------------

    public function test_a_stale_lock_version_is_refused_and_every_command_bumps_it(): void
    {
        $sub = $this->trialSub();
        $this->assertSame(0, $sub->lock_version);
        $after = $this->service->grantComplimentary($sub->id, 1, 'one', $this->actor(), 0, $this->at('2026-01-02 00:00:00'));
        $this->assertSame(1, $sub->fresh()->lock_version);
        try {
            $this->service->cancelAtPeriodEnd($sub->id, 'stale', $this->actor(), 0, $this->at('2026-01-03 00:00:00'));
            $this->fail('stale version must be refused');
        } catch (SubscriptionException $e) {
            $this->assertSame('SUBSCRIPTION_VERSION_CONFLICT', $e->errorCode);
        }
        $this->assertFalse($sub->fresh()->cancel_at_period_end);
        $this->assertNotNull($after);
    }

    public function test_cancellation_scheduled_change_and_renewal_in_any_order_never_leave_an_inconsistent_state(): void
    {
        $orders = [['cancel', 'schedule', 'renew'], ['schedule', 'cancel', 'renew'], ['renew', 'cancel', 'schedule'], ['renew', 'schedule', 'cancel'], ['cancel', 'renew', 'schedule'], ['schedule', 'renew', 'cancel']];
        foreach ($orders as $i => $order) {
            $sub = $this->trialSub();
            $target = $this->publishedVersion(['ai_bot'], [], 900000, 'Pro');
            $writer = app(SubscriptionPeriodWriter::class);
            $payment = $this->verifiedPayment($sub, null, $this->at('2026-01-15 00:00:00'));
            $now = $this->at('2026-01-02 00:00:00');
            foreach ($order as $step) {
                try {
                    match ($step) {
                        'cancel' => $this->service->cancelAtPeriodEnd($sub->id, 'leaving', $this->actor(), null, $now),
                        'schedule' => $this->service->schedulePlanChange($sub->id, $target->id, $this->at('2026-03-01 00:00:00'), 'upgrade', $this->actor(), null, null, $now),
                        'renew' => $writer->activateForPayment($payment, $this->at('2026-01-05 00:00:00')),
                    };
                } catch (SubscriptionException $e) {
                    $this->assertContains($e->errorCode, ['SUBSCRIPTION_CANCELLING'], "order {$i} step {$step}");
                }
            }
            $fresh = $sub->fresh();
            $periods = SubscriptionPeriod::where('subscription_id', $sub->id)->whereNull('voided_at')->get();
            $this->assertCount(1, $periods, "order {$i}: the paid renewal always produced exactly one period");
            // A cancellation and a pending plan change never coexist; a cancellation always ends exactly where coverage ends.
            $this->assertFalse($fresh->cancel_at_period_end && $fresh->scheduled_plan_version_id !== null, "order {$i}: cancel and schedule coexist");
            if ($fresh->cancel_at_period_end) {
                $this->assertSame($periods->first()->ends_at->utc()->toDateTimeString(), $fresh->cancelled_at->utc()->toDateTimeString(), "order {$i}");
                $this->assertSame(S::ACTIVE, $this->state($sub, '2026-02-14 23:59:59'));
                $this->assertSame(S::CANCELLED, $this->state($sub, '2026-02-15 00:00:00'));
            }
        }
    }
}
