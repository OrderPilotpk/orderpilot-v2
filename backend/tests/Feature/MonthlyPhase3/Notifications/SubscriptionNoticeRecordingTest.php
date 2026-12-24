<?php

namespace Tests\Feature\MonthlyPhase3\Notifications;

use App\Domain\CommercialBilling\Notifications\NotificationMode;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Notifications\PaygNotificationRecorder;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeAudience;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeRecorder;
use App\Models\CommercialNotificationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SubscriptionNoticeRecordingTest extends TestCase
{
    use NoticeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
        config(['commercial_billing.monthly.notices_mode' => 'observe']);
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_redelivery_of_the_same_event_writes_one_row_and_one_delivery_per_recipient(): void
    {
        $sub = $this->makeSubscription();
        $this->makeMember($sub['business'], 'owner');
        $invoice = $this->makeInvoice($sub);

        $event = $this->lifecycle(E::INVOICE_ISSUED, $sub, $invoice, "invoice-issued:{$invoice}", ['invoice_id' => $invoice, 'amount_minor' => 500000]);
        event($event);
        event($event);
        app(SubscriptionNoticeRecorder::class)->record($event);

        $this->assertSame(1, DB::table('commercial_notification_events')->count());
        $this->assertSame(1, DB::table('commercial_notification_deliveries')->count());
    }

    public function test_mode_off_records_nothing(): void
    {
        config(['commercial_billing.monthly.notices_mode' => 'off']);
        $sub = $this->makeSubscription();
        $invoice = $this->makeInvoice($sub);
        event($this->lifecycle(E::INVOICE_ISSUED, $sub, $invoice, "invoice-issued:{$invoice}"));

        $this->assertSame(0, DB::table('commercial_notification_events')->count());
        $this->assertSame(0, DB::table('commercial_notification_deliveries')->count());
    }

    public function test_observe_records_only_and_nothing_is_ever_sent_or_due(): void
    {
        $sub = $this->makeSubscription();
        $this->makeMember($sub['business'], 'owner');
        $invoice = $this->makeInvoice($sub);
        foreach (['observe', 'on'] as $mode) {
            config(['commercial_billing.monthly.notices_mode' => $mode]);
            event($this->lifecycle(E::INVOICE_ISSUED, $sub, $invoice, "invoice-issued:{$invoice}:{$mode}"));
        }

        $this->assertSame(2, DB::table('commercial_notification_events')->count());
        // Delivery is disabled even in `on`: events are stored in observe, so the PAYG dispatcher can never pick them.
        $this->assertSame(['observe'], DB::table('commercial_notification_events')->pluck('generation_mode')->unique()->values()->all());
        $this->assertSame(0, DB::table('commercial_notification_deliveries')->where('status', 'sent')->count());
        $this->assertSame(0, DB::table('commercial_notification_deliveries')->whereNotNull('next_attempt_at')->count());
    }

    public function test_audience_customer_notices_go_to_active_owners_and_managers_only(): void
    {
        $sub = $this->makeSubscription();
        $owner = $this->makeMember($sub['business'], 'owner');
        $manager = $this->makeMember($sub['business'], 'manager');
        $this->makeMember($sub['business'], 'operator');
        $other = $this->makeSubscription();
        $this->makeMember($other['business'], 'owner');
        $invoice = $this->makeInvoice($sub);

        event($this->lifecycle(E::INVOICE_ISSUED, $sub, $invoice, "invoice-issued:{$invoice}"));

        $keys = DB::table('commercial_notification_deliveries')->pluck('recipient_key')->sort()->values()->all();
        $this->assertSame(collect(['user:'.$owner->id, 'user:'.$manager->id])->sort()->values()->all(), $keys);
    }

    public function test_unverified_member_is_suppressed_with_a_reason(): void
    {
        $sub = $this->makeSubscription();
        $this->makeMember($sub['business'], 'owner', verified: false);
        $invoice = $this->makeInvoice($sub);
        event($this->lifecycle(E::INVOICE_ISSUED, $sub, $invoice, "invoice-issued:{$invoice}"));

        $row = DB::table('commercial_notification_deliveries')->first();
        $this->assertSame('suppressed', $row->status);
        $this->assertSame('no_verified_email', $row->suppression_reason);
    }

    public function test_payment_submitted_goes_to_superadmin_only_and_never_stores_the_proof_location(): void
    {
        $sub = $this->makeSubscription();
        $this->makeMember($sub['business'], 'owner');
        $invoice = $this->makeInvoice($sub);
        $payment = $this->makePayment($sub, $invoice);

        event($this->lifecycle(E::PAYMENT_SUBMITTED, $sub, $payment, "payment-submitted:{$payment}", [
            'payment_id' => $payment, 'amount_minor' => 500000, 'proof_path' => 'secret/proof.jpg', 'proof_disk' => 'local', 'api_token' => 'x', 'nested' => ['a' => 1],
        ]));

        $this->assertSame([SubscriptionNoticeAudience::SUPERADMIN_KEY], DB::table('commercial_notification_deliveries')->pluck('recipient_key')->all());
        $raw = (string) DB::table('commercial_notification_events')->value('facts');
        $this->assertStringNotContainsString('secret/proof', $raw);
        $this->assertStringNotContainsString('proof_', $raw);
        $this->assertStringNotContainsString('api_token', $raw);
        $this->assertStringContainsString($payment, $raw);
        $this->assertStringContainsString('500000', $raw);
    }

    public function test_tenant_scoping_an_entity_of_another_business_is_never_recorded(): void
    {
        $mine = $this->makeSubscription();
        $theirs = $this->makeSubscription();
        $theirInvoice = $this->makeInvoice($theirs);

        // Right subscription of mine, but an invoice that belongs to another restaurant.
        event($this->lifecycle(E::INVOICE_ISSUED, $mine, $theirInvoice, "invoice-issued:{$theirInvoice}"));
        // A subscription id that belongs to another business than the event's.
        event(new E(E::CANCELLED, (string) $mine['business']->id, $theirs['id'], $theirs['id'], 'cancelled:x', $this->now));

        $this->assertSame(0, DB::table('commercial_notification_events')->count());
    }

    public function test_recorder_failure_is_logged_and_does_not_affect_the_financial_transaction(): void
    {
        $sub = $this->makeSubscription();
        $invoice = $this->makeInvoice($sub);
        $this->app->bind(SubscriptionNoticeRecorder::class, fn () => new class extends SubscriptionNoticeRecorder
        {
            public function record(E $lifecycle): ?CommercialNotificationEvent
            {
                throw new \RuntimeException('outbox down');
            }
        });
        Log::spy();

        DB::transaction(function () use ($invoice, $sub): void {
            DB::table('subscription_invoices')->where('id', $invoice)->update(['status' => 'paid', 'paid_at' => now()]);
            event($this->lifecycle(E::INVOICE_ISSUED, $sub, $invoice, "invoice-issued:{$invoice}"));
        });

        $this->assertSame('paid', DB::table('subscription_invoices')->where('id', $invoice)->value('status'));
        Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'subscription notice recording failed'))->once();
    }

    public function test_the_notice_is_recorded_only_after_the_financial_transaction_commits(): void
    {
        $sub = $this->makeSubscription();
        $invoice = $this->makeInvoice($sub);

        try {
            DB::transaction(function () use ($invoice, $sub): void {
                event($this->lifecycle(E::INVOICE_ISSUED, $sub, $invoice, "invoice-issued:{$invoice}"));
                throw new \RuntimeException('financial change failed');
            });
        } catch (\RuntimeException) {
        }

        // The financial transaction rolled back, so no notice for a fact that never happened.
        $this->assertSame(0, DB::table('commercial_notification_events')->count());
    }

    public function test_payg_notices_and_dispatcher_are_unchanged(): void
    {
        Queue::fake();
        config(['commercial_notifications.mode' => 'on']);
        $sub = $this->makeSubscription();
        $invoice = $this->makeInvoice($sub);
        event($this->lifecycle(E::INVOICE_ISSUED, $sub, $invoice, "invoice-issued:{$invoice}"));

        // The PAYG recorder still records an `on` event with its own deliveries.
        $event = app(PaygNotificationRecorder::class)->record([
            'business_id' => (string) $sub['business']->id, 'kind' => 'trial_ending_2d', 'dedupe_key' => 'trial:1', 'facts' => ['trial_ends_at' => $this->now->addDays(2)->toIso8601String()], 'occurred_at' => $this->now,
        ]);
        $this->assertNotNull($event);
        $this->assertSame('on', $event->generation_mode);
        $this->assertSame('on', NotificationMode::current());

        // The PAYG dispatcher never picks up a monthly event (observe) and the monthly mode does not influence the PAYG mode.
        $this->assertSame(0, DB::table('commercial_notification_deliveries')->join('commercial_notification_events as e', 'e.id', '=', 'event_id')->where('e.kind', E::INVOICE_ISSUED)->whereNotNull('next_attempt_at')->count());
        app(PaygNotificationDeliveryService::class)->dispatchDue();
        Queue::assertNothingPushed();
        config(['commercial_notifications.mode' => 'off', 'commercial_billing.monthly.notices_mode' => 'observe']);
        $this->assertSame('off', NotificationMode::current());
    }
}
