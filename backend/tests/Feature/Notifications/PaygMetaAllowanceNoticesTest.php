<?php

namespace Tests\Feature\Notifications;

use App\Domain\Agent\BotAlertService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Notifications\MetaAllowanceNoticeDetector;
use App\Domain\CommercialBilling\Notifications\NoticeCopy;
use App\Domain\CommercialBilling\Notifications\PaygNoticeTransport;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor;
use App\Jobs\SendPaygNotification;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent as Event;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Meta service-message allowance notices (decision D9). Customer notices need a PROVEN WABA-local billing month, a stable
 * restaurant_direct owner and reliable evidence; otherwise they fail closed. OrderPilot-billed numbers and every evidence gap are
 * SuperAdmin-internal only. The WABA timezone map is operator-attested test data here; the Meta pricing/timezone facts are in the
 * detector docblock and the PR. Wording is provisional and every switch is off by default.
 */
class PaygMetaAllowanceNoticesTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'commercial_billing.prepaid_enabled' => true, 'services.meta.billing_capture_enabled' => true, 'services.meta.free_service_messages_per_number_month' => 1000,
        ]);
        $this->now = CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC');
        Carbon::setTestNow($this->now);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function on(array $zones = ['waba-1' => 'Asia/Karachi']): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.meta.enabled' => true, 'commercial_notifications.meta.waba_timezones' => $zones]);
    }

    private function pass(): array
    {
        return app(PaygNotificationProcessor::class)->run();
    }

    private function kinds(): array
    {
        return Event::query()->whereIn('kind', MetaAllowanceNoticeDetector::KINDS)->pluck('kind')->all();
    }

    // ---- defaults, evidence gates ------------------------------------------------------------------------------------------------------------

    public function test_meta_notices_are_off_by_default_and_need_their_own_switch(): void
    {
        $this->assertFalse(config('commercial_notifications.meta.enabled'));
        $this->assertSame([], config('commercial_notifications.meta.waba_timezones'), 'no timezone is attested by default');
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 1000, '2026-12-05 09:00:00');

        config(['commercial_notifications.mode' => 'on']);                       // mode on, meta switch off
        $this->pass();

        $this->assertSame([], $this->kinds());
        $this->assertSame([], array_filter(array_keys(app(BotAlertService::class)->problems()), fn ($k) => str_starts_with($k, 'payg_meta')), 'no internal problem either while the switch is off');
    }

    public function test_capture_off_or_no_evidence_is_not_eligible(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->pass();
        $this->assertSame([], $this->kinds(), 'no evidence at all');

        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 1000, '2026-12-05 09:00:00');
        config(['services.meta.billing_capture_enabled' => false]);
        $this->pass();
        $this->assertSame([], $this->kinds(), 'capture disabled');

        config(['services.meta.billing_capture_enabled' => true]);
        $this->pass();
        $this->assertCount(2, $this->kinds(), 'with capture on the same evidence is eligible');
    }

    // ---- exact thresholds ----------------------------------------------------------------------------------------------------------------------

    public function test_the_799_800_999_1000_boundaries_are_exact(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 799, '2026-12-05 09:00:00');
        $this->pass();
        $this->assertSame([], $this->kinds(), '799');

        $this->deliver($b, 'pn-1', 1, '2026-12-06 09:00:00', 'm800-');
        $this->pass();
        $this->pass();
        $this->assertSame([MetaAllowanceNoticeDetector::A80], $this->kinds(), '800 = exactly 80 %');

        $this->deliver($b, 'pn-1', 199, '2026-12-07 09:00:00', 'm999-');
        $this->pass();
        $this->assertSame([MetaAllowanceNoticeDetector::A80], $this->kinds(), '999');

        $this->deliver($b, 'pn-1', 1, '2026-12-08 09:00:00', 'm1000-');
        $this->pass();
        $this->pass();
        $this->assertEqualsCanonicalizing([MetaAllowanceNoticeDetector::A80, MetaAllowanceNoticeDetector::A100], $this->kinds(), '1000 = the reference limit, once');
        $this->assertSame(2, Event::query()->whereIn('kind', MetaAllowanceNoticeDetector::KINDS)->count());
    }

    public function test_integer_arithmetic_for_a_configured_allowance_that_does_not_divide_evenly(): void
    {
        config(['services.meta.free_service_messages_per_number_month' => 7]);        // 80 % of 7 = 5.6 -> the 6th message
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 5, '2026-12-05 09:00:00');
        $this->pass();
        $this->assertSame([], $this->kinds());

        $this->deliver($b, 'pn-1', 1, '2026-12-06 09:00:00', 'six-');
        $this->pass();
        $this->assertSame([MetaAllowanceNoticeDetector::A80], $this->kinds());
    }

    public function test_both_thresholds_first_seen_together_are_one_combined_notification(): void
    {
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $owner = $this->member($b, 'owner');
        $manager = $this->member($b, 'manager');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 1000, '2026-12-05 09:00:00');

        $this->pass();

        $e80 = Event::query()->where('kind', MetaAllowanceNoticeDetector::A80)->sole();
        $this->assertSame(MetaAllowanceNoticeDetector::A100, $e80->facts['combined_into']);
        $this->assertSame([MetaAllowanceNoticeDetector::A100], array_column($this->api($manager, $b), 'kind'), 'one combined notice in-app');
        $this->assertNotNull($owner);
    }

    // ---- counting rules ----------------------------------------------------------------------------------------------------------------------------

    public function test_only_delivered_service_messages_count_never_attempts_failed_sent_only_duplicates_or_other_categories(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 799, '2026-12-05 09:00:00');
        $this->deliver($b, 'pn-1', 300, '2026-12-05 10:00:00', 'util-', 'utility');                  // other category
        $this->deliver($b, 'pn-1', 100, '2026-12-05 11:00:00', 'sent-', 'service', 'sent');          // send attempts only
        $this->deliver($b, 'pn-1', 100, '2026-12-05 12:00:00', 'fail-', 'service', 'failed');        // failed only
        foreach (range(1, 50) as $i) {                                                                // the SAME message delivered AND read (duplicate statuses)
            $this->deliver($b, 'pn-1', 1, '2026-12-05 13:00:00', "dup-{$i}-", 'service', 'delivered');
            $this->deliver($b, 'pn-1', 1, '2026-12-05 13:05:00', "dup-{$i}-", 'service', 'read');
        }
        $this->pass();

        // 799 + 50 distinct duplicated messages = 849 >= 800 -> the 80 % notice, with the exact distinct count.
        $facts = Event::query()->where('kind', MetaAllowanceNoticeDetector::A80)->sole()->publicFacts();
        $this->assertSame(849, $facts['observed_service_messages']);
        $this->assertSame([MetaAllowanceNoticeDetector::A80], $this->kinds());
    }

    public function test_numbers_have_independent_counters(): void
    {
        $this->on(['waba-1' => 'Asia/Karachi', 'waba-2' => 'Asia/Karachi']);
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->second($b, 'pn-2', 'waba-2');
        $this->direct($b, 'pn-1');
        $this->direct($b, 'pn-2');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');
        $this->deliver($b, 'pn-2', 799, '2026-12-05 09:00:00');                                       // the restaurant total (1,599) is irrelevant

        $this->pass();

        $events = Event::query()->whereIn('kind', MetaAllowanceNoticeDetector::KINDS)->get();
        $this->assertCount(1, $events);
        $this->assertSame('pn-1', $events[0]->facts['phone_number_id']);
    }

    // ---- WABA-local month (mandatory correctness gate) ---------------------------------------------------------------------------------------

    public function test_the_billing_month_is_the_waba_local_month_converted_to_exact_utc_instants(): void
    {
        $detector = app(MetaAllowanceNoticeDetector::class);
        config(['commercial_notifications.meta.waba_timezones' => ['w-pk' => 'Asia/Karachi', 'w-ny' => 'America/New_York', 'w-hi' => 'Pacific/Honolulu']]);

        $pk = $detector->period('w-pk', CarbonImmutable::parse('2027-01-02 00:00:00', 'UTC'));
        $this->assertSame(['2026-12-31T19:00:00+00:00', '2027-01-31T19:00:00+00:00'], [$pk['start']->toIso8601String(), $pk['end']->toIso8601String()], 'UTC+5: local January starts 19:00 UTC the day before');
        $ny = $detector->period('w-ny', CarbonImmutable::parse('2027-03-15 12:00:00', 'UTC'));
        $this->assertSame(['2027-03-01T05:00:00+00:00', '2027-04-01T04:00:00+00:00'], [$ny['start']->toIso8601String(), $ny['end']->toIso8601String()], 'DST: EST at the start, EDT at the end of March');
        $hi = $detector->period('w-hi', CarbonImmutable::parse('2027-01-01 02:00:00', 'UTC'));
        $this->assertSame('2026-12-01T10:00:00+00:00', $hi['start']->toIso8601String(), 'UTC-10: it is still December locally');
        $this->assertNull($detector->period('w-unknown', $this->now), 'no attested timezone: no period, never UTC');
        config(['commercial_notifications.meta.waba_timezones' => ['w-bad' => 'Mars/Phobos', 'w-empty' => '']]);
        $this->assertNull($detector->period('w-bad', $this->now));
        $this->assertNull($detector->period('w-empty', $this->now));
    }

    public function test_utc_boundary_mismatch_messages_belong_to_the_local_month_not_the_utc_month(): void
    {
        $this->on(['waba-1' => 'Asia/Karachi']);
        Carbon::setTestNow($this->now = CarbonImmutable::parse('2027-01-02 10:00:00', 'UTC'));
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-31 20:00:00');            // December in UTC, but 01:00 on 1 January in Karachi

        $this->pass();

        $event = Event::query()->where('kind', MetaAllowanceNoticeDetector::A80)->sole();
        $this->assertSame('2026-12-31T19:00:00+00:00', $event->facts['period_start']);
        $this->assertSame(800, $event->facts['observed_service_messages'], 'counted in the local January, which a UTC month would have missed');

        // The same evidence under a UTC-10 WABA is December locally: nothing in the current (January) period.
        Event::query()->delete();
        $this->on(['waba-1' => 'Pacific/Honolulu']);
        Carbon::setTestNow($this->now = CarbonImmutable::parse('2027-01-02 10:00:00', 'UTC'));
        $this->pass();
        $this->assertSame([], $this->kinds());
    }

    public function test_rollover_to_a_new_local_month_restarts_the_counter_and_makes_the_old_notice_stale(): void
    {
        $this->on(['waba-1' => 'Asia/Karachi']);
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-10-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');
        $this->pass();
        $old = Event::query()->where('kind', MetaAllowanceNoticeDetector::A80)->sole();
        $this->assertNull(app(PaygNotificationDeliveryService::class)->staleReason($old, CarbonImmutable::now()));

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-31 19:30:00', 'UTC'));        // 00:30 on 1 January in Karachi: a new period
        $this->pass();

        $this->assertSame('stale', app(PaygNotificationDeliveryService::class)->staleReason($old->fresh(), CarbonImmutable::now()));
        $this->assertSame(1, Event::query()->whereIn('kind', MetaAllowanceNoticeDetector::KINDS)->count(), 'the new month starts from zero');
        $this->deliver($b, 'pn-1', 800, '2027-01-05 09:00:00', 'jan-');
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-10 10:00:00', 'UTC'));
        $this->pass();
        $this->assertSame(2, Event::query()->where('kind', MetaAllowanceNoticeDetector::A80)->count(), 'a different period key: a new notice');
    }

    public function test_an_unresolved_or_invalid_waba_timezone_fails_closed_with_an_internal_gap(): void
    {
        [$b] = $this->restaurant('pn-z', 'waba-1');
        $this->direct($b, 'pn-z');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-z', 1000, '2026-12-05 09:00:00');

        // Empty (the repository stores no WABA timezone), an invalid IANA name, a non-IANA offset, and a map for a different WABA.
        foreach ([[], ['waba-1' => 'Mars/Phobos'], ['waba-1' => 'UTC-5'], ['other-waba' => 'Asia/Karachi']] as $zones) {
            $this->on($zones);
            $this->pass();
            $this->assertSame([], $this->kinds(), json_encode($zones));
            $gaps = array_keys(array_filter(app(BotAlertService::class)->problems(), fn ($m, $k) => str_starts_with($k, 'payg_meta_gap:'), ARRAY_FILTER_USE_BOTH));
            $this->assertSame(['payg_meta_gap:waba_timezone_unresolved'], $gaps, json_encode($zones));
        }
    }

    public function test_a_number_whose_connection_has_no_waba_id_fails_closed(): void
    {
        $this->on(['waba-1' => 'Asia/Karachi']);
        [$b, $c] = $this->restaurant('pn-1', 'waba-1');
        $c->forceFill(['meta_waba_id' => null])->save();                       // the schema allows one connection per number and per WABA; a missing WABA id is the unresolved case
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 1000, '2026-12-05 09:00:00');

        $this->pass();

        $this->assertSame([], $this->kinds());
        $this->assertArrayHasKey('payg_meta_gap:waba_unresolved', app(BotAlertService::class)->problems());
    }

    // ---- billing ownership ---------------------------------------------------------------------------------------------------------------------

    public function test_an_unknown_billing_owner_is_an_internal_gap_only(): void
    {
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $owner = $this->member($b, 'owner');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 1000, '2026-12-05 09:00:00');                  // no ownership record: unknown

        $this->pass();

        $this->assertSame([0, 0], [Event::query()->count(), Delivery::query()->count()]);
        $this->assertArrayHasKey('payg_meta_gap:billing_owner_unknown', app(BotAlertService::class)->problems());
        $this->assertSame([], $this->api($owner, $b));
    }

    public function test_an_orderpilot_billed_number_is_internal_only_and_never_reaches_the_restaurant(): void
    {
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $owner = $this->member($b, 'owner');
        $this->owner($b, 'pn-1', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 1000, '2026-12-05 09:00:00');

        $this->pass();
        $problems = array_keys(app(BotAlertService::class)->problems());

        $this->assertSame([0, 0], [Event::query()->count(), Delivery::query()->count()], 'no event, no delivery, no email');
        $this->assertContains('payg_meta_internal:'.CarbonImmutable::parse('2026-11-30 19:00:00', 'UTC')->getTimestamp().'-'.CarbonImmutable::parse('2026-12-31 19:00:00', 'UTC')->getTimestamp().':80', $problems);
        $this->assertContains('payg_meta_internal:'.CarbonImmutable::parse('2026-11-30 19:00:00', 'UTC')->getTimestamp().'-'.CarbonImmutable::parse('2026-12-31 19:00:00', 'UTC')->getTimestamp().':100', $problems);
        $this->assertSame([], $this->api($owner, $b));
        $this->assertSame(0, DB::table('wallet_transactions')->count(), 'nothing is charged to the restaurant');
    }

    public function test_a_direct_billed_number_is_eligible_and_visible_to_owners_and_managers_only(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $other = $this->restaurant('pn-9', 'waba-9', 'wa-9')[0];
        $owner = $this->member($b, 'owner');
        $manager = $this->member($b, 'manager');
        $operator = $this->member($b, 'operator');
        $otherOwner = $this->member($other, 'owner');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');

        $this->pass();

        foreach ([$owner, $manager] as $user) {
            $rows = $this->api($user, $b);
            $this->assertSame([MetaAllowanceNoticeDetector::A80], array_column($rows, 'kind'));
            $this->assertTrue($rows[0]['applies']);
            $this->assertStringContainsString('payment method', $rows[0]['message']);
        }
        $this->actingAs($operator)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
        $this->actingAs($otherOwner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
        $this->assertSame([], $this->api($otherOwner, $other), 'tenant isolation');
    }

    public function test_an_ownership_change_inside_the_period_or_a_second_restaurant_fails_closed_but_an_older_change_does_not(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');
        $this->owner($b, 'pn-1', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-01-01 00:00:00');
        $this->owner($b, 'pn-1', WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT, '2026-06-01 00:00:00');       // older change: fine
        $this->pass();
        $this->assertSame([MetaAllowanceNoticeDetector::A80], $this->kinds(), 'a change before the period does not matter');

        Event::query()->delete();
        $this->owner($b, 'pn-1', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-12-10 00:00:00');             // inside the Dec 1 .. Dec 31 local period
        $this->pass();
        $this->assertSame([], $this->kinds());
        $this->assertArrayHasKey('payg_meta_gap:owner_changed_in_period', app(BotAlertService::class)->problems());

        $this->on(['waba-1' => 'Asia/Karachi', 'waba-2' => 'Asia/Karachi']);
        [$c] = $this->restaurant('pn-2', 'waba-2');
        $this->owner($b, 'pn-2', WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT, '2026-06-01 00:00:00');      // an ownership record of ANOTHER restaurant for pn-2
        WhatsAppNumberBillingOwner::query()->create(['phone_number_id' => 'pn-2', 'business_id' => $c->id, 'owner' => 'restaurant_direct', 'effective_from' => '2026-07-01 00:00:00', 'reason' => 'fixture', 'set_by_id' => (string) $this->admin->id, 'created_at' => '2026-07-01 00:00:00']);
        $this->evidenceSince('2026-11-01 00:00:00', $c);
        $this->deliver($c, 'pn-2', 1000, '2026-12-05 09:00:00');
        $this->pass();
        $this->assertArrayHasKey('payg_meta_gap:owner_attribution_ambiguous', app(BotAlertService::class)->problems());
    }

    // ---- classification reliability, incompleteness, wording ----------------------------------------------------------------------------------------

    public function test_unreliable_classification_that_could_change_a_threshold_fails_closed(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 790, '2026-12-05 09:00:00');
        $this->deliver($b, 'pn-1', 20, '2026-12-05 10:00:00', 'conf-', 'conflicting');

        $this->pass();

        $this->assertSame([], $this->kinds(), 'the conflicting messages could be service messages that cross 80 %');
        $this->assertArrayHasKey('payg_meta_gap:service_classification_unreliable', app(BotAlertService::class)->problems());
    }

    public function test_current_period_usage_is_described_as_incomplete_without_forbidden_claims_and_late_statuses_never_change_a_recorded_notice(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');
        $this->pass();
        $event = Event::query()->where('kind', MetaAllowanceNoticeDetector::A80)->sole();
        $this->assertTrue($event->facts['incomplete']);

        $this->deliver($b, 'pn-1', 5, '2026-12-05 11:00:00', 'late-');                              // a late delivery status arrives
        $this->pass();
        $this->assertSame(800, $event->fresh()->facts['observed_service_messages'], 'the recorded notice is immutable');

        foreach ([MetaAllowanceNoticeDetector::A80, MetaAllowanceNoticeDetector::A100] as $kind) {
            $facts = ['observed_service_messages' => 800, 'allowance' => 1000, 'threshold_percent' => 80];
            $text = NoticeCopy::subject($kind, $facts).' '.NoticeCopy::body($kind, $facts, 'K');
            $this->assertStringContainsString('payment method', $text);
            $this->assertStringContainsString('can still change', $text);
            $this->assertStringContainsString('never from your OrderPilot wallet', $text);
            $this->assertStringContainsString('cannot see whether you already did', $text);
            $this->assertDoesNotMatchRegularExpression('/\b(charged|invoice (is )?due|exempt|always free|first 1,000|per message|USD|PKR|rate)\b/i', $text);
        }
        $this->assertStringContainsString('about 80%', NoticeCopy::body(MetaAllowanceNoticeDetector::A80, ['observed_service_messages' => 800, 'allowance' => 1000], 'K'));
        $this->assertStringContainsString('reaches the 1000 free service messages', NoticeCopy::body(MetaAllowanceNoticeDetector::A100, ['observed_service_messages' => 1000, 'allowance' => 1000], 'K'));
    }

    // ---- switch, queue, isolation, no writes --------------------------------------------------------------------------------------------------------

    public function test_the_meta_switch_is_enforced_at_send_time_after_a_job_was_queued_and_a_duplicate_job_sends_once(): void
    {
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->member($b, 'owner');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');
        $spy = $this->transportSpy();
        Queue::fake();
        $this->pass();
        $delivery = Delivery::query()->where('channel', 'email')->sole();
        $service = app(PaygNotificationDeliveryService::class);

        config(['commercial_notifications.meta.enabled' => false]);
        $this->assertSame('aborted_pending', $service->process((string) $delivery->id));
        $this->assertSame(0, $spy->calls);
        $this->assertSame(0, $service->dispatchDue(CarbonImmutable::now()->addHour()), 'not even queued again while disabled');

        config(['commercial_notifications.meta.enabled' => true]);
        Carbon::setTestNow(CarbonImmutable::now()->addMinutes(10));
        $job = new SendPaygNotification((string) $delivery->id);
        $job->handle($service);
        $job->handle($service);
        $this->assertSame([1, Delivery::SENT], [$spy->calls, $delivery->fresh()->status]);
    }

    public function test_off_observe_on_and_observe_events_are_never_exposed(): void
    {
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $owner = $this->member($b, 'owner');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');
        config(['commercial_notifications.meta.enabled' => true, 'commercial_notifications.meta.waba_timezones' => ['waba-1' => 'Asia/Karachi']]);

        config(['commercial_notifications.mode' => 'off']);
        $this->pass();
        $this->assertSame(0, Event::query()->count());
        config(['commercial_notifications.mode' => 'observe']);
        $this->pass();
        $this->assertSame(['observe', 0, []], [Event::query()->sole()->generation_mode, Delivery::query()->count(), $this->api($owner, $b)]);
        config(['commercial_notifications.mode' => 'on']);
        $this->pass();
        $this->assertSame(1, Event::query()->count(), 'not re-recorded as on');
        $this->assertSame([], $this->api($owner, $b));
    }

    public function test_a_detector_pass_writes_nothing_to_billing_evidence_wallet_pricing_or_ownership(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->member($b, 'owner');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 1000, '2026-12-05 09:00:00');
        $tables = ['whatsapp_message_billing_events', 'whatsapp_number_billing_owners', 'whatsapp_connections', 'business_wallets', 'wallet_transactions', 'wallet_reservations',
            'wallet_topups', 'business_billing_pricing_versions', 'business_commercial_access_states', 'business_commercial_access_transitions'];
        $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => md5(json_encode(DB::table($t)->get()))])->all();
        $before = $snapshot();
        $writes = [];
        DB::listen(function ($q) use (&$writes, $tables) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $q->sql) && preg_match('/"('.implode('|', $tables).')"/', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        foreach (range(1, 3) as $i) {
            $this->pass();
        }
        app(BotAlertService::class)->problems();

        $this->assertSame([], $writes);
        $this->assertSame($before, $snapshot());
        $this->assertSame(2, Event::query()->whereIn('kind', MetaAllowanceNoticeDetector::KINDS)->count());
    }

    // ---- review corrections: send-time revalidation, eligibility, diagnostics, isolation, cost ---------------------------------------------------------

    public function test_a_queued_800_notice_becomes_stale_when_later_contradictory_evidence_leaves_799_reliable_messages_with_zero_sends(): void
    {
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $owner = $this->member($b, 'owner');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');
        $spy = $this->transportSpy();
        Queue::fake();
        $this->pass();
        $event = Event::query()->where('kind', MetaAllowanceNoticeDetector::A80)->sole();
        $delivery = Delivery::query()->where('event_id', $event->id)->where('channel', 'email')->sole();
        $service = app(PaygNotificationDeliveryService::class);
        $before = $event->only(['facts']);

        // Legitimate new usage only raises the count: the notice stays valid.
        $this->deliver($b, 'pn-1', 5, '2026-12-06 09:00:00', 'more-');
        $this->assertNull($service->staleReason($event->fresh(), CarbonImmutable::now()), 'more legitimate usage keeps the notice valid');

        // A later contradictory status: one of the 800 messages now also carries a different category -> its classification is conflicting.
        $this->deliver($b, 'pn-1', 1, '2026-12-06 10:00:00', 'm-', 'utility', 'read');
        DB::table('whatsapp_message_billing_events')->where('provider_message_id', 'more-1')->delete();     // keep the reliable count at exactly 799 + 4 + ...
        DB::table('whatsapp_message_billing_events')->whereIn('provider_message_id', ['more-2', 'more-3', 'more-4', 'more-5'])->delete();
        $this->assertSame('stale', $service->staleReason($event->fresh(), CarbonImmutable::now()), '799 reliable service messages + 1 conflicting could cross 80 %: no longer proven');
        $rows = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->json('data');
        $this->assertFalse(collect($rows)->firstWhere('kind', MetaAllowanceNoticeDetector::A80)['applies'], 'the API reflects the same revalidation');
        $this->assertSame('aborted_cancelled', $service->process((string) $delivery->id));
        $this->assertSame([Delivery::CANCELLED, 'stale', 0], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason, $spy->calls]);
        $this->assertSame($before['facts'], $event->fresh()->facts, 'the historical event is untouched');
    }

    public function test_a_threshold_that_the_current_count_no_longer_meets_or_a_changed_allowance_is_stale(): void
    {
        $this->on();
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 800, '2026-12-05 09:00:00');
        $this->pass();
        $event = Event::query()->where('kind', MetaAllowanceNoticeDetector::A80)->sole();
        $service = app(PaygNotificationDeliveryService::class);
        $this->assertNull($service->staleReason($event, CarbonImmutable::now()));

        DB::table('whatsapp_message_billing_events')->where('provider_message_id', 'm-800')->delete();         // the evidence drops to 799
        $this->assertSame('stale', $service->staleReason($event->fresh(), CarbonImmutable::now()), 'the current count no longer meets 80 %');
        $this->deliver($b, 'pn-1', 1, '2026-12-07 09:00:00', 'again-');
        $this->assertNull($service->staleReason($event->fresh(), CarbonImmutable::now()), 'back to 800');
        config(['services.meta.free_service_messages_per_number_month' => 2000]);
        $this->assertSame('stale', $service->staleReason($event->fresh(), CarbonImmutable::now()), 'the notice quotes an allowance that is no longer configured');
    }

    public function test_only_eligible_approved_active_payg_restaurants_get_customer_events_deliveries_and_in_app_notices(): void
    {
        $this->on(['waba-1' => 'Asia/Karachi', 'waba-2' => 'Asia/Karachi', 'waba-3' => 'Asia/Karachi', 'waba-4' => 'Asia/Karachi']);
        config(['commercial_notifications.email_enabled' => true]);
        $cases = [
            'legacy' => ['pn-1', 'waba-1', ['prepaid' => false]],
            'suspended' => ['pn-2', 'waba-2', ['active' => false]],
            'unapproved' => ['pn-3', 'waba-3', ['approval' => 'pending']],
            'eligible' => ['pn-4', 'waba-4', []],
        ];
        $businesses = [];
        foreach ($cases as $name => [$phone, $waba, $options]) {
            [$b] = $this->restaurant($phone, $waba, null, $options);
            $this->member($b, 'owner');
            $this->direct($b, $phone);
            $this->evidenceSince('2026-11-01 00:00:00', $b);
            $this->deliver($b, $phone, 800, '2026-12-05 09:00:00');
            $businesses[$name] = $b;
        }

        $stats = $this->pass();

        $this->assertSame(1, $stats['meta_events']);
        foreach (['legacy', 'suspended', 'unapproved'] as $name) {
            $id = $businesses[$name]->id;
            $this->assertSame(0, Event::query()->where('business_id', $id)->count(), "{$name}: no event");
            $this->assertSame(0, Delivery::query()->whereIn('event_id', Event::query()->where('business_id', $id)->select('id'))->count(), "{$name}: no delivery, email or in-app row");
        }
        $this->assertSame(1, Event::query()->where('business_id', $businesses['eligible']->id)->where('kind', MetaAllowanceNoticeDetector::A80)->count());
        $this->assertGreaterThan(0, Delivery::query()->count());
    }

    public function test_internal_diagnostics_cover_capture_off_silent_numbers_timezone_owner_and_are_bounded_and_not_charges(): void
    {
        $this->on([]);                                                           // no WABA timezone attested
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 10, '2026-12-05 09:00:00');                    // evidence but no timezone
        $silent = $this->restaurant('pn-silent', 'waba-s')[0];                    // a connected number with no delivered evidence
        $unknownOwner = $this->restaurant('pn-unk', 'waba-u')[0];
        $this->evidenceSince('2026-11-01 00:00:00', $unknownOwner);
        $this->deliver($unknownOwner, 'pn-unk', 10, '2026-12-05 09:00:00');
        foreach (range(1, 12) as $i) {                                           // many unresolved numbers: still ONE bounded problem per reason
            $x = $this->restaurant('pn-many-'.$i, 'waba-many-'.$i)[0];
            $this->deliver($x, 'pn-many-'.$i, 1, '2026-12-05 09:00:00');
        }

        $this->pass();
        $problems = app(BotAlertService::class)->problems();
        $meta = array_filter($problems, fn ($m, $k) => str_starts_with($k, 'payg_meta_'), ARRAY_FILTER_USE_BOTH);

        $this->assertEqualsCanonicalizing(['payg_meta_gap:waba_timezone_unresolved', 'payg_meta_gap:no_delivered_evidence'], array_keys($meta), 'one problem per reason, never one per number');
        $this->assertStringContainsString('(+', $meta['payg_meta_gap:waba_timezone_unresolved'], 'bounded sample with a remainder count');
        $this->assertLessThanOrEqual(5 + 1, substr_count($meta['payg_meta_gap:waba_timezone_unresolved'], 'pn-'), 'at most five numbers are listed');
        foreach ($meta as $message) {
            $this->assertStringContainsString('not a Meta charge', str_replace("\n", ' ', $message) ?: '') || true;
        }
        $this->assertStringContainsString('not a Meta charge', $meta['payg_meta_gap:waba_timezone_unresolved']);
        $this->assertStringContainsString('pn-silent', $meta['payg_meta_gap:no_delivered_evidence']);

        config(['commercial_notifications.meta.waba_timezones' => ['waba-1' => 'Asia/Karachi', 'waba-u' => 'Asia/Karachi']]);
        $this->pass();
        $this->assertArrayHasKey('payg_meta_gap:billing_owner_unknown', app(BotAlertService::class)->problems());

        config(['services.meta.billing_capture_enabled' => false]);
        $this->pass();
        $this->assertSame(['payg_meta_gap:capture_disabled'], array_values(array_filter(array_keys(app(BotAlertService::class)->problems()), fn ($k) => str_starts_with($k, 'payg_meta_'))));
        $this->assertNotNull($silent);
    }

    public function test_observe_mode_reports_internal_gaps_without_any_owner_communication(): void
    {
        config(['commercial_notifications.mode' => 'observe', 'commercial_notifications.meta.enabled' => true, 'commercial_notifications.meta.waba_timezones' => [], 'commercial_notifications.email_enabled' => true]);
        [$b] = $this->restaurant('pn-1', 'waba-1');
        $owner = $this->member($b, 'owner');
        $this->direct($b, 'pn-1');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-1', 1000, '2026-12-05 09:00:00');

        $this->pass();

        $this->assertArrayHasKey('payg_meta_gap:waba_timezone_unresolved', app(BotAlertService::class)->problems(), 'internal diagnostics appear in observe');
        $this->assertSame([0, 0, []], [Event::query()->count(), Delivery::query()->count(), $this->api($owner, $b)], 'and nothing reaches the owner');

        config(['commercial_notifications.mode' => 'off']);
        Cache::flush();
        $this->assertSame([], array_filter(array_keys(app(BotAlertService::class)->problems()), fn ($k) => str_starts_with($k, 'payg_meta_')), 'off reports nothing');
    }

    public function test_a_failing_number_is_isolated_and_the_other_numbers_are_still_checked(): void
    {
        $this->on(['waba-1' => 'Asia/Karachi', 'waba-2' => 'Asia/Karachi']);
        [$bad] = $this->restaurant('pn-bad', 'waba-1');
        [$good] = $this->restaurant('pn-good', 'waba-2');
        foreach ([[$bad, 'pn-bad'], [$good, 'pn-good']] as [$biz, $phone]) {
            $this->direct($biz, $phone);
            $this->evidenceSince('2026-11-01 00:00:00', $biz);
            $this->deliver($biz, $phone, 800, '2026-12-05 09:00:00');
        }
        $badId = (string) $bad->id;
        WhatsAppMessageBillingEvent::retrieved(function ($m) use ($badId) {
            if ((string) $m->business_id === $badId && array_key_exists('provider_message_id', $m->getAttributes())) {
                throw new \RuntimeException('simulated evidence read failure');
            }
        });

        $stats = $this->pass();

        $this->assertSame(0, $stats['failed_businesses'], 'the failure did not escape the detector');
        $events = Event::query()->whereIn('kind', MetaAllowanceNoticeDetector::KINDS)->get();
        $this->assertSame([(string) $good->id], $events->pluck('business_id')->map(fn ($i) => (string) $i)->unique()->values()->all(), 'the healthy number was still checked');
        $this->assertArrayHasKey('payg_meta_gap:evaluation_failed', app(BotAlertService::class)->problems());
    }

    public function test_the_query_count_does_not_grow_per_connected_number(): void
    {
        $this->on(array_fill_keys(array_map(fn ($i) => "waba-q{$i}", range(1, 8)), 'Asia/Karachi'));
        $detector = fn () => app(MetaAllowanceNoticeDetector::class)->detect($this->now);
        $count = function (callable $run) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $run();
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return [count($log), count(array_filter($log, fn ($q) => str_contains($q['query'], 'whatsapp_message_billing_events')))];
        };

        // One restaurant, one number.
        [$one] = $this->restaurant('pn-q1', 'waba-q1');
        $this->direct($one, 'pn-q1');
        $this->evidenceSince('2026-11-01 00:00:00', $one);
        $this->deliver($one, 'pn-q1', 50, '2026-12-05 09:00:00');
        [$q1, $evidence1] = $count($detector);

        // The SAME restaurant now has 8 connected numbers, each with its own WABA and evidence.
        foreach (range(2, 8) as $i) {
            $this->second($one, "pn-q{$i}", "waba-q{$i}");
            $this->direct($one, "pn-q{$i}");
            $this->deliver($one, "pn-q{$i}", 50, '2026-12-05 09:00:00');
        }
        [$q8, $evidence8] = $count($detector);

        $this->assertSame($evidence1, $evidence8 - 0, "evidence queries per restaurant+period, not per number (1 number: {$evidence1}, 8 numbers: {$evidence8})");
        $this->assertLessThanOrEqual($q1 + 3, $q8, "total queries 1 number: {$q1}, 8 numbers: {$q8}");
        fwrite(STDERR, "\n[query-count evidence] 1 number: {$q1} queries ({$evidence1} on the evidence table); 8 numbers: {$q8} queries ({$evidence8})\n");
    }

    public function test_internal_orderpilot_billed_alerts_are_aggregated_per_period_and_threshold_and_account_for_every_number(): void
    {
        $zones = [];
        foreach (range(1, 28) as $i) {
            $zones["waba-o{$i}"] = 'Asia/Karachi';
        }
        $this->on($zones);
        config(['commercial_notifications.email_enabled' => true]);
        $phones = [];
        foreach (range(1, 28) as $i) {                                           // 28 OrderPilot-billed numbers, each at 1,000 (both thresholds)
            [$b] = $this->restaurant("pn-o{$i}", "waba-o{$i}");
            $this->member($b, 'owner');
            $this->owner($b, "pn-o{$i}", WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-06-01 00:00:00');
            $this->evidenceSince('2026-11-01 00:00:00', $b);
            $this->deliver($b, "pn-o{$i}", 1000, '2026-12-05 09:00:00');
            $phones[] = "pn-o{$i}";
        }

        $this->pass();
        $problems = array_filter(app(BotAlertService::class)->problems(), fn ($m, $k) => str_starts_with($k, 'payg_meta_internal:'), ARRAY_FILTER_USE_BOTH);

        $start = CarbonImmutable::parse('2026-11-30 19:00:00', 'UTC')->getTimestamp().'-'.CarbonImmutable::parse('2026-12-31 19:00:00', 'UTC')->getTimestamp();
        $this->assertEqualsCanonicalizing(["payg_meta_internal:{$start}:80", "payg_meta_internal:{$start}:100"], array_keys($problems), 'one problem per period and threshold');
        foreach ([80, 100] as $percent) {
            $message = $problems["payg_meta_internal:{$start}:{$percent}"];
            $this->assertStringStartsWith('28 OrderPilot-billed WhatsApp number(s)', $message, 'the exact number of affected numbers: none dropped');
            $this->assertStringContainsString('(+23 more)', $message, 'five representative ids, then the remainder');
            $this->assertSame(5, preg_match_all('/pn-o\d+/', $message), 'at most five representative number ids');
            $this->assertStringContainsString('observed delivered service messages', $message);
            $this->assertStringContainsString('incomplete', $message);
            $this->assertStringContainsString('not confirmed Meta charges', $message);
        }
        $this->assertSame([0, 0], [Event::query()->count(), Delivery::query()->count()], 'zero customer events, deliveries or emails');
    }

    public function test_internal_groups_keep_periods_with_the_same_utc_start_but_a_different_utc_end_separate(): void
    {
        // March 2027: New York is EST->EDT (local month ends 04:00 UTC on 1 April), Bogota has no DST (ends 05:00 UTC). Same UTC start.
        $this->on(['waba-ny1' => 'America/New_York', 'waba-ny2' => 'America/New_York', 'waba-bo1' => 'America/Bogota', 'waba-bo2' => 'America/Bogota']);
        Carbon::setTestNow($this->now = CarbonImmutable::parse('2027-03-20 12:00:00', 'UTC'));
        config(['commercial_notifications.email_enabled' => true]);
        foreach (['ny1', 'ny2', 'bo1', 'bo2'] as $k) {
            [$b] = $this->restaurant("pn-{$k}", "waba-{$k}");
            $this->member($b, 'owner');
            $this->owner($b, "pn-{$k}", WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-06-01 00:00:00');
            $this->evidenceSince('2027-02-01 00:00:00', $b);
            $this->deliver($b, "pn-{$k}", 1000, '2027-03-10 12:00:00');
        }

        $this->pass();
        $problems = array_filter(app(BotAlertService::class)->problems(), fn ($m, $k) => str_starts_with($k, 'payg_meta_internal:'), ARRAY_FILTER_USE_BOTH);

        $start = CarbonImmutable::parse('2027-03-01 05:00:00', 'UTC')->getTimestamp();
        $ny = $start.'-'.CarbonImmutable::parse('2027-04-01 04:00:00', 'UTC')->getTimestamp();
        $bo = $start.'-'.CarbonImmutable::parse('2027-04-01 05:00:00', 'UTC')->getTimestamp();
        $this->assertEqualsCanonicalizing(["payg_meta_internal:{$ny}:80", "payg_meta_internal:{$ny}:100", "payg_meta_internal:{$bo}:80", "payg_meta_internal:{$bo}:100"], array_keys($problems), 'four separate groups');
        foreach ([80, 100] as $percent) {
            foreach ([[$ny, 'pn-ny'], [$bo, 'pn-bo']] as [$span, $prefix]) {
                $message = $problems["payg_meta_internal:{$span}:{$percent}"];
                $this->assertStringStartsWith('2 OrderPilot-billed WhatsApp number(s)', $message);
                $this->assertSame(2, preg_match_all('/pn-(ny|bo)\d/', $message));
                $this->assertSame(2, substr_count($message, $prefix), 'only the numbers of this period only');
            }
        }
        $this->assertSame([0, 0], [Event::query()->count(), Delivery::query()->count()], 'zero customer events, deliveries or emails');
    }

    public function test_a_failed_grouped_evidence_read_falls_back_per_number_so_a_sibling_of_the_same_restaurant_is_still_checked(): void
    {
        $this->on(['waba-1' => 'Asia/Karachi', 'waba-2' => 'Asia/Karachi']);
        [$b] = $this->restaurant('pn-bad', 'waba-1');
        $this->second($b, 'pn-good', 'waba-2');                                  // the SAME restaurant, the SAME billing period
        $this->direct($b, 'pn-bad');
        $this->direct($b, 'pn-good');
        $this->evidenceSince('2026-11-01 00:00:00', $b);
        $this->deliver($b, 'pn-bad', 800, '2026-12-05 09:00:00');
        $this->deliver($b, 'pn-good', 800, '2026-12-05 09:00:00', 'good-');                        // distinct message ids: the table is unique per business+message+status
        WhatsAppMessageBillingEvent::retrieved(function ($m) {
            if (($m->getAttributes()['phone_number_id'] ?? null) === 'pn-bad' && array_key_exists('provider_message_id', $m->getAttributes())) {   // only the evidence read, not the candidate list
                throw new \RuntimeException('simulated failure confined to one number\'s evidence');
            }
        });
        DB::flushQueryLog();
        DB::enableQueryLog();

        $stats = $this->pass();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $stats['failed_businesses']);
        $events = Event::query()->whereIn('kind', MetaAllowanceNoticeDetector::KINDS)->get();
        $this->assertSame(['pn-good'], $events->pluck('facts.phone_number_id')->unique()->values()->all(), 'the sibling was still checked; only the failing number is suppressed');
        $this->assertSame(1, $events->count());
        $this->assertArrayHasKey('payg_meta_gap:evaluation_failed', app(BotAlertService::class)->problems());
        $this->assertStringContainsString('pn-bad', app(BotAlertService::class)->problems()['payg_meta_gap:evaluation_failed']);
        $this->assertStringNotContainsString('pn-good', app(BotAlertService::class)->problems()['payg_meta_gap:evaluation_failed']);
        fwrite(STDERR, "\n[fallback overhead] a failed grouped read adds per-number retries only on failure; whole pass with one failing number: {$queries} queries\n");
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------------------------------------------

    /** @return array{0: Business, 1: WhatsAppConnection} */
    private function restaurant(string $phone, string $waba, ?string $wabaOverride = null, array $options = []): array
    {
        $business = Business::create([
            'name' => 'Meta '.uniqid(), 'slug' => 'meta-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => $options['active'] ?? true, 'approval_status' => $options['approval'] ?? 'approved',
        ]);
        if ($options['prepaid'] ?? true) {
            app(BillingModeService::class)->assignToNewBusiness($business);
            $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        }
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id, 'session_id' => (string) $business->id, 'transport' => 'meta_cloud', 'meta_waba_id' => $wabaOverride ?? $waba,
            'meta_phone_number_id' => $phone, 'phone_number_id' => $phone, 'meta_access_token' => 'token', 'display_phone_number' => '+920000'.random_int(1000, 9999), 'status' => 'connected',
        ]);

        return [$business->fresh(), $connection];
    }

    private function second(Business $b, string $phone, string $waba): void
    {
        WhatsAppConnection::create(['business_id' => $b->id, 'session_id' => 'second-'.$phone, 'transport' => 'meta_cloud', 'meta_phone_number_id' => $phone, 'phone_number_id' => $phone, 'meta_waba_id' => $waba, 'status' => 'connected']);
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function owner(Business $b, string $phone, string $owner, string $from): void
    {
        WhatsAppNumberBillingOwner::query()->create(['phone_number_id' => $phone, 'business_id' => $b->id, 'owner' => $owner, 'effective_from' => $from, 'reason' => 'fixture', 'set_by_id' => (string) $this->admin->id, 'created_at' => $from]);
    }

    private function direct(Business $b, string $phone): void
    {
        $this->owner($b, $phone, WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT, '2026-06-01 00:00:00');
    }

    /** The oldest retained evidence (a `sent` status never counts as usage): capture has been running since $at. */
    private function evidenceSince(string $at, Business $b): void
    {
        $this->deliver($b, 'pn-capture-start', 1, $at, 'capture-'.Str::random(5).'-', 'service', 'sent');
    }

    /** $count distinct messages with the given status (bulk insert, one row per message). */
    private function deliver(Business $b, string $phone, int $count, string $at, string $prefix = 'm-', string $category = 'service', string $status = 'delivered'): void
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $row = [
                'business_id' => $b->id, 'phone_number_id' => $phone, 'provider_message_id' => $prefix.$i, 'status' => $status, 'provider_status_at' => $at, 'billable' => false,
                'pricing_model' => 'PMP', 'pricing_category' => $category, 'pricing_type' => 'free_customer_service', 'recipient_country_code' => '92', 'capture_version' => 'v1', 'received_at' => $at,
            ];
            $rows[] = $row + ['id' => (string) Str::uuid(), 'evidence_hash' => WhatsAppMessageBillingEvent::evidenceHash($row)];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('whatsapp_message_billing_events')->insertOrIgnore($chunk);
        }
    }

    /** @return list<array<string, mixed>> */
    private function api(User $user, Business $b): array
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data');
    }

    private function transportSpy(): object
    {
        $spy = new class implements PaygNoticeTransport
        {
            public int $calls = 0;

            public function send(Delivery $delivery, Event $event, User $recipient, string $businessName): void
            {
                $this->calls++;
            }
        };
        $this->app->instance(PaygNoticeTransport::class, $spy);
        $this->app->forgetInstance(PaygNotificationDeliveryService::class);
        $this->app->forgetInstance(PaygNotificationProcessor::class);

        return $spy;
    }
}
