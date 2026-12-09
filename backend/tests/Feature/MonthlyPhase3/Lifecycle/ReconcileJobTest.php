<?php

namespace Tests\Feature\MonthlyPhase3\Lifecycle;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\SubscriptionStatusTransition;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** `subscriptions:reconcile` records each derived state change once, raises the lifecycle events after commit, and is off while servicing is off. */
class ReconcileJobTest extends TestCase
{
    use LifecycleFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setGrace(72);
        config(['commercial_billing.monthly.servicing_enabled' => true]);
        Event::fake([E::class]);
    }

    private function reconcileAt(string $at): void
    {
        $this->travelTo($this->at($at));
        $this->artisan('subscriptions:reconcile')->assertExitCode(0);
    }

    private function kinds(): array
    {
        return Event::dispatched(E::class)->map(fn ($args) => $args[0]->kind)->values()->all();
    }

    public function test_it_is_scheduled_every_five_minutes_without_overlap_on_one_server(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'subscriptions:reconcile'));
        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }

    public function test_it_is_a_no_op_while_servicing_is_off(): void
    {
        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $this->travelTo($this->at('2026-01-01 00:00:00'));
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')));
        $before = SubscriptionStatusTransition::count();

        $this->reconcileAt('2026-03-01 00:00:00');                                                                   // long expired, but nothing is recorded

        $this->assertSame($before, SubscriptionStatusTransition::count());
        $this->assertSame(['trialing'], $this->liveTransitions($sub->business_id));
    }

    public function test_each_change_is_recorded_exactly_once_however_often_the_job_runs(): void
    {
        $this->travelTo($this->at('2026-01-01 00:00:00'));
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));

        $this->reconcileAt('2026-01-10 00:00:00');                                                                   // still trialing: nothing new
        $this->reconcileAt('2026-01-15 00:00:00');                                                                   // exactly at the trial end: grace
        $this->reconcileAt('2026-01-15 00:05:00');
        $this->reconcileAt('2026-01-18 00:00:00');                                                                   // grace + 72h: expired
        $this->reconcileAt('2026-01-18 00:05:00');
        $this->reconcileAt('2026-02-20 00:00:00');

        $this->assertSame(['trialing', 'grace', 'expired'], $this->liveTransitions($sub->business_id));
        $this->assertSame([1, 2, 3], SubscriptionStatusTransition::where('business_id', $sub->business_id)->orderBy('sequence')->pluck('sequence')->all());
        $this->assertSame([E::GRACE_STARTED, E::EXPIRED], $this->kinds());
        $grace = SubscriptionStatusTransition::where('to_state', 'grace')->first();
        $this->assertSame('2026-01-15 00:00:00', $grace->at->utc()->toDateTimeString(), 'the transition carries the instant the state began, not when the job ran');
        $this->assertSame('trialing', $grace->from_state);
    }

    public function test_a_late_job_still_records_the_current_state_and_never_decides_access(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        // The job did not run for a month: access was already derived as expired, and the job just remembers it.
        $this->travelTo($this->at('2026-02-20 00:00:00'));
        $this->assertSame('expired', app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader::class)->statusFor($sub->business_id)->state);
        $this->reconcileAt('2026-02-20 00:00:00');
        $this->assertSame(['trialing', 'expired'], $this->liveTransitions($sub->business_id));
        $this->assertSame([E::EXPIRED], $this->kinds());
    }

    public function test_a_verified_payment_after_expiry_records_reactivation_immediately(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->reconcileAt('2026-01-20 00:00:00');
        app(SubscriptionPeriodWriter::class)->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-20 00:00:00'));
        $this->reconcileAt('2026-01-20 00:05:00');

        $this->assertSame(['trialing', 'expired', 'active'], $this->liveTransitions($sub->business_id));
        $this->assertSame([E::EXPIRED, E::REACTIVATED], $this->kinds());
    }

    public function test_reactivation_from_grace_and_a_reversal_back_to_expired(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->reconcileAt('2026-01-16 00:00:00');                                                                   // grace
        $payment = $this->verifiedPayment($sub);
        $writer = app(SubscriptionPeriodWriter::class);
        $writer->activateForPayment($payment, $this->at('2026-01-16 12:00:00'));
        $this->travelTo($this->at('2026-01-17 00:00:00'));
        $writer->voidForPayment($payment, 'bounced', $this->actor(), $this->at('2026-01-20 00:00:00'));      // reversed after the grace window: expired again
        $this->reconcileAt('2026-01-21 00:00:00');

        $this->assertSame(['trialing', 'grace', 'active', 'expired'], $this->liveTransitions($sub->business_id));
        $this->assertSame([E::GRACE_STARTED, E::REACTIVATED, E::EXPIRED], $this->kinds());
    }

    public function test_cancellation_at_period_end_is_recorded_when_it_takes_effect_and_closes_the_subscription(): void
    {
        $this->travelTo($this->at('2026-01-01 00:00:00'));
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        app(SubscriptionPeriodWriter::class)->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-05 00:00:00'));
        app(SubscriptionService::class)->cancelAtPeriodEnd($sub->id, 'leaving', $this->actor(), null, $this->at('2026-01-20 00:00:00'));

        $this->reconcileAt('2026-02-14 23:59:59');
        $this->assertSame(['trialing', 'active'], $this->liveTransitions($sub->business_id));
        $this->assertSame('current', $sub->fresh()->current_guard);
        $this->reconcileAt('2026-02-15 00:00:00');
        $this->reconcileAt('2026-02-16 00:00:00');

        $this->assertSame(['trialing', 'active', 'cancelled'], $this->liveTransitions($sub->business_id));
        $this->assertSame([E::CANCELLED], $this->kinds());
        $this->assertNull($sub->fresh()->current_guard);
        $this->assertSame(1, collect($this->kinds())->count());
    }

    public function test_events_carry_a_stable_dedupe_key_per_transition(): void
    {
        $this->travelTo($this->at('2026-01-01 00:00:00'));
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->reconcileAt('2026-01-16 00:00:00');
        $event = Event::dispatched(E::class)->first()[0];
        $this->assertSame(E::GRACE_STARTED, $event->kind);
        $this->assertSame("subscription_grace_started:{$sub->id}:2", $event->dedupeKey);
        $this->assertSame($sub->business_id, $event->businessId);
    }

    public function test_the_database_refuses_a_duplicate_sequence_for_a_restaurant(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        SubscriptionStatusTransition::create(['business_id' => $sub->business_id, 'subscription_id' => $sub->id, 'sequence' => 1, 'to_state' => 'grace', 'cause' => 'dup', 'at' => now()]);
    }
}
