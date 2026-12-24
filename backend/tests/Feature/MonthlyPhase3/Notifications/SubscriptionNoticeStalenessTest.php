<?php

namespace Tests\Feature\MonthlyPhase3\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeRecorder;
use App\Models\CommercialNotificationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** For every kind: a fresh fact records a pending delivery; once the fact stops being true the delivery is suppressed with a reason. */
class SubscriptionNoticeStalenessTest extends TestCase
{
    use NoticeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
        config(['commercial_billing.monthly.notices_mode' => 'observe', 'commercial_billing.subscription.grace_hours' => 72]);
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: E, 1: callable(): void, 2: string} lifecycle event whose fact is currently true, the change that makes it stale, the expected reason */
    private function scenario(string $kind): array
    {
        $now = $this->now;
        switch ($kind) {
            case E::INVOICE_ISSUED:
                $s = $this->makeSubscription();
                $i = $this->makeInvoice($s);

                return [$this->lifecycle($kind, $s, $i, "k:{$i}"), fn () => DB::table('subscription_invoices')->where('id', $i)->update(['status' => 'paid']), 'invoice_not_open'];
            case E::INVOICE_DUE_REMINDER:
                $s = $this->makeSubscription();
                $i = $this->makeInvoice($s);

                return [$this->lifecycle($kind, $s, $i, "k:{$i}", ['due_at' => $now->addDays(2)->toIso8601String()]), fn () => DB::table('subscription_invoices')->where('id', $i)->update(['status' => 'void']), 'invoice_not_open'];
            case E::PAYMENT_SUBMITTED:
                $s = $this->makeSubscription();
                $p = $this->makePayment($s, $this->makeInvoice($s));

                return [$this->lifecycle($kind, $s, $p, "k:{$p}"), fn () => $this->movePayment($p, 'verified'), 'payment_status_changed'];
            case E::PAYMENT_VERIFIED:
                $s = $this->makeSubscription();
                $p = $this->makePayment($s, $this->makeInvoice($s), 'verified');

                return [$this->lifecycle($kind, $s, $p, "k:{$p}"), fn () => DB::table('subscription_payments')->where('id', $p)->update(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by_id' => (string) Str::uuid()]), 'payment_status_changed'];
            case E::PAYMENT_REJECTED:
                $s = $this->makeSubscription();
                $other = $this->makePayment($s, $this->makeInvoice($s, $now->addDays(9), 'paid'));
                $p = $this->makePayment($s, $this->makeInvoice($s), 'rejected');   // a payment that is NOT rejected

                return [$this->lifecycle($kind, $s, $p, "k:{$p}"), fn () => null, 'payment_status_changed', $this->lifecycle($kind, $s, $other, "k:{$other}")];
            case E::PAYMENT_REVERSED:
                $s = $this->makeSubscription();
                $other = $this->makePayment($s, $this->makeInvoice($s, $now->addDays(9), 'paid'), 'verified');
                $p = $this->makePayment($s, $this->makeInvoice($s), 'reversed');   // verified, not reversed

                return [$this->lifecycle($kind, $s, $p, "k:{$p}"), fn () => null, 'payment_status_changed', $this->lifecycle($kind, $s, $other, "k:{$other}")];
            case E::GRACE_STARTED:
                $s = $this->makeSubscription();
                $end = $now->subHours(5);
                $this->makePeriod($s, $end->subMonth(), $end);

                return [$this->lifecycle($kind, $s, $s['id'], "k:{$s['id']}", ['covered_until' => $end->toIso8601String()]), fn () => $this->makePeriod($s, $end, $end->addMonth()), 'coverage_changed'];
            case E::EXPIRED:
                $s = $this->makeSubscription();
                $end = $now->subHours(100);
                $this->makePeriod($s, $end->subMonth(), $end);

                return [$this->lifecycle($kind, $s, $s['id'], "k:{$s['id']}", ['covered_until' => $end->toIso8601String()]), fn () => $this->makePeriod($s, $end, $now->addDays(20)), 'coverage_changed'];
            case E::REACTIVATED:
                $s = $this->makeSubscription();
                $period = $this->makePeriod($s, $now->subDay(), $now->addDays(29));

                return [$this->lifecycle($kind, $s, $s['id'], "k:{$s['id']}"), fn () => DB::table('subscription_periods')->where('id', $period)->update(['voided_at' => now(), 'voided_by_id' => (string) Str::uuid(), 'void_reason' => 'reversed']), 'not_covered'];
            case E::CANCELLED:
                $s = $this->makeSubscription(null, ['cancelled_at' => $now->toDateTimeString()]);

                return [$this->lifecycle($kind, $s, $s['id'], "k:{$s['id']}"), fn () => DB::table('business_subscriptions')->where('id', $s['id'])->update(['cancelled_at' => null, 'cancel_at_period_end' => false]), 'cancellation_withdrawn'];
            case E::PLAN_CHANGE_SCHEDULED:
                $plan = $this->makePlan();
                $s = $this->makeSubscription();
                DB::table('business_subscriptions')->where('id', $s['id'])->update(['scheduled_plan_version_id' => $s['plan']['v2'], 'scheduled_effective_period_start' => $now->addDays(10)->toDateTimeString()]);

                return [$this->lifecycle($kind, $s, $s['plan']['v2'], "k:{$s['id']}", ['effective_period_start' => $now->addDays(10)->toIso8601String()]),
                    fn () => DB::table('business_subscriptions')->where('id', $s['id'])->update(['scheduled_plan_version_id' => $plan['v2']]), 'superseded'];
            case E::PLAN_CHANGE_CANCELLED:
                $s = $this->makeSubscription();

                return [$this->lifecycle($kind, $s, $s['plan']['v2'], "k:{$s['id']}"), fn () => DB::table('business_subscriptions')->where('id', $s['id'])->update(['scheduled_plan_version_id' => $s['plan']['v2']]), 'rescheduled'];
        }
        $this->fail("no scenario for {$kind}");
    }

    public static function kinds(): array
    {
        return array_map(fn ($k) => [$k], [
            E::INVOICE_ISSUED, E::INVOICE_DUE_REMINDER, E::PAYMENT_SUBMITTED, E::PAYMENT_VERIFIED, E::PAYMENT_REJECTED, E::PAYMENT_REVERSED,
            E::GRACE_STARTED, E::EXPIRED, E::REACTIVATED, E::CANCELLED, E::PLAN_CHANGE_SCHEDULED, E::PLAN_CHANGE_CANCELLED,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_a_true_fact_is_deliverable_in_principle_and_a_changed_fact_is_suppressed(string $kind): void
    {
        $scenario = $this->scenario($kind);
        [$lifecycle, $makeStale, $reason] = $scenario;
        $stale = $scenario[3] ?? null;   // some kinds go stale by pointing at an entity whose state differs

        $this->makeMember($lifecycle->businessId === '' ? $this->makeBusiness() : \App\Models\Business::find($lifecycle->businessId), 'owner');
        event($lifecycle);
        $this->assertSame(0, DB::table('commercial_notification_deliveries')->where('status', 'suppressed')->count(), "{$kind}: a true fact is not suppressed");
        $this->assertSame(1, DB::table('commercial_notification_deliveries')->where('status', 'pending')->count());

        $event = CommercialNotificationEvent::query()->firstOrFail();
        $makeStale();
        if ($stale !== null) {
            DB::table('commercial_notification_deliveries')->delete();
            DB::table('commercial_notification_events')->delete();
            event($stale);   // recorded already stale: the delivery rows are born suppressed
            $row = DB::table('commercial_notification_deliveries')->first();
            $this->assertSame('suppressed', $row->status);
            $this->assertSame($reason, $row->suppression_reason);

            return;
        }

        $this->assertSame($reason, app(SubscriptionNoticeRecorder::class)->reevaluate($event), "{$kind}: stale reason");
        $row = DB::table('commercial_notification_deliveries')->first();
        $this->assertSame('suppressed', $row->status);
        $this->assertSame($reason, $row->suppression_reason);
        $this->assertNull($row->sent_at);
    }

    public function test_a_reminder_is_suppressed_once_the_due_date_has_passed(): void
    {
        $s = $this->makeSubscription();
        $this->makeMember($s['business'], 'owner');
        $i = $this->makeInvoice($s);
        event($this->lifecycle(E::INVOICE_DUE_REMINDER, $s, $i, "k:{$i}"));
        $event = CommercialNotificationEvent::query()->firstOrFail();

        \Illuminate\Support\Carbon::setTestNow($this->now->addDays(3));
        $this->assertSame('invoice_past_due', app(SubscriptionNoticeRecorder::class)->reevaluate($event));
        $this->assertSame('suppressed', DB::table('commercial_notification_deliveries')->value('status'));
    }

    public function test_a_grace_notice_expires_with_the_grace_window(): void
    {
        $s = $this->makeSubscription();
        $this->makeMember($s['business'], 'owner');
        $end = $this->now->subHours(5);
        $this->makePeriod($s, $end->subMonth(), $end);
        event($this->lifecycle(E::GRACE_STARTED, $s, $s['id'], "k:{$s['id']}", ['covered_until' => $end->toIso8601String()]));
        $event = CommercialNotificationEvent::query()->firstOrFail();

        \Illuminate\Support\Carbon::setTestNow($end->addHours(72));   // exactly at the end of grace: half-open, grace is over
        $this->assertSame('grace_ended', app(SubscriptionNoticeRecorder::class)->reevaluate($event));
    }

    public function test_pending_notices_are_re_evaluated_in_bulk(): void
    {
        $s = $this->makeSubscription();
        $this->makeMember($s['business'], 'owner');
        $i = $this->makeInvoice($s);
        event($this->lifecycle(E::INVOICE_ISSUED, $s, $i, "k:{$i}"));
        DB::table('subscription_invoices')->where('id', $i)->update(['status' => 'paid']);

        $this->assertSame(1, app(SubscriptionNoticeRecorder::class)->reevaluatePending());
        $this->assertSame('suppressed', DB::table('commercial_notification_deliveries')->value('status'));
        $this->assertSame(0, app(SubscriptionNoticeRecorder::class)->reevaluatePending());
    }

    public function test_every_kind_has_a_scenario(): void
    {
        $this->assertCount(12, self::kinds());
        $this->assertInstanceOf(CarbonImmutable::class, $this->now);
    }
}
