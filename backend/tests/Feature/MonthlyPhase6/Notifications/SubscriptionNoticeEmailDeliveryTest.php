<?php

namespace Tests\Feature\MonthlyPhase6\Notifications;

use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Domain\CommercialBilling\Subscriptions\Notifications\NoticeCopyRegistry;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeDeliveryService;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeLocale;
use App\Mail\SubscriptionNoticeMail;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\MonthlyPhase3\Notifications\NoticeFixtures;
use Tests\TestCase;

/** Phase 6: monthly notices are really sent by e-mail, but only when EVERY switch is on, for approved copy, to eligible people, once. */
class SubscriptionNoticeEmailDeliveryTest extends TestCase
{
    use NoticeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
        Mail::fake();
        config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.monthly.notices_mode' => 'off',
            'commercial_billing.notices.email_enabled' => false, 'commercial_billing.notices.approved_copy' => []]);
    }

    protected function tearDown(): void
    {
        NoticeCopyRegistry::fake(null);
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function allOn(array $approved = ['*']): void
    {
        config(['commercial_billing.monthly.notices_mode' => 'on', 'commercial_billing.notices.email_enabled' => true, 'commercial_billing.notices.approved_copy' => $approved]);
    }

    /** @return array{0: array, 1: string, 2: User} subscription, invoice id, owner; the INVOICE_ISSUED notice is recorded */
    private function recordedInvoiceNotice(array $accounts = [['label' => 'Bank', 'provider_name' => 'HBL', 'account_title' => 'OrderPilot Pvt Ltd', 'account_number' => '0011223344', 'iban' => 'PK00HABB0000000011223344', 'raast_id' => null, 'instructions' => 'Use the invoice number as reference']]): array
    {
        $s = $this->makeSubscription();
        $owner = $this->makeMember($s['business'], 'owner');
        $invoice = $this->makeInvoice($s, null, 'open', ['receiving_accounts_snapshot' => json_encode($accounts)]);
        event($this->lifecycle(E::INVOICE_ISSUED, $s, $invoice, "k:{$invoice}", ['amount_minor' => 500000, 'currency' => 'PKR', 'due_at' => $this->now->addDays(2)->toIso8601String()]));

        return [$s, $invoice, $owner];
    }

    public function test_nothing_is_sent_while_any_switch_is_off(): void
    {
        $this->recordedInvoiceNotice();
        $service = app(SubscriptionNoticeDeliveryService::class);

        // everything off (defaults): nothing recorded for delivery, nothing sent
        $this->assertSame(0, array_sum($service->run()));
        $this->assertSame(0, Delivery::query()->count(), 'notices_mode=off records nothing');

        // mode on but the e-mail channel off: recorded as observe, never sent
        config(['commercial_billing.monthly.notices_mode' => 'on', 'commercial_billing.notices.approved_copy' => ['*']]);
        $this->recordedInvoiceNotice();
        $this->assertSame('observe', DB::table('commercial_notification_events')->value('generation_mode'));
        $this->assertSame(0, array_sum($service->run()));
        Mail::assertNothingSent();

        $this->artisan('subscriptions:send-notices')->expectsOutputToContain('off')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_unapproved_copy_is_never_claimed_or_sent_even_with_every_switch_on(): void
    {
        $this->allOn([]);
        $this->recordedInvoiceNotice();
        $this->assertSame('on', DB::table('commercial_notification_events')->value('generation_mode'));

        $this->assertSame(0, array_sum(app(SubscriptionNoticeDeliveryService::class)->run()));
        Mail::assertNothingSent();
        $delivery = Delivery::query()->firstOrFail();
        $this->assertSame(Delivery::PENDING, $delivery->status);
        $this->assertSame(0, (int) $delivery->attempts, 'an unapproved kind is not even claimed');
    }

    public function test_an_approved_invoice_notice_is_sent_once_with_the_sender_and_the_invoices_payment_instructions(): void
    {
        config(['commercial_billing.notices.from_address' => 'billing@orderpilot.test', 'commercial_billing.notices.from_name' => 'OrderPilot Billing', 'commercial_billing.notices.reply_to' => 'help@orderpilot.test']);
        $this->allOn([E::INVOICE_ISSUED]);
        [, , $owner] = $this->recordedInvoiceNotice();
        $service = app(SubscriptionNoticeDeliveryService::class);

        $this->assertSame(1, $service->run()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, function (SubscriptionNoticeMail $mail) use ($owner) {
            $html = $mail->render();
            $mail->assertTo($owner->email);
            $mail->assertFrom('billing@orderpilot.test');
            $this->assertTrue($mail->hasReplyTo('help@orderpilot.test'));

            return $mail->prepared['subject'] === 'Your subscription invoice is ready'
                && str_contains($html, 'PK00HABB0000000011223344') && str_contains($html, 'Use the invoice number as reference') && str_contains($html, 'HBL')
                && str_contains($mail->prepared['body'], '5000.00 PKR') && str_contains($html, '5000.00 PKR');
        });
        $this->assertSame(Delivery::SENT, Delivery::query()->firstOrFail()->status);

        $this->assertSame(0, array_sum($service->run()), 'a second sweep sends nothing');
        Mail::assertSent(SubscriptionNoticeMail::class, 1);
    }

    public function test_a_restaurant_that_chose_urdu_gets_the_urdu_notice_right_to_left(): void
    {
        $this->allOn([E::INVOICE_ISSUED]);
        [$s] = $this->recordedInvoiceNotice();
        SubscriptionNoticeLocale::set($s['business'], 'ur');

        $this->assertSame(1, app(SubscriptionNoticeDeliveryService::class)->run()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, function (SubscriptionNoticeMail $mail) {
            $html = $mail->render();

            return $mail->prepared['locale'] === 'ur' && $mail->prepared['subject'] === NoticeCopyRegistry::entry(E::INVOICE_ISSUED, 'ur')['subject']
                && str_contains($html, 'dir="rtl"') && str_contains($html, 'lang="ur"') && str_contains($html, 'سبسکرپشن کھولیں');
        });
        $this->expectException(\InvalidArgumentException::class);
        SubscriptionNoticeLocale::set($s['business'], 'fr');
    }

    public function test_a_notice_whose_fact_is_no_longer_true_is_suppressed_and_not_sent(): void
    {
        $this->allOn();
        [, $invoice] = $this->recordedInvoiceNotice();
        DB::table('subscription_invoices')->where('id', $invoice)->update(['status' => 'void']);

        $stats = app(SubscriptionNoticeDeliveryService::class)->run();
        $this->assertSame(1, $stats['suppressed']);
        Mail::assertNothingSent();
        $this->assertSame(Delivery::SUPPRESSED, Delivery::query()->firstOrFail()->status);
    }

    public function test_a_person_who_left_the_team_after_recording_gets_nothing(): void
    {
        $this->allOn();
        [$s, , $owner] = $this->recordedInvoiceNotice();
        DB::table('business_members')->where('business_id', $s['business']->id)->where('user_id', $owner->id)->update(['is_active' => false]);

        $this->assertSame(1, app(SubscriptionNoticeDeliveryService::class)->run()['suppressed']);
        Mail::assertNothingSent();
        $this->assertSame('recipient_not_eligible', Delivery::query()->firstOrFail()->suppression_reason);
    }

    public function test_a_failing_mailer_retries_then_gives_up_without_touching_money(): void
    {
        $this->allOn();
        config(['commercial_billing.notices.max_attempts' => 2, 'commercial_billing.notices.retry_minutes' => 1]);
        $this->recordedInvoiceNotice();
        $before = [DB::table('subscription_invoices')->count(), DB::table('subscription_payments')->count(), DB::table('subscription_periods')->count()];
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $service = app(SubscriptionNoticeDeliveryService::class);

        $this->assertSame(1, $service->run()['retried']);
        $this->assertSame(0, array_sum($service->run()), 'not retried before the back-off passes');
        \Illuminate\Support\Carbon::setTestNow($this->now->addMinutes(2));
        $this->assertSame(1, $service->run()['failed']);
        $delivery = Delivery::query()->firstOrFail();
        $this->assertSame(Delivery::FAILED, $delivery->status);
        $this->assertSame('RuntimeException', $delivery->last_error, 'only the class name is kept, never the message');
        $this->assertSame($before, [DB::table('subscription_invoices')->count(), DB::table('subscription_payments')->count(), DB::table('subscription_periods')->count()]);
    }

    public function test_the_payment_review_notice_goes_to_superadmins_only(): void
    {
        $this->allOn();
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $s = $this->makeSubscription();
        $owner = $this->makeMember($s['business'], 'owner');
        $invoice = $this->makeInvoice($s);
        $payment = $this->makePayment($s, $invoice);
        event($this->lifecycle(E::PAYMENT_SUBMITTED, $s, $payment, "p:{$payment}", ['amount_minor' => 500000, 'currency' => 'PKR']));

        $this->assertSame(1, app(SubscriptionNoticeDeliveryService::class)->run()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->hasTo($admin->email) && ! $m->hasTo($owner->email));
    }

    public function test_the_payg_dispatcher_can_never_pick_a_monthly_delivery(): void
    {
        $this->allOn();
        config(['commercial_notifications.mode' => 'on']);
        \Illuminate\Support\Facades\Queue::fake();
        $this->recordedInvoiceNotice();

        $this->assertNull(Delivery::query()->firstOrFail()->next_attempt_at);
        $this->assertSame(0, app(PaygNotificationDeliveryService::class)->dispatchDue());
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_every_lifecycle_notice_renders_in_both_languages_with_no_unfilled_placeholder(): void
    {
        foreach (NoticeCopyRegistry::kinds() as $kind) {
            foreach (['en', 'ur'] as $locale) {
                $entry = NoticeCopyRegistry::entry($kind, $locale);
                $prepared = ['subject' => strtr($entry['subject'], ['{amount}' => '5000.00', '{currency}' => 'PKR', '{due_date}' => '2026-12-22']),
                    'body' => strtr($entry['body'], ['{amount}' => '5000.00', '{currency}' => 'PKR', '{due_date}' => '2026-12-22']), 'locale' => $locale];
                $html = (new SubscriptionNoticeMail($prepared, 'Test Diner', 'delivery-1'))->render();
                $this->assertStringContainsString(e($prepared['subject']), $html, "{$kind}/{$locale}");
                $this->assertStringNotContainsString('{', $html, "{$kind}/{$locale} has an unfilled placeholder");
            }
        }
    }

    public function test_the_sweep_is_scheduled_and_every_default_keeps_delivery_off(): void
    {
        $this->assertFalse((bool) config('commercial_billing.notices.email_enabled'));
        $this->assertSame([], config('commercial_billing.notices.approved_copy'));
        $this->assertFalse(SubscriptionNoticeDeliveryService::enabled());
        $names = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->description)->all();
        $this->assertContains('subscriptions-send-notices', $names);
        $this->assertSame(0, Artisan::call('subscriptions:send-notices'));
    }
}
