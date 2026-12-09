<?php

namespace Tests\Feature\MonthlyPhase3\Lifecycle;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionException;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionState as S;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The real SubscriptionPeriodWriter: period arithmetic (spec §8.3), idempotence, early/late renewal and reversal re-derivation. */
class PeriodWriterTest extends TestCase
{
    use LifecycleFixtures, RefreshDatabase;

    private function writer(): SubscriptionPeriodWriter
    {
        return app(SubscriptionPeriodWriter::class);
    }

    private function state(BusinessSubscription $s, string $utc): string
    {
        return app(SubscriptionStatusReader::class)->statusOf($s->fresh(), $this->at($utc))->state;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setGrace(72);
    }

    public function test_the_writer_is_bound_to_the_real_implementation(): void
    {
        $this->assertInstanceOf(\App\Domain\CommercialBilling\Subscriptions\DatabaseSubscriptionPeriodWriter::class, $this->writer());
    }

    public function test_first_payment_during_the_trial_starts_at_the_trial_end_and_keeps_the_anchor(): void
    {
        $business = $this->monthlyBusiness($this->at('2026-01-01 08:00:00'), $this->at('2026-01-15 08:00:00'));
        $sub = $this->startSubscription($business, null, $this->at('2026-01-01 08:00:00'));
        $this->assertSame(15, $sub->anchor_day);

        $period = $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-05 12:00:00'));

        $this->assertSame('2026-01-15 08:00:00', $period->starts_at->utc()->toDateTimeString());
        $this->assertSame('2026-02-15 08:00:00', $period->ends_at->utc()->toDateTimeString());
        $this->assertSame(S::TRIALING, $this->state($sub, '2026-01-14 23:59:59'));
        $this->assertSame(S::ACTIVE, $this->state($sub, '2026-01-15 08:00:00'));
        $this->assertSame(15, $sub->fresh()->anchor_day);
    }

    public function test_activation_is_idempotent_per_payment(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $payment = $this->verifiedPayment($sub);
        $first = $this->writer()->activateForPayment($payment, $this->at('2026-01-05 00:00:00'));
        $second = $this->writer()->activateForPayment($payment, $this->at('2026-01-06 00:00:00'));

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, SubscriptionPeriod::where('subscription_id', $sub->id)->count());
    }

    public function test_early_renewal_keeps_the_purchased_days_and_the_31st_never_drifts(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-31 10:15:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->assertSame([31, '10:15:00'], [$sub->anchor_day, $sub->anchor_time]);

        $ends = [];
        foreach (['2026-01-10 00:00:00', '2026-02-10 00:00:00', '2026-03-10 00:00:00'] as $verified) {      // each paid well before the previous period ended
            $ends[] = $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at($verified))->ends_at->utc()->toDateTimeString();
        }

        $this->assertSame(['2026-02-28 10:15:00', '2026-03-31 10:15:00', '2026-04-30 10:15:00'], $ends);        // Jan31 -> Feb28 -> Mar31 -> Apr30
        $starts = SubscriptionPeriod::where('subscription_id', $sub->id)->orderBy('starts_at')->get()->map(fn ($p) => $p->starts_at->utc()->toDateTimeString())->all();
        $this->assertSame(['2026-01-31 10:15:00', '2026-02-28 10:15:00', '2026-03-31 10:15:00'], $starts);       // each starts exactly where the last ended
    }

    public function test_late_renewal_starts_at_verification_and_resets_the_anchor_to_the_local_day(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-31 10:15:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-10 00:00:00'));          // [Jan31 10:15, Feb28 10:15)

        $late = $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-03-05 16:40:00'));     // 5 days after the end

        $this->assertSame('2026-03-05 16:40:00', $late->starts_at->utc()->toDateTimeString());
        $this->assertSame('2026-04-05 16:40:00', $late->ends_at->utc()->toDateTimeString());
        $fresh = $sub->fresh();
        $this->assertSame([5, '16:40:00'], [$fresh->anchor_day, $fresh->anchor_time]);
        $this->assertSame(S::EXPIRED, $this->state($sub, '2026-03-05 16:39:59'));
        $this->assertSame(S::ACTIVE, $this->state($sub, '2026-03-05 16:40:00'));
    }

    public function test_a_renewal_exactly_at_the_end_is_on_time_and_keeps_the_anchor(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-31 10:15:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-10 00:00:00'));
        $onTime = $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-02-28 10:15:00'));

        $this->assertSame('2026-02-28 10:15:00', $onTime->starts_at->utc()->toDateTimeString());
        $this->assertSame('2026-03-31 10:15:00', $onTime->ends_at->utc()->toDateTimeString());
        $this->assertSame(31, $sub->fresh()->anchor_day);
    }

    public function test_first_payment_after_the_trial_expired_starts_at_verification(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-03-10 09:30:00'));
        $period = $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-03-11 14:00:00'));

        $this->assertSame('2026-03-11 14:00:00', $period->starts_at->utc()->toDateTimeString());
        $this->assertSame('2026-04-11 14:00:00', $period->ends_at->utc()->toDateTimeString());
        $this->assertSame(11, $sub->fresh()->anchor_day);
    }

    public function test_the_period_boundaries_are_computed_in_the_pinned_business_timezone(): void
    {
        // Karachi is UTC+5: 2026-01-31 22:00 UTC is 2026-02-01 03:00 local, so the local anchor day is the 1st.
        $business = $this->monthlyBusiness(null, null, 'Asia/Karachi');
        $sub = $this->startSubscription($business, null, $this->at('2026-01-31 22:00:00'));
        $this->assertSame([1, '03:00:00'], [$sub->anchor_day, $sub->anchor_time]);
        $period = $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-31 22:00:00'));
        $this->assertSame('2026-02-28 22:00:00', $period->ends_at->utc()->toDateTimeString());              // 2026-03-01 03:00 Karachi
    }

    public function test_a_closed_subscription_refuses_a_period(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionService::class)->cancelImmediately($sub->id, 'closed for the test', $this->actor(), null, $this->at('2026-01-05 00:00:00'));

        try {
            $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-06 00:00:00'));
            $this->fail('expected SUBSCRIPTION_CLOSED');
        } catch (SubscriptionException $e) {
            $this->assertSame('SUBSCRIPTION_CLOSED', $e->errorCode);
        }
        $this->assertSame(0, SubscriptionPeriod::where('subscription_id', $sub->id)->count());
    }

    public function test_a_payment_after_a_period_end_cancellation_keeps_the_cancellation_at_the_new_end(): void
    {
        $service = app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionService::class);
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-05 00:00:00'));        // [Jan15, Feb15)
        $service->cancelAtPeriodEnd($sub->id, 'owner asked', $this->actor(), null, $this->at('2026-01-20 00:00:00'));
        $this->assertSame('2026-02-15 00:00:00', $sub->fresh()->cancelled_at->utc()->toDateTimeString());

        $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-02-01 00:00:00'));       // an invoice issued before the cancellation, paid after it

        $this->assertSame('2026-03-15 00:00:00', $sub->fresh()->cancelled_at->utc()->toDateTimeString());
        $this->assertSame(S::ACTIVE, $this->state($sub, '2026-03-14 23:59:59'));
        $this->assertSame(S::CANCELLED, $this->state($sub, '2026-03-15 00:00:00'));
    }

    public function test_reversal_voids_the_period_idempotently_and_re_derives_state_from_the_remaining_periods(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $p1 = $this->verifiedPayment($sub);
        $p2 = $this->verifiedPayment($sub);
        $this->writer()->activateForPayment($p1, $this->at('2026-01-05 00:00:00'));                                 // [Jan15, Feb15)
        $this->writer()->activateForPayment($p2, $this->at('2026-01-20 00:00:00'));                                 // [Feb15, Mar15)
        $this->assertSame(S::ACTIVE, $this->state($sub, '2026-03-01 00:00:00'));

        $voided = $this->writer()->voidForPayment($p2, 'transfer bounced', $this->actor(), $this->at('2026-02-20 00:00:00'));
        $again = $this->writer()->voidForPayment($p2, 'second attempt', $this->actor(), $this->at('2026-02-21 00:00:00'));

        $this->assertNotNull($voided->voided_at);
        $this->assertSame('transfer bounced', $again->void_reason);                                                  // the first void stands
        $this->assertSame(S::ACTIVE, $this->state($sub, '2026-02-14 23:59:59'));                                     // the first period is untouched
        $this->assertSame(S::GRACE, $this->state($sub, '2026-02-15 00:00:00'));
        $this->assertSame(S::EXPIRED, $this->state($sub, '2026-02-18 00:00:00'));
        $this->assertNull($this->writer()->voidForPayment($this->verifiedPayment($sub), 'never activated', $this->actor(), $this->at('2026-02-21 00:00:00')));
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.period_voided')->exists());
    }

    public function test_after_a_reversal_a_new_period_can_take_the_freed_slot_without_overlap(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $p1 = $this->verifiedPayment($sub);
        $this->writer()->activateForPayment($p1, $this->at('2026-01-05 00:00:00'));
        $this->writer()->voidForPayment($p1, 'reversed', $this->actor(), $this->at('2026-01-06 00:00:00'));

        $again = $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-07 00:00:00'));
        $this->assertSame('2026-01-15 00:00:00', $again->starts_at->utc()->toDateTimeString());
        $this->assertSame(1, SubscriptionPeriod::where('subscription_id', $sub->id)->whereNull('voided_at')->count());
    }

    public function test_the_database_refuses_overlapping_live_periods_even_if_the_service_were_bypassed(): void
    {
        $sub = $this->startSubscription($this->monthlyBusiness($this->at('2026-01-01 00:00:00'), $this->at('2026-01-15 00:00:00')), null, $this->at('2026-01-01 00:00:00'));
        $this->writer()->activateForPayment($this->verifiedPayment($sub), $this->at('2026-01-05 00:00:00'));
        $this->expectException(\Illuminate\Database\QueryException::class);
        SubscriptionPeriod::create(['business_id' => $sub->business_id, 'subscription_id' => $sub->id, 'plan_version_id' => $sub->plan_version_id,
            'starts_at' => $this->at('2026-02-01 00:00:00'), 'ends_at' => $this->at('2026-03-01 00:00:00'), 'source' => 'complimentary', 'reason' => 'overlap']);
    }
}
