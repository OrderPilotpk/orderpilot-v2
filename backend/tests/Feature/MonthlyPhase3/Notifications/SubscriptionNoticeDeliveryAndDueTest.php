<?php

namespace Tests\Feature\MonthlyPhase3\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Domain\CommercialBilling\Subscriptions\Notifications\NoticeCopyRegistry;
use App\Domain\CommercialBilling\Subscriptions\Notifications\NoticeNotDeliverable;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeDeliveryGate;
use App\Models\CommercialNotificationDelivery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SubscriptionNoticeDeliveryAndDueTest extends TestCase
{
    use NoticeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
        config(['commercial_billing.monthly.notices_mode' => 'observe', 'commercial_billing.monthly.servicing_enabled' => true]);
    }

    protected function tearDown(): void
    {
        NoticeCopyRegistry::fake(null);
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_copy_entry_is_unapproved_bilingual_and_free_of_tax_wording(): void
    {
        $kinds = [E::INVOICE_ISSUED, E::INVOICE_DUE_REMINDER, E::PAYMENT_SUBMITTED, E::PAYMENT_VERIFIED, E::PAYMENT_REJECTED, E::PAYMENT_REVERSED,
            E::GRACE_STARTED, E::EXPIRED, E::REACTIVATED, E::CANCELLED, E::PLAN_CHANGE_SCHEDULED, E::PLAN_CHANGE_CANCELLED, E::MODEL_TRANSITION_BLOCKED,
            E::MODEL_SWITCHED_TO_PAYG, E::MODEL_SWITCHED_TO_MONTHLY];
        $this->assertEqualsCanonicalizing($kinds, NoticeCopyRegistry::kinds());
        foreach ($kinds as $kind) {
            foreach (['en', 'ur'] as $locale) {
                $entry = NoticeCopyRegistry::entry($kind, $locale);
                $this->assertNotNull($entry, "{$kind}/{$locale}");
                $this->assertFalse($entry['approved'], "{$kind}/{$locale} must be unapproved");
                $this->assertDoesNotMatchRegularExpression('/\b(tax|gst|fbr|ntn|sales tax|vat)\b/i', $entry['subject'].' '.$entry['body']);
                $this->assertStringNotContainsString('ٹیکس', $entry['subject'].$entry['body']);
            }
        }
    }

    private function recordedDelivery(string $mode = 'on'): CommercialNotificationDelivery
    {
        $s = $this->makeSubscription();
        $this->makeMember($s['business'], 'owner');
        $i = $this->makeInvoice($s);
        event($this->lifecycle(E::INVOICE_ISSUED, $s, $i, "k:{$i}", ['amount_minor' => 500000, 'currency' => 'PKR', 'due_at' => $this->now->addDays(2)->toIso8601String()]));
        config(['commercial_billing.monthly.notices_mode' => $mode]);

        return CommercialNotificationDelivery::query()->with('event')->firstOrFail();
    }

    public function test_the_delivery_path_refuses_unapproved_copy_in_both_languages_even_in_on_mode(): void
    {
        $delivery = $this->recordedDelivery('on');
        DB::table('commercial_notification_events')->update(['generation_mode' => 'on']);   // even if an event were somehow deliverable
        $delivery = CommercialNotificationDelivery::query()->with('event')->firstOrFail();
        foreach (['en', 'ur'] as $locale) {
            try {
                app(SubscriptionNoticeDeliveryGate::class)->prepare($delivery, $locale);
                $this->fail('unapproved copy was released');
            } catch (NoticeNotDeliverable $e) {
                $this->assertSame('copy_not_approved', $e->reason);
            }
        }
    }

    public function test_approved_copy_is_still_refused_while_delivery_is_disabled(): void
    {
        $approved = NoticeCopyRegistry::drafts();
        foreach ($approved as $kind => $byLocale) {
            foreach ($byLocale as $locale => $entry) {
                $approved[$kind][$locale]['approved'] = true;
            }
        }
        NoticeCopyRegistry::fake($approved);
        $gate = app(SubscriptionNoticeDeliveryGate::class);

        $delivery = $this->recordedDelivery('observe');
        $this->expectRefusal($gate, $delivery, 'mode_not_on');
        config(['commercial_billing.monthly.notices_mode' => 'on']);
        $this->expectRefusal($gate, CommercialNotificationDelivery::query()->with('event')->firstOrFail(), 'recorded_without_delivery');
    }

    public function test_approved_copy_in_an_on_event_renders_but_a_stale_fact_is_refused_and_suppressed(): void
    {
        $approved = NoticeCopyRegistry::drafts();
        foreach ($approved as $kind => $byLocale) {
            foreach ($byLocale as $locale => $entry) {
                $approved[$kind][$locale]['approved'] = true;
            }
        }
        NoticeCopyRegistry::fake($approved);
        $delivery = $this->recordedDelivery('on');
        DB::table('commercial_notification_events')->update(['generation_mode' => 'on']);
        $delivery = CommercialNotificationDelivery::query()->with('event')->firstOrFail();
        $gate = app(SubscriptionNoticeDeliveryGate::class);

        $rendered = $gate->prepare($delivery, 'en');
        $this->assertStringContainsString('5000.00 PKR', $rendered['body']);
        $this->assertSame('pending', CommercialNotificationDelivery::query()->first()->status);   // the gate does not send or mark sent

        DB::table('subscription_invoices')->where('business_id', $delivery->event->business_id)->update(['status' => 'paid']);
        $this->expectRefusal($gate, $delivery, 'invoice_not_open');
        $this->assertSame('suppressed', CommercialNotificationDelivery::query()->first()->status);
    }

    private function expectRefusal(SubscriptionNoticeDeliveryGate $gate, CommercialNotificationDelivery $delivery, string $reason): void
    {
        try {
            $gate->prepare($delivery, 'en');
            $this->fail("expected refusal {$reason}");
        } catch (NoticeNotDeliverable $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    // ---- due reminders ----------------------------------------------------------------------------------------------

    private function dueEvents(): array
    {
        return DB::table('commercial_notification_events')->where('kind', E::INVOICE_DUE_REMINDER)->pluck('dedupe_key')->sort()->values()->all();
    }

    public function test_the_due_command_raises_each_offset_once_and_is_idempotent(): void
    {
        $s = $this->makeSubscription();
        $this->makeMember($s['business'], 'owner');
        $i = $this->makeInvoice($s, $this->now->addDays(3));   // the 3 day window opens exactly now

        $this->artisan('subscriptions:notify-due')->assertSuccessful();
        $this->artisan('subscriptions:notify-due')->assertSuccessful();
        $this->assertSame(["invoice-due:{$i}:3d"], $this->dueEvents());

        \Illuminate\Support\Carbon::setTestNow($this->now->addDays(2));   // one day before due
        $this->artisan('subscriptions:notify-due')->assertSuccessful();
        $this->assertSame(["invoice-due:{$i}:1d", "invoice-due:{$i}:3d"], $this->dueEvents());
        // The older 3 day notice stays pending-but-valid; both are separate facts with separate dedupe keys.
        $this->artisan('subscriptions:notify-due')->assertSuccessful();
        $this->assertCount(2, $this->dueEvents());
    }

    public function test_the_due_command_ignores_early_paid_void_and_overdue_invoices_and_raises_only_the_nearest_offset(): void
    {
        $early = $this->makeInvoice($this->makeSubscription(), $this->now->addDays(4));
        $paid = $this->makeInvoice($this->makeSubscription(), $this->now->addDays(2), 'paid');
        $void = $this->makeInvoice($this->makeSubscription(), $this->now->addDays(2), 'void');
        $overdue = $this->makeInvoice($this->makeSubscription(), $this->now->subHour());
        $late = $this->makeInvoice($this->makeSubscription(), $this->now->addHours(10));   // both offsets passed: only 1d

        $this->artisan('subscriptions:notify-due')->assertSuccessful();

        $this->assertSame(["invoice-due:{$late}:1d"], $this->dueEvents());
    }

    public function test_the_due_command_honours_configured_offsets(): void
    {
        config(['commercial_billing.subscription.due_reminder_offsets_days' => [5]]);
        $i = $this->makeInvoice($this->makeSubscription(), $this->now->addDays(5));
        $this->artisan('subscriptions:notify-due')->assertSuccessful();

        $this->assertSame(["invoice-due:{$i}:5d"], $this->dueEvents());
    }

    public function test_the_due_command_is_a_noop_when_servicing_is_off_or_notices_are_off(): void
    {
        $this->makeInvoice($this->makeSubscription(), $this->now->addDays(2));
        config(['commercial_billing.monthly.servicing_enabled' => false]);
        $this->artisan('subscriptions:notify-due')->assertSuccessful();
        config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.monthly.notices_mode' => 'off']);
        $this->artisan('subscriptions:notify-due')->assertSuccessful();

        $this->assertSame(0, DB::table('commercial_notification_events')->count());
    }

    public function test_the_due_command_is_scheduled_every_thirty_minutes_without_overlap_on_one_server(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'subscriptions:notify-due'));
        $this->assertNotNull($event);
        $this->assertSame('*/30 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }
}
