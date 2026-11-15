<?php

namespace Tests\Feature\Notifications;

use App\Domain\Agent\BotAlertService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Notifications\NoticeCopy;
use App\Domain\CommercialBilling\Notifications\NotificationMode;
use App\Domain\CommercialBilling\Notifications\PaygNoticeTransport;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor;
use App\Domain\CommercialBilling\Notifications\PaygNotificationRecorder;
use App\Domain\CommercialBilling\Notifications\RecipientSnapshotBuilder;
use App\Domain\CommercialBilling\Notifications\TrialNoticeDetector;
use App\Jobs\SendPaygNotification;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent as Event;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * B2 foundation + T35 trial notices. The feature is OFF by default; these tests switch it on only inside the test. The wording is a
 * placeholder (D2 unapproved) and email is only exercised through a transport SPY: no real mail is ever sent.
 */
class PaygTrialNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $ends;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->ends = CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC');
    }

    // ---- defaults and modes ------------------------------------------------------------------------------------------------

    public function test_everything_is_off_by_default_and_the_command_is_a_no_op(): void
    {
        $this->assertSame('off', NotificationMode::current());
        $this->assertFalse((bool) config('commercial_notifications.email_enabled'), 'no real email until the transport is approved');
        $business = $this->restaurant();

        $this->artisan('commercial:process-payg-notifications')->expectsOutput('PAYG notifications are off.')->assertSuccessful();
        $this->assertSame([0, 0], [Event::query()->count(), Delivery::query()->count()]);
        $this->assertSame([], $this->actingAs($this->member($business, 'owner'))->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data'));
    }

    public function test_an_unknown_mode_value_is_off(): void
    {
        foreach (['', 'ON ', 'yes', 'true', 'enabled'] as $value) {
            config(['commercial_notifications.mode' => $value]);
            $this->assertSame(strtolower(trim($value)) === 'on' ? 'on' : 'off', NotificationMode::current(), $value);
        }
    }

    // ---- the trial windows (T35) ----------------------------------------------------------------------------------------------

    public function test_the_trial_kind_follows_the_exact_instant_windows_and_never_fires_a_stale_notice(): void
    {
        $at = fn (string $modify) => $this->ends->modify($modify);

        $this->assertNull(TrialNoticeDetector::kindAt($this->ends, $at('-96 hours -1 second')));
        $this->assertSame(TrialNoticeDetector::D4, TrialNoticeDetector::kindAt($this->ends, $at('-96 hours')));
        $this->assertSame(TrialNoticeDetector::D4, TrialNoticeDetector::kindAt($this->ends, $at('-48 hours -1 second')));
        $this->assertSame(TrialNoticeDetector::D2, TrialNoticeDetector::kindAt($this->ends, $at('-48 hours')), 'D-4 is NOT produced once D-2 is due');
        $this->assertSame(TrialNoticeDetector::D2, TrialNoticeDetector::kindAt($this->ends, $at('-1 second')));
        $this->assertSame(TrialNoticeDetector::ENDED, TrialNoticeDetector::kindAt($this->ends, $this->ends));
        $this->assertSame(TrialNoticeDetector::ENDED, TrialNoticeDetector::kindAt($this->ends, $at('+72 hours -1 second')));
        $this->assertNull(TrialNoticeDetector::kindAt($this->ends, $at('+72 hours')), 'the ended notice is never sent late');
    }

    public function test_each_kind_is_recorded_exactly_once_however_often_the_scheduler_runs(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $owner = $this->member($business, 'owner');
        $processor = app(PaygNotificationProcessor::class);

        foreach (['-97 hours' => 0, '-95 hours' => 1, '-47 hours' => 2, '+1 minute' => 3] as $modify => $expectedTotal) {
            $now = $this->ends->modify($modify);
            $processor->run($now);
            $processor->run($now);
            $processor->run($now->addMinutes(5));
            $this->assertSame($expectedTotal, Event::query()->count(), $modify);
        }
        $this->assertEqualsCanonicalizing([TrialNoticeDetector::D4, TrialNoticeDetector::D2, TrialNoticeDetector::ENDED], Event::query()->pluck('kind')->all());
        $this->assertSame((string) $this->ends->getTimestamp(), Event::query()->value('dedupe_key'), 'keyed by the trial end');
        $this->assertNotNull($owner);
    }

    public function test_a_late_first_run_never_creates_the_missed_earlier_notices(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $this->restaurant();

        app(PaygNotificationProcessor::class)->run($this->ends->subHours(10));      // the scheduler was down until 10 h before the end

        $this->assertSame([TrialNoticeDetector::D2], Event::query()->pluck('kind')->all(), 'only the notice that applies now; no stale D-4');
    }

    public function test_only_approved_active_payg_restaurants_with_a_trial_get_notices(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $weekly = $this->restaurant(prepaid: false);
        $suspended = $this->restaurant();
        $suspended->forceFill(['is_active' => false])->save();
        $pending = $this->restaurant();
        $pending->forceFill(['approval_status' => 'pending'])->save();
        $noTrial = $this->restaurant();
        Business::withoutGlobalScopes()->whereKey($noTrial->id)->update(['trial_started_at' => null, 'trial_ends_at' => null]);
        $good = $this->restaurant();

        app(PaygNotificationProcessor::class)->run($this->ends->subHours(40));

        $this->assertSame([(string) $good->id], Event::query()->pluck('business_id')->map(fn ($id) => (string) $id)->all());
        $this->assertNotNull($weekly);
    }

    public function test_the_ended_notice_carries_the_funded_or_needs_top_up_facts_without_any_wording_decision(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $this->restaurant();

        app(PaygNotificationProcessor::class)->run($this->ends->addMinute());

        $facts = Event::query()->sole()->publicFacts();
        $this->assertSame(0, $facts['available_minor']);
        $this->assertTrue($facts['needs_top_up'], 'an unfunded wallet after the trial needs a top-up');
        $this->assertArrayNotHasKey('recipient_snapshot', $facts);
        $this->assertStringContainsString('ended', NoticeCopy::body(TrialNoticeDetector::ENDED, $facts, 'Test Kitchen'));
    }

    // ---- observe -> on safety (plan 3.7) ----------------------------------------------------------------------------------------

    public function test_observe_records_events_and_a_snapshot_but_no_deliveries_and_nothing_for_owners(): void
    {
        config(['commercial_notifications.mode' => 'observe']);
        $business = $this->restaurant();
        $owner = $this->member($business, 'owner');

        app(PaygNotificationProcessor::class)->run($this->ends->subHours(40));

        $event = Event::query()->sole();
        $this->assertSame('observe', $event->generation_mode);
        $this->assertNotEmpty($event->facts['recipient_snapshot']['recipients'], 'who would have been told is recorded for review');
        $this->assertSame(0, Delivery::query()->count());
        $this->assertSame([], $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data'));
    }

    public function test_events_recorded_while_observing_are_never_delivered_after_the_mode_becomes_on(): void
    {
        config(['commercial_notifications.mode' => 'observe', 'commercial_notifications.email_enabled' => true]);
        $business = $this->restaurant();
        $this->member($business, 'owner');
        $now = $this->ends->subHours(40);
        app(PaygNotificationProcessor::class)->run($now);
        $observed = Event::query()->sole();

        config(['commercial_notifications.mode' => 'on']);
        $spy = $this->transportSpy();
        for ($i = 0; $i < 3; $i++) {
            app(PaygNotificationProcessor::class)->run($now->addMinutes($i));
        }

        $this->assertSame(1, Event::query()->count(), 'the condition recorded in observe is not re-recorded as on');
        $this->assertSame('observe', $observed->fresh()->generation_mode, 'the marker is immutable');
        $this->assertSame(0, Delivery::query()->count());
        $this->assertSame(0, $spy->calls);
        $this->assertSame(0, app(PaygNotificationRecorder::class)->createDeliveries($observed), 'even the repair path refuses an observe event');
        $this->assertSame(0, app(PaygNotificationDeliveryService::class)->dispatchDue($now));
    }

    // ---- recipient snapshot, uniqueness, atomicity (plan 3.2.1-3.2.3) ------------------------------------------------------------------

    public function test_the_snapshot_lists_every_owner_once_holds_no_email_and_the_in_app_inbox(): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.email_enabled' => true]);
        $business = $this->restaurant();
        $verified = $this->member($business, 'owner');
        $unverified = $this->member($business, 'owner', verified: false);
        $this->member($business, 'manager');
        $event = $this->recordDraft($business, TrialNoticeDetector::D2);

        $recipients = collect($event->facts['recipient_snapshot']['recipients']);

        $this->assertEqualsCanonicalizing(['user:'.$verified->id, 'user:'.$unverified->id, 'business'], $recipients->pluck('recipient_key')->all());
        $this->assertSame('suppressed', $recipients->firstWhere('recipient_key', 'user:'.$unverified->id)['initial_status']);
        $this->assertSame('no_verified_email', $recipients->firstWhere('recipient_key', 'user:'.$unverified->id)['reason']);
        $this->assertStringNotContainsString('@', json_encode($event->facts['recipient_snapshot']), 'no email address or other PII in the snapshot');
        $this->assertEqualsCanonicalizing(['email|pending', 'email|suppressed', 'in_app|sent'], Delivery::query()->get()->map(fn ($d) => $d->channel.'|'.$d->status)->all());
    }

    public function test_with_email_not_enabled_every_email_delivery_is_suppressed_from_the_start(): void
    {
        config(['commercial_notifications.mode' => 'on']);                      // email_enabled stays false
        $business = $this->restaurant();
        $this->member($business, 'owner');
        $this->recordDraft($business, TrialNoticeDetector::D2);

        $email = Delivery::query()->where('channel', 'email')->sole();

        $this->assertSame([Delivery::SUPPRESSED, 'email_channel_not_enabled'], [$email->status, $email->suppression_reason]);
        $this->assertSame(0, app(PaygNotificationDeliveryService::class)->dispatchDue(CarbonImmutable::now()->addDay()));
    }

    public function test_no_owner_gives_one_suppressed_row_and_replay_adds_nothing(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $event = $this->recordDraft($business, TrialNoticeDetector::D2);
        $this->recordDraft($business, TrialNoticeDetector::D2);
        app(PaygNotificationRecorder::class)->createDeliveries($event);

        $this->assertSame(['business', 'no_recipient'], Delivery::query()->orderBy('recipient_key')->pluck('recipient_key')->all());
        $this->assertSame(1, Event::query()->count());
    }

    public function test_the_delivery_unique_index_rejects_a_duplicate_and_the_key_is_not_nullable(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $event = $this->recordDraft($business, TrialNoticeDetector::D2);
        $row = ['id' => (string) Str::uuid(), 'event_id' => $event->id, 'channel' => 'in_app', 'recipient_key' => 'business', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()];

        $this->expectException(QueryException::class);
        DB::table('commercial_notification_deliveries')->insert($row);
    }

    public function test_a_null_recipient_key_is_rejected(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $event = $this->recordDraft($this->restaurant(), TrialNoticeDetector::D2);

        $this->expectException(QueryException::class);
        DB::table('commercial_notification_deliveries')->insert(['id' => (string) Str::uuid(), 'event_id' => $event->id, 'channel' => 'email', 'recipient_key' => null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_new_owner_is_never_added_to_an_older_event_and_a_left_owner_is_never_replaced(): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.email_enabled' => true]);
        $business = $this->restaurant();
        $original = $this->member($business, 'owner');
        $event = $this->recordDraft($business, TrialNoticeDetector::D4);
        $snapshotBefore = $event->fresh()->facts['recipient_snapshot'];

        $newcomer = $this->member($business, 'owner');                                   // joins after the event
        BusinessMember::withoutGlobalScopes()->where('business_id', $business->id)->where('user_id', $original->id)->update(['is_active' => false]);   // leaves
        for ($i = 0; $i < 3; $i++) {
            $this->recordDraft($business, TrialNoticeDetector::D4);                       // replay
            app(PaygNotificationRecorder::class)->createDeliveries($event->fresh());       // repair
        }

        $this->assertSame($snapshotBefore, $event->fresh()->facts['recipient_snapshot'], 'the snapshot never changes');
        $keys = Delivery::query()->pluck('recipient_key')->all();
        $this->assertContains('user:'.$original->id, $keys);
        $this->assertNotContains('user:'.$newcomer->id, $keys);

        // The recorded owner is now inactive: suppressed at send time, with zero sends, and nobody replaces them.
        $spy = $this->transportSpy();
        CarbonImmutable::setTestNow($this->ends->subHours(60));
        $this->assertSame(1, app(PaygNotificationDeliveryService::class)->dispatchDue(), 'one queued job (sync queue in tests)');
        CarbonImmutable::setTestNow();
        $this->assertSame('recipient_inactive', Delivery::query()->where('recipient_key', 'user:'.$original->id)->value('suppression_reason'));
        $this->assertSame(0, $spy->calls);
    }

    public function test_a_missing_delivery_is_recreated_from_the_snapshot_not_from_todays_members(): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.email_enabled' => true]);
        $business = $this->restaurant();
        $original = $this->member($business, 'owner');
        $event = $this->recordDraft($business, TrialNoticeDetector::D4);
        $newcomer = $this->member($business, 'owner');
        Delivery::query()->where('recipient_key', 'user:'.$original->id)->delete();

        $created = app(PaygNotificationRecorder::class)->createDeliveries($event->fresh());

        $this->assertSame(1, $created);
        $keys = Delivery::query()->pluck('recipient_key')->all();
        $this->assertContains('user:'.$original->id, $keys);
        $this->assertNotContains('user:'.$newcomer->id, $keys);
    }

    public function test_a_corrupt_or_duplicate_snapshot_is_rejected_and_never_repaired_from_current_members(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $this->member($business, 'owner');
        $event = $this->recordDraft($business, TrialNoticeDetector::D4);
        DB::table('commercial_notification_events')->where('id', $event->id)->update(['facts' => json_encode(['trial_ends_at' => $this->ends->toIso8601String()])]);
        Delivery::query()->delete();

        $this->assertSame(1, app(PaygNotificationProcessor::class)->run(CarbonImmutable::now())['corrupt_events']);
        $this->assertSame(0, Delivery::query()->count(), 'no fallback to the current members');
        $this->expectException(\UnexpectedValueException::class);
        RecipientSnapshotBuilder::validated(['version' => 1, 'recipients' => [
            ['channel' => 'email', 'recipient_key' => 'business', 'initial_status' => 'pending'], ['channel' => 'email', 'recipient_key' => 'business', 'initial_status' => 'pending'],
        ]]);
    }

    public function test_a_failure_between_event_and_delivery_creation_rolls_both_back_and_a_retry_completes_them(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $this->member($business, 'owner');
        $crashing = new class(app(RecipientSnapshotBuilder::class)) extends PaygNotificationRecorder
        {
            public function createDeliveries(Event $event): int
            {
                throw new \RuntimeException('simulated crash after the event insert');
            }
        };

        try {
            $crashing->record($this->draft($business, TrialNoticeDetector::D2));
            $this->fail('the simulated crash must propagate');
        } catch (\RuntimeException) {
        }
        $this->assertSame([0, 0], [Event::query()->count(), Delivery::query()->count()], 'no event without its recipients');

        $this->recordDraft($business, TrialNoticeDetector::D2);
        $this->assertSame([1, 2], [Event::query()->count(), Delivery::query()->count()], 'the retry creates the event and the complete set once');
    }

    public function test_events_are_immutable(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $event = $this->recordDraft($this->restaurant(), TrialNoticeDetector::D2);

        $this->expectException(\LogicException::class);
        $event->update(['facts' => ['changed' => true]]);
    }

    // ---- delivery state machine (plan 3.8) -----------------------------------------------------------------------------------------

    public function test_a_due_email_is_claimed_once_sent_once_with_no_transaction_open_during_the_send(): void
    {
        [$delivery] = $this->pendingEmail();
        $spy = $this->transportSpy();
        $service = app(PaygNotificationDeliveryService::class);
        $now = $this->ends->subHours(60);
        $baseline = DB::transactionLevel();   // RefreshDatabase wraps each test in one transaction

        $this->assertSame('sent', $service->process($delivery->id, $now));
        $this->assertSame('not_claimed', $service->process($delivery->id, $now), 'a terminal delivery is never claimed again');

        $this->assertSame(1, $spy->calls);
        $this->assertSame([$baseline], $spy->transactionLevels, 'no database transaction is open while the transport runs');
        $fresh = $delivery->fresh();
        $this->assertSame([Delivery::SENT, 1, null, null], [$fresh->status, $fresh->attempts, $fresh->claim_token, $fresh->lease_expires_at]);
    }

    public function test_a_stale_trial_notice_is_cancelled_before_any_send(): void
    {
        [$delivery] = $this->pendingEmail();
        $spy = $this->transportSpy();

        $outcome = app(PaygNotificationDeliveryService::class)->process($delivery->id, $this->ends->subHours(10));   // a D-4 notice, now inside D-2

        $this->assertSame('aborted_cancelled', $outcome);
        $this->assertSame([Delivery::CANCELLED, 'stale', 0], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason, $spy->calls]);
    }

    public function test_recipient_changes_suppress_at_send_time_with_zero_sends(): void
    {
        foreach (['lost verification' => 'no_verified_email_at_send', 'deactivated' => 'recipient_inactive', 'demoted' => 'no_longer_owner'] as $case => $reason) {
            [$delivery, $owner] = $this->pendingEmail();
            match ($case) {
                'lost verification' => $owner->forceFill(['email_verified_at' => null])->save(),
                'deactivated' => BusinessMember::withoutGlobalScopes()->where('user_id', $owner->id)->update(['is_active' => false]),
                'demoted' => BusinessMember::withoutGlobalScopes()->where('user_id', $owner->id)->update(['role' => 'manager']),
            };
            $spy = $this->transportSpy();

            $outcome = app(PaygNotificationDeliveryService::class)->process($delivery->id, $this->ends->subHours(60));

            $this->assertSame('aborted_suppressed', $outcome, $case);
            $this->assertSame([Delivery::SUPPRESSED, $reason, 0], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason, $spy->calls], $case);
        }
    }

    public function test_switching_the_mode_off_after_the_claim_releases_the_delivery_without_sending_and_refunds_the_attempt(): void
    {
        [$delivery] = $this->pendingEmail();
        $spy = $this->transportSpy();
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'update "commercial_notification_deliveries"') && str_contains($query->sql, '"claim_token"')) {
                config(['commercial_notifications.mode' => 'observe']);       // flipped right after the claim commits
            }
        });

        $outcome = app(PaygNotificationDeliveryService::class)->process($delivery->id, $this->ends->subHours(60));

        $fresh = $delivery->fresh();
        $this->assertSame('aborted_pending', $outcome);
        $this->assertSame([Delivery::PENDING, 0, null, 0], [$fresh->status, $fresh->attempts, $fresh->claim_token, $spy->calls], 'released, not cancelled, attempt refunded');
    }

    public function test_an_unusable_mail_transport_suppresses_without_sending(): void
    {
        [$delivery] = $this->pendingEmail();
        $spy = $this->transportSpy();
        config(['mail.default' => 'log']);
        $previous = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $outcome = app(PaygNotificationDeliveryService::class)->process($delivery->id, $this->ends->subHours(60));
        } finally {
            $this->app['env'] = $previous;
        }

        $this->assertSame('aborted_suppressed', $outcome);
        $this->assertSame([Delivery::SUPPRESSED, 'mailer_not_configured', 0], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason, $spy->calls]);
    }

    public function test_a_transient_failure_backs_off_retries_and_ends_failed_at_the_attempt_limit(): void
    {
        [$delivery] = $this->pendingEmail();
        $this->transportSpy(fail: true);
        $service = app(PaygNotificationDeliveryService::class);
        $now = $this->ends->subHours(95);

        $this->assertSame('retry', $service->process($delivery->id, $now));
        $this->assertSame([Delivery::PENDING, 1], [$delivery->fresh()->status, $delivery->fresh()->attempts]);
        $this->assertSame($now->addSeconds(60)->getTimestamp(), $delivery->fresh()->next_attempt_at->getTimestamp());
        $this->assertSame('not_claimed', $service->process($delivery->id, $now), 'not due yet');

        $max = (int) config('commercial_notifications.max_attempts');
        for ($attempt = 2; $attempt <= $max; $attempt++) {
            $now = $now->addHours(7);
            $outcome = $service->process($delivery->id, $now);
        }
        $fresh = $delivery->fresh();
        $this->assertSame('failed', $outcome);
        $this->assertSame([Delivery::FAILED, $max], [$fresh->status, $fresh->attempts]);
        $this->assertStringNotContainsString('@', (string) $fresh->last_error, 'no email address is kept in the error');
        $this->assertSame('not_claimed', $service->process($delivery->id, $now->addHours(7)), 'a terminal state never changes');
    }

    public function test_an_expired_lease_is_recovered_and_a_late_finisher_cannot_overwrite_the_newer_outcome(): void
    {
        [$delivery] = $this->pendingEmail();
        $now = $this->ends->subHours(60);
        $later = $now->addHour();
        $service = null;
        $spy = $this->transportSpy(during: function () use (&$service, $delivery, $later) {
            // While the first worker is "stuck" in the transport, its lease expires and a second worker takes over and sends.
            $service->recoverExpiredLeases($later);
            $service->process($delivery->id, $later);
        });
        $service = app(PaygNotificationDeliveryService::class);

        $outcome = $service->process($delivery->id, $now);

        $this->assertSame('lease_lost', $outcome, 'the late finisher writes nothing');
        $this->assertSame(2, $spy->calls, 'the documented at-least-once duplicate window: both attempts reached the transport');
        $this->assertSame([Delivery::SENT, 2], [$delivery->fresh()->status, $delivery->fresh()->attempts]);
    }

    public function test_a_crashed_worker_lease_returns_to_pending_or_fails_when_attempts_are_used_up(): void
    {
        [$a] = $this->pendingEmail();
        [$b] = $this->pendingEmail();
        $past = $this->ends->subDay();
        DB::table('commercial_notification_deliveries')->where('id', $a->id)->update(['status' => 'sending', 'claim_token' => (string) Str::uuid(), 'lease_expires_at' => $past, 'attempts' => 1]);
        DB::table('commercial_notification_deliveries')->where('id', $b->id)->update(['status' => 'sending', 'claim_token' => (string) Str::uuid(), 'lease_expires_at' => $past, 'attempts' => (int) config('commercial_notifications.max_attempts')]);
        $service = app(PaygNotificationDeliveryService::class);

        $this->assertSame(2, $service->recoverExpiredLeases($this->ends));
        $this->assertSame(0, $service->recoverExpiredLeases($this->ends), 'idempotent');
        $this->assertSame([Delivery::PENDING, null], [$a->fresh()->status, $a->fresh()->claim_token]);
        $this->assertSame(Delivery::FAILED, $b->fresh()->status);
    }

    public function test_a_failed_delivery_raises_the_internal_alert_only_while_notifications_are_on(): void
    {
        [$delivery] = $this->pendingEmail();
        DB::table('commercial_notification_deliveries')->where('id', $delivery->id)->update(['status' => 'failed', 'updated_at' => now()]);

        $this->assertArrayHasKey('payg_notice_delivery_failing', app(BotAlertService::class)->problems());
        config(['commercial_notifications.mode' => 'off']);
        $this->assertArrayNotHasKey('payg_notice_delivery_failing', app(BotAlertService::class)->problems());
    }

    // ---- in-app API ------------------------------------------------------------------------------------------------------------------

    public function test_the_in_app_notices_are_tenant_scoped_role_scoped_and_never_show_the_snapshot(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $a = $this->restaurant();
        $b = $this->restaurant();
        $ownerA = $this->member($a, 'owner');
        $managerA = $this->member($a, 'manager');
        $operatorA = $this->member($a, 'operator');
        $ownerB = $this->member($b, 'owner');
        app(PaygNotificationProcessor::class)->run($this->ends->subHours(40));
        CarbonImmutable::setTestNow($this->ends->subHours(40));

        foreach ([$ownerA, $managerA] as $user) {
            $data = $this->actingAs($user)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data');
            $this->assertCount(1, $data);
            $this->assertSame([TrialNoticeDetector::D2, true], [$data[0]['kind'], $data[0]['applies']]);
            $this->assertArrayNotHasKey('recipient_snapshot', $data[0]['facts']);
            $this->assertStringNotContainsString((string) $ownerB->id, json_encode($data));
        }
        $this->actingAs($operatorA)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
        $this->actingAs($ownerB)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
        CarbonImmutable::setTestNow();
    }

    // ---- queued delivery + sweeper (review finding 1) -----------------------------------------------------------------------------------

    public function test_the_scheduled_pass_only_dispatches_bounded_jobs_and_never_sends_synchronously(): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.email_enabled' => true, 'commercial_notifications.batch' => 2]);
        Carbon::setTestNow($this->ends->subHours(60));
        $spy = $this->transportSpy();
        Queue::fake();
        foreach (range(1, 3) as $i) {
            $business = $this->restaurant();
            $this->member($business, 'owner');
        }

        $first = app(PaygNotificationProcessor::class)->run();
        $this->assertSame([3, 2, 0], [Event::query()->count(), $first['dispatched'], $spy->calls], 'bounded to the batch; the scheduler itself never calls the transport');
        Queue::assertPushed(SendPaygNotification::class, 2);

        $second = app(PaygNotificationProcessor::class)->run();
        $this->assertSame(1, $second['dispatched'], 'the two already-dispatched deliveries are held; only the remaining one is queued');
        $this->assertSame(0, app(PaygNotificationProcessor::class)->run()['dispatched'], 'nothing is queued twice while the jobs are in flight');

        Carbon::setTestNow($this->ends->subHours(60)->addSeconds(301));     // the jobs were lost from the queue: the sweeper re-dispatches (bounded)
        $this->assertSame(2, app(PaygNotificationProcessor::class)->run()['dispatched']);
        $this->assertSame(0, $spy->calls);
        Carbon::setTestNow();
    }

    public function test_the_job_sends_once_even_if_it_runs_twice_and_its_retries_belong_to_the_state_machine(): void
    {
        [$delivery] = $this->pendingEmail();
        $spy = $this->transportSpy();
        Carbon::setTestNow($this->ends->subHours(60));
        $job = new SendPaygNotification((string) $delivery->id);

        $job->handle(app(PaygNotificationDeliveryService::class));
        $job->handle(app(PaygNotificationDeliveryService::class));     // a duplicate / late job

        $this->assertSame([1, Delivery::SENT], [$spy->calls, $delivery->fresh()->status]);
        $this->assertSame(1, $job->tries, 'the framework never retries: backoff lives in next_attempt_at');
        $this->assertSame('default', config('commercial_notifications.queue'));
        Carbon::setTestNow();
    }

    public function test_a_failed_job_attempt_is_re_dispatched_by_the_sweeper_after_its_backoff(): void
    {
        [$delivery] = $this->pendingEmail();
        $this->transportSpy(fail: true);
        Carbon::setTestNow($this->ends->subHours(90));
        Queue::fake();
        $service = app(PaygNotificationDeliveryService::class);
        $this->assertSame(1, $service->dispatchDue());
        (new SendPaygNotification((string) $delivery->id))->handle($service);
        $this->assertSame([Delivery::PENDING, 1], [$delivery->fresh()->status, $delivery->fresh()->attempts]);

        $this->assertSame(0, $service->dispatchDue(), 'still held and not yet due');
        Carbon::setTestNow($this->ends->subHours(90)->addSeconds(400));
        $this->assertSame(1, $service->dispatchDue(), 'due after the backoff and the hold: dispatched again');
        Carbon::setTestNow();
    }

    // ---- completeness scan cannot starve (review finding 2) ---------------------------------------------------------------------------------

    public function test_the_completeness_repair_reaches_every_event_even_with_more_than_500(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $seed = $this->recordDraft($business, TrialNoticeDetector::D4);
        $rows = [];
        foreach (range(1, 600) as $i) {
            $rows[] = ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'kind' => TrialNoticeDetector::D4, 'dedupe_key' => 'bulk-'.$i,
                'facts' => json_encode($seed->facts), 'generation_mode' => 'on', 'occurred_at' => now()->toDateTimeString(), 'created_at' => now()->addSeconds($i)->toDateTimeString()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('commercial_notification_events')->insert($chunk);
        }
        Delivery::query()->delete();
        $this->assertSame(601, Event::query()->count());

        $stats = app(PaygNotificationProcessor::class)->run(CarbonImmutable::now()->addDay());

        $this->assertSame(1202, $stats['repaired_deliveries'], 'two rows (no_recipient + in-app) for each of the 601 events: none starved behind the first 500');
        $newest = Event::query()->orderByDesc('created_at')->first();
        $this->assertSame(2, Delivery::query()->where('event_id', $newest->id)->count(), 'the NEWEST event is repaired too');
        $this->assertSame(0, app(PaygNotificationProcessor::class)->run(CarbonImmutable::now()->addDay())['repaired_deliveries'], 'idempotent');
    }

    // ---- the API follows the current mode (review finding 3) ----------------------------------------------------------------------------------

    public function test_the_api_follows_the_current_mode_through_every_transition_and_never_shows_observe_events(): void
    {
        $business = $this->restaurant();
        $owner = $this->member($business, 'owner');
        $api = fn () => collect($this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data'))->pluck('kind')->all();

        config(['commercial_notifications.mode' => 'observe']);
        $this->recordDraft($business, TrialNoticeDetector::D4);                      // generated while only observing
        $this->assertSame([], $api(), 'observe: nothing is shown');

        config(['commercial_notifications.mode' => 'on']);
        $this->assertSame([], $api(), 'observe -> on: the observed event is NOT exposed');
        $this->recordDraft($business, TrialNoticeDetector::D2);                      // generated while on
        $this->assertSame([TrialNoticeDetector::D2], $api(), 'on: only the on-generated event');

        config(['commercial_notifications.mode' => 'observe']);
        $this->assertSame([], $api(), 'on -> observe: hidden at once');
        config(['commercial_notifications.mode' => 'off']);
        $this->assertSame([], $api(), 'off: hidden');
        config(['commercial_notifications.mode' => 'on']);
        $this->assertSame([TrialNoticeDetector::D2], $api(), 'off -> on: the on event is back, the observed one still is not');
        $this->assertSame(2, Event::query()->count(), 'nothing was deleted or re-labelled by the mode changes');
    }

    // ---- provisional wording is accurate (review finding 4) -------------------------------------------------------------------------------------

    public function test_the_provisional_copy_is_date_based_and_does_not_overstate_what_the_wallet_blocks(): void
    {
        $facts = ['trial_ends_at' => $this->ends->toIso8601String(), 'timezone' => 'Asia/Karachi', 'needs_top_up' => true];

        foreach ([TrialNoticeDetector::D4, TrialNoticeDetector::D2] as $kind) {
            $subject = NoticeCopy::subject($kind, $facts);
            $this->assertStringContainsString('15 Dec 2026', $subject);
            $this->assertDoesNotMatchRegularExpression('/\bin \d+ days?\b/i', $subject, 'no relative time: the notice may be delivered later');
            $this->assertSame($subject, NoticeCopy::subject($kind, $facts), 'the subject does not depend on when it is sent');
        }
        $this->assertSame('Your OrderPilot free trial has ended', NoticeCopy::subject(TrialNoticeDetector::ENDED, $facts));
        $this->assertStringNotContainsString('in 4 days', NoticeCopy::subject(TrialNoticeDetector::D4));

        $body = NoticeCopy::body(TrialNoticeDetector::D2, $facts, 'Test Kitchen');
        $this->assertStringContainsString('paid WhatsApp AI orders', $body);
        $this->assertStringContainsString('QR or web ordering', $body, 'QR/web ordering is distinguished, not claimed blocked');
        $this->assertDoesNotMatchRegularExpression('/keep taking orders|stop taking orders|cannot take orders|orders will stop/i', $body);
        $this->assertStringContainsString('when this notice was prepared', $body, 'the wallet statement is dated, not asserted as current');

        $funded = NoticeCopy::body(TrialNoticeDetector::D2, ['needs_top_up' => false] + $facts, 'Test Kitchen');
        $this->assertStringNotContainsString('wallet did not yet have enough', $funded);
        $this->assertStringContainsString('QR or web ordering', $funded);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------------------------------

    private function restaurant(bool $prepaid = true): Business
    {
        $business = Business::create([
            'name' => 'Notice '.uniqid(), 'slug' => 'notice-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        $business->forceFill(['trial_started_at' => $this->ends->subDays(14), 'trial_ends_at' => $this->ends])->save();
        if ($prepaid) {
            app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $this->ends->subDays(14), $this->ends);
            $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        }

        return $business->fresh();
    }

    private function member(Business $business, string $role, bool $verified = true): User
    {
        $user = User::factory()->create(['email_verified_at' => $verified ? now() : null]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    /** @return array{business_id: string, kind: string, dedupe_key: string, facts: array<string, mixed>, occurred_at: CarbonImmutable} */
    private function draft(Business $business, string $kind): array
    {
        return ['business_id' => (string) $business->id, 'kind' => $kind, 'dedupe_key' => (string) $this->ends->getTimestamp(), 'occurred_at' => $this->ends->subHours(96),
            'facts' => ['trial_ends_at' => $this->ends->toIso8601String(), 'timezone' => 'Asia/Karachi', 'available_minor' => 0, 'admission_floor_minor' => null, 'needs_top_up' => null]];
    }

    private function recordDraft(Business $business, string $kind): Event
    {
        return app(PaygNotificationRecorder::class)->record($this->draft($business, $kind));
    }

    /** A pending email delivery of a D-4 notice to a verified owner (email enabled, mode on). @return array{0: Delivery, 1: User} */
    private function pendingEmail(): array
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.email_enabled' => true]);
        $business = $this->restaurant();
        $owner = $this->member($business, 'owner');
        $this->recordDraft($business, TrialNoticeDetector::D4);

        return [Delivery::query()->where('channel', 'email')->where('recipient_user_id', $owner->id)->firstOrFail(), $owner];
    }

    /** Replaces the transport with a spy (never sends anything). */
    private function transportSpy(bool $fail = false, ?\Closure $during = null): object
    {
        $spy = new class($fail, $during) implements PaygNoticeTransport
        {
            public int $calls = 0;

            /** @var list<int> */
            public array $transactionLevels = [];

            public function __construct(private readonly bool $fail, private readonly ?\Closure $during) {}

            public function send(Delivery $delivery, Event $event, User $recipient, string $businessName): void
            {
                $this->calls++;
                $this->transactionLevels[] = DB::transactionLevel();
                if ($this->during !== null && $this->calls === 1) {
                    ($this->during)();
                }
                if ($this->fail) {
                    throw new \RuntimeException('smtp refused for '.$recipient->email);
                }
            }
        };
        $this->app->instance(PaygNoticeTransport::class, $spy);
        $this->app->forgetInstance(PaygNotificationDeliveryService::class);
        $this->app->forgetInstance(PaygNotificationProcessor::class);

        return $spy;
    }
}
