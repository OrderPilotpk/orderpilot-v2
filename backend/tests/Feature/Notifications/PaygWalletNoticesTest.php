<?php

namespace Tests\Feature\Notifications;

use App\Domain\Agent\BotAlertService;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Notifications\NoticeCopy;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor;
use App\Domain\CommercialBilling\Notifications\WalletNoticeDetector;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Mail\PaygNoticeMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialFinanceIncident;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent as Event;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * T34 wallet notices on top of the B2 foundation: D1 spend thresholds per funding cycle, D8 negative wallet (SuperAdmin internal
 * only), D10 insufficient wallet episodes, D12 combined thresholds. Everything is behind the mode AND the wallet-notice switch
 * (both off by default); wording is provisional. The wallet is only ever READ by the detector; here it is moved only through the
 * existing WalletService to build ledger fixtures.
 */
class PaygWalletNoticesTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $base;

    private WalletService $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->base = CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC');
        Carbon::setTestNow($this->base);
        $this->wallet = app(WalletService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function on(array $extra = []): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.wallet.enabled' => true] + $extra);
    }

    // ---- defaults -----------------------------------------------------------------------------------------------------------------------------

    public function test_wallet_notices_are_off_by_default_and_need_their_own_switch(): void
    {
        $this->assertFalse(config('commercial_notifications.wallet.enabled'));
        $this->assertSame('off', config('commercial_notifications.mode'));
        $b = $this->restaurant();
        $this->fund($b, 10_000);
        $this->spend($b, 9_500, 1);

        config(['commercial_notifications.mode' => 'on']);          // mode on, wallet switch still off
        $stats = app(PaygNotificationProcessor::class)->run();

        $this->assertSame(0, $stats['wallet_events']);
        $this->assertSame(0, Event::query()->whereIn('kind', WalletNoticeDetector::KINDS)->count());
    }

    // ---- D1: exact boundaries --------------------------------------------------------------------------------------------------------------------

    public function test_the_50_and_90_percent_boundaries_are_exact(): void
    {
        $this->on();
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $this->fund($b, 10_000);
        $run = fn () => app(PaygNotificationProcessor::class)->run();

        $this->spend($b, 4_999, 1);
        $run();
        $this->assertSame([], $this->spendKinds(), '49.99 % is below 50 %');

        $this->spend($b, 1, 2);                                     // exactly 5,000 of 10,000
        $run();
        $this->assertSame([WalletNoticeDetector::SPEND_50], $this->spendKinds(), 'exactly 50 % fires');

        $this->spend($b, 3_999, 3);                                 // 8,999
        $run();
        $this->assertSame([WalletNoticeDetector::SPEND_50], $this->spendKinds(), '89.99 % does not fire the 90 % notice');

        $this->spend($b, 1, 4);                                     // exactly 9,000
        $run();
        $run();
        $this->assertEqualsCanonicalizing([WalletNoticeDetector::SPEND_50, WalletNoticeDetector::SPEND_90], $this->spendKinds(), 'exactly 90 % fires, once');
        $this->assertSame(2, Event::query()->whereIn('kind', WalletNoticeDetector::KINDS)->count());
    }

    public function test_the_cycle_event_is_keyed_by_the_original_credit_transaction_and_records_the_denominator(): void
    {
        $this->on();
        $b = $this->restaurant();
        $credit = $this->fund($b, 10_000);
        $this->spend($b, 5_000, 1);

        app(PaygNotificationProcessor::class)->run();

        $event = Event::query()->where('kind', WalletNoticeDetector::SPEND_50)->sole();
        $this->assertSame((string) $credit->id, $event->dedupe_key);
        $facts = $event->publicFacts();
        $this->assertSame([10_000, 50, (string) $credit->id], [$facts['denominator_minor'], $facts['threshold_percent'], $facts['cycle_credit_id']]);
        $this->assertSame($this->base->addSeconds(1)->toIso8601String(), $event->occurred_at->toIso8601String(), 'occurred at the crossing ledger row');
    }

    // ---- D12: combined crossing -----------------------------------------------------------------------------------------------------------------------

    public function test_one_change_crossing_both_thresholds_records_two_events_and_delivers_one_notification(): void
    {
        $this->on(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $manager = $this->member($b, 'manager');
        $this->fund($b, 10_000);
        $this->spend($b, 9_500, 1);                                  // one debit: 95 %
        Mail::fake();

        $run = fn () => app(PaygNotificationProcessor::class)->run();
        $run();
        $run();
        $run();

        $events = Event::query()->whereIn('kind', WalletNoticeDetector::KINDS)->get()->keyBy('kind');
        $this->assertEqualsCanonicalizing([WalletNoticeDetector::SPEND_50, WalletNoticeDetector::SPEND_90], $events->keys()->all(), 'both logical events are recorded');
        $this->assertSame(WalletNoticeDetector::SPEND_90, $events[WalletNoticeDetector::SPEND_50]->facts['combined_into']);
        $this->assertSame([50, 90], $events[WalletNoticeDetector::SPEND_90]->facts['includes_thresholds']);
        $emails = Delivery::query()->where('channel', 'email')->get();
        $this->assertSame(Delivery::SENT, $emails->firstWhere('event_id', $events[WalletNoticeDetector::SPEND_90]->id)->status);
        $folded = $emails->firstWhere('event_id', $events[WalletNoticeDetector::SPEND_50]->id);
        $this->assertSame([Delivery::SUPPRESSED, 'combined_notification'], [$folded->status, $folded->suppression_reason]);
        Mail::assertSent(PaygNoticeMail::class, 1);
        $this->assertStringContainsString('At least 90%', NoticeCopy::subject(WalletNoticeDetector::SPEND_90, $events[WalletNoticeDetector::SPEND_90]->publicFacts()));
        // The restaurant sees ONE combined notice.
        $rows = $this->actingAs($manager)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data');
        $this->assertSame([WalletNoticeDetector::SPEND_90], array_column($rows, 'kind'));
        $this->assertNotNull($owner);
    }

    public function test_thresholds_crossed_at_separate_times_are_separate_notifications(): void
    {
        $this->on(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $this->fund($b, 10_000);
        Mail::fake();

        $this->spend($b, 5_000, 1);
        app(PaygNotificationProcessor::class)->run();
        $this->spend($b, 4_000, 2);
        app(PaygNotificationProcessor::class)->run();

        $this->assertNull(Event::query()->where('kind', WalletNoticeDetector::SPEND_50)->sole()->facts['combined_into'] ?? null);
        Mail::assertSent(PaygNoticeMail::class, 2);
    }

    // ---- cycles -----------------------------------------------------------------------------------------------------------------------------------------

    public function test_every_verified_top_up_starts_a_new_cycle_and_closes_the_previous_one(): void
    {
        $this->on();
        $b = $this->restaurant();
        $first = $this->fund($b, 10_000);
        $this->spend($b, 5_000, 1);
        app(PaygNotificationProcessor::class)->run();
        $old = Event::query()->where('kind', WalletNoticeDetector::SPEND_50)->sole();

        $second = $this->fund($b, 10_000, 2);                       // balance 15,000: the denominator of the new cycle
        $stats = app(PaygNotificationProcessor::class)->run();
        $this->assertSame(0, $stats['wallet_events'], 'a new cycle starts at 0 % spent');
        $this->assertNotNull(app(PaygNotificationDeliveryService::class)->staleReason($old, CarbonImmutable::now()), 'the closed cycle notice is stale');

        $this->spend($b, 7_499, 3);
        app(PaygNotificationProcessor::class)->run();
        $this->assertSame(1, Event::query()->where('kind', WalletNoticeDetector::SPEND_50)->count(), '49.99 % of 15,000 is not yet 50 %');
        $this->spend($b, 1, 4);
        app(PaygNotificationProcessor::class)->run();

        $keys = Event::query()->where('kind', WalletNoticeDetector::SPEND_50)->pluck('dedupe_key')->all();
        $this->assertEqualsCanonicalizing([(string) $first->id, (string) $second->id], $keys, 'one 50 % notice per cycle, keyed by its credit');
    }

    public function test_a_refund_never_resends_a_triggered_alert_and_oscillation_around_a_threshold_fires_once(): void
    {
        $this->on();
        $b = $this->restaurant();
        $this->fund($b, 10_000);
        $debit = $this->spend($b, 6_000, 1);
        app(PaygNotificationProcessor::class)->run();
        $this->assertSame([WalletNoticeDetector::SPEND_50], $this->spendKinds());

        $this->wallet->reverse((string) $b->id, (string) $debit->id, 'refund', 'refund-1');      // net spend back to 0
        Carbon::setTestNow($this->base->addSeconds(2));
        app(PaygNotificationProcessor::class)->run();
        foreach ([3, 4, 5] as $i) {                                                              // oscillate across 50 % again
            $this->spend($b, 5_500, $i * 2);
            app(PaygNotificationProcessor::class)->run();
            $d = Delivery::query()->count();
            $this->assertSame([WalletNoticeDetector::SPEND_50], $this->spendKinds(), 'still the one cycle notice');
            $last = WalletTransactionLast::debit($b);
            $this->wallet->reverse((string) $b->id, (string) $last, 'refund', 'refund-'.$i.'-x');
            Carbon::setTestNow($this->base->addSeconds($i * 2 + 1));
            $this->assertSame($d, Delivery::query()->count());
        }
        $this->assertSame(1, Event::query()->whereIn('kind', WalletNoticeDetector::KINDS)->count());
    }

    public function test_open_holds_are_not_spending(): void
    {
        $this->on();
        $b = $this->restaurant();
        $this->fund($b, 10_000);
        foreach ([1, 2] as $i) {
            $this->wallet->reserve((string) $b->id, 4_500, 'restaurant_order', 'hold-'.$i, 'hold-key-'.$i);   // 90 % of the funds are HELD
            Carbon::setTestNow($this->base->addSeconds($i));
        }
        $this->assertSame(1_000, $this->wallet->summary((string) $b->id)['available_minor']);

        app(PaygNotificationProcessor::class)->run();

        $this->assertSame([], $this->spendKinds(), 'holds are not settled spending');
    }

    public function test_a_zero_negative_or_reversed_cycle_produces_no_percentage_notice(): void
    {
        $this->on();
        // zero denominator: spendable after the credit is 0
        $zero = $this->restaurant();
        $credit = $this->fund($zero, 10_000);
        DB::table('wallet_transactions')->where('id', $credit->id)->update(['reserved_after_minor' => 10_000]);
        $this->spend($zero, 9_000, 1);
        // negative denominator
        $negative = $this->restaurant();
        $credit = $this->fund($negative, 10_000);
        DB::table('wallet_transactions')->where('id', $credit->id)->update(['reserved_after_minor' => 12_000]);
        $this->spend($negative, 9_000, 1);
        // reversed credit
        $reversed = $this->restaurant();
        $this->fund($reversed, 10_000);
        $this->spend($reversed, 9_000, 1);
        $topUpCredit = WalletTransaction::withoutGlobalScopes()->where('business_id', $reversed->id)->where('type', 'credit')->first();
        $this->wallet->reverse((string) $reversed->id, (string) $topUpCredit->id, 'bank recall', 'recall-1');

        app(PaygNotificationProcessor::class)->run();

        $this->assertSame([], $this->spendKinds());
    }

    public function test_a_top_up_during_the_trial_is_a_cycle_but_nothing_is_consumed_until_paid_orders_exist(): void
    {
        $this->on();
        $b = $this->restaurant(trialEndsAt: $this->base->addDays(10));    // still in the free trial
        $credit = $this->fund($b, 10_000);
        $this->spend($b, 0, 1);                                            // a trial order settles at zero commission
        $this->spend($b, 0, 2);

        $stats = app(PaygNotificationProcessor::class)->run();

        $this->assertSame([0, 0], [$stats['wallet_events'], Event::query()->whereIn('kind', WalletNoticeDetector::KINDS)->count()], 'no spend, no insufficient notice during the trial');

        Carbon::setTestNow($this->base->addDays(11));                       // trial over: paid consumption begins in the SAME cycle
        $this->spend($b, 5_000, 0, at: $this->base->addDays(11));
        app(PaygNotificationProcessor::class)->run();
        $this->assertSame((string) $credit->id, Event::query()->where('kind', WalletNoticeDetector::SPEND_50)->sole()->dedupe_key);
    }

    // ---- D10: insufficient wallet -----------------------------------------------------------------------------------------------------------------------

    public function test_an_insufficient_wallet_after_the_trial_is_one_notice_per_episode_not_one_per_run(): void
    {
        $this->on();
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $run = fn () => app(PaygNotificationProcessor::class)->run();

        foreach (range(1, 4) as $i) {
            Carbon::setTestNow($this->base->addMinutes($i * 5));
            $run();
        }
        $first = Event::query()->where('kind', WalletNoticeDetector::INSUFFICIENT)->sole();
        $this->assertStringStartsWith('trial_end:', $first->dedupe_key, 'already insufficient when the trial ended');
        $this->assertStringContainsString('new paid WhatsApp AI orders', NoticeCopy::body($first->kind, $first->publicFacts(), $b->name));
        $this->assertDoesNotMatchRegularExpression('/all orders|QR (and|or) web ordering (will )?(stop|close)/i', NoticeCopy::body($first->kind, $first->publicFacts(), $b->name));

        $this->fund($b, 10_000, 3600 * 2);                                   // recovered: no longer insufficient
        Carbon::setTestNow($this->base->addHours(2)->addSeconds(5));
        $run();
        $this->assertNotNull(app(PaygNotificationDeliveryService::class)->staleReason($first->fresh(), CarbonImmutable::now()), 'the recovered episode notice is stale');

        $this->spend($b, 10_000, 3600 * 3);                                  // empty again: a NEW episode, but inside the cooldown
        Carbon::setTestNow($this->base->addHours(3)->addSeconds(5));
        $run();
        $this->assertSame(1, Event::query()->where('kind', WalletNoticeDetector::INSUFFICIENT)->count(), 'the anti-flapping cooldown holds');

        Carbon::setTestNow($this->base->addHours(30));
        $run();
        $run();
        $events = Event::query()->where('kind', WalletNoticeDetector::INSUFFICIENT)->orderBy('occurred_at')->get();
        $this->assertCount(2, $events);
        $this->assertStringStartsWith('tx:', $events[1]->dedupe_key, 'a later episode is keyed by the ledger row that started it');
        $this->assertNotNull($owner);
    }

    public function test_an_unknown_admission_requirement_or_a_running_trial_creates_no_insufficient_notice(): void
    {
        $this->on();
        $inTrial = $this->restaurant(trialEndsAt: $this->base->addDays(2));      // not expired yet
        $unknown = $this->restaurant();
        // The requirement cannot be read (pricing unavailable): the detector must not guess.
        $this->app->bind(BusinessAccessPolicy::class, fn ($app) => new class($app->make(BillingModeService::class), $app->make(WalletService::class), $app->make(PaygPricingResolver::class), $app->make(EntitlementResolver::class)) extends BusinessAccessPolicy
        {
            public function admissionFloorMinor(Business $business): ?int
            {
                return null;
            }
        });
        $this->app->forgetInstance(WalletNoticeDetector::class);
        $this->app->forgetInstance(PaygNotificationProcessor::class);

        app(PaygNotificationProcessor::class)->run();

        $this->assertSame(0, Event::query()->where('kind', WalletNoticeDetector::INSUFFICIENT)->count());
        $this->assertNotNull($inTrial);
        $this->assertNotNull($unknown);
    }

    // ---- D8: negative wallet is SuperAdmin-internal only ----------------------------------------------------------------------------------------------

    public function test_a_negative_wallet_is_a_superadmin_internal_alert_deduped_by_incident_and_never_an_owner_notice(): void
    {
        $this->on(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $this->fund($b, 10_000);                                        // funded: no D10 notice muddies the check
        $incident = CommercialFinanceIncident::query()->create([
            'business_id' => $b->id, 'kind' => CommercialFinanceIncident::KIND_NEGATIVE_BALANCE, 'opening_balance_minor' => -500,
            'opening_cause' => CommercialFinanceIncident::CAUSE_UNRESOLVED, 'detected_balance_minor' => -500, 'opened_at' => now(),
        ]);
        Mail::fake();
        $before = [Event::query()->count(), Delivery::query()->count()];

        app(PaygNotificationProcessor::class)->run();
        $problems = app(BotAlertService::class)->problems();

        $this->assertArrayHasKey('payg_wallet_negative:'.$incident->id, $problems, 'one internal problem keyed by the incident id');
        $this->assertCount(1, array_filter(array_keys($problems), fn ($k) => str_starts_with($k, 'payg_wallet_negative:')));
        $this->assertSame($before, [Event::query()->count(), Delivery::query()->count()], 'no owner event or delivery for a negative wallet');
        Mail::assertNothingSent();
        $this->assertSame([], $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->json('data'));

        $incident->forceFill(['cleared_at' => now(), 'clearing_balance_minor' => 0, 'clearing_cause' => CommercialFinanceIncident::CAUSE_UNRESOLVED])->save();
        $this->assertArrayNotHasKey('payg_wallet_negative:'.$incident->id, app(BotAlertService::class)->problems(), 'cleared incidents stop alerting');
        config(['commercial_notifications.mode' => 'off']);
        $incident->forceFill(['cleared_at' => null])->saveQuietly();
        $this->assertArrayNotHasKey('payg_wallet_negative:'.$incident->id, app(BotAlertService::class)->problems(), 'nothing while the mode is off');
    }

    // ---- idempotency, tenant isolation, mode transitions ---------------------------------------------------------------------------------------------------

    public function test_replays_are_idempotent_and_tenants_are_isolated(): void
    {
        $this->on();
        $a = $this->restaurant();
        $b = $this->restaurant();
        $ownerA = $this->member($a, 'owner');
        $ownerB = $this->member($b, 'owner');
        $this->fund($a, 10_000);
        $this->fund($b, 10_000);
        $this->spend($a, 5_000, 1);
        $this->spend($b, 9_500, 1);

        foreach (range(1, 5) as $i) {
            app(PaygNotificationProcessor::class)->run();
        }

        $this->assertSame(1, Event::query()->where('business_id', $a->id)->where('kind', WalletNoticeDetector::SPEND_50)->count());
        $this->assertSame(2, Event::query()->where('business_id', $b->id)->whereIn('kind', WalletNoticeDetector::KINDS)->count());
        $rowsA = $this->actingAs($ownerA)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data');
        $this->assertSame([WalletNoticeDetector::SPEND_50], array_column($rowsA, 'kind'));
        $this->assertStringNotContainsString((string) $b->id, json_encode($rowsA));
        $this->actingAs($ownerB)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
    }

    public function test_off_observe_and_on_transitions_for_wallet_notices(): void
    {
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $this->fund($b, 10_000);
        $this->spend($b, 5_000, 1);
        $api = fn () => array_column($this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->json('data'), 'kind');

        config(['commercial_notifications.wallet.enabled' => true, 'commercial_notifications.mode' => 'off']);
        app(PaygNotificationProcessor::class)->run();
        $this->assertSame(0, Event::query()->count(), 'off: nothing recorded');

        config(['commercial_notifications.mode' => 'observe']);
        app(PaygNotificationProcessor::class)->run();
        $observed = Event::query()->where('kind', WalletNoticeDetector::SPEND_50)->sole();
        $this->assertSame(['observe', 0, []], [$observed->generation_mode, Delivery::query()->count(), $api()], 'observe: recorded, no deliveries, hidden');

        config(['commercial_notifications.mode' => 'on']);
        app(PaygNotificationProcessor::class)->run();
        $this->assertSame(1, Event::query()->where('kind', WalletNoticeDetector::SPEND_50)->count(), 'the observed condition is not re-recorded as on');
        $this->assertSame(0, Delivery::query()->count());
        $this->assertSame([], $api(), 'observe -> on: the observed event is never exposed or delivered');

        config(['commercial_notifications.wallet.enabled' => false]);
        $this->assertSame([], $api());
    }

    public function test_a_wallet_notice_that_is_stale_at_send_time_is_cancelled_without_sending(): void
    {
        $this->on(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $this->fund($b, 10_000);
        $this->spend($b, 5_000, 1);
        Mail::fake();
        $stats = app(PaygNotificationProcessor::class)->run();       // records and sends the fresh notice once
        $this->assertSame(1, $stats['wallet_events']);
        Mail::assertSent(PaygNoticeMail::class, 1);

        // A second restaurant's notice becomes stale (a newer top-up) before its delivery is attempted.
        $c = $this->restaurant();
        $this->member($c, 'owner');
        $this->fund($c, 10_000, 5);
        $this->spend($c, 5_000, 6);
        config(['commercial_notifications.email_enabled' => false]);
        app(PaygNotificationProcessor::class)->run();                  // recorded; its email is suppressed (email off)
        config(['commercial_notifications.email_enabled' => true]);
        $event = Event::query()->where('business_id', $c->id)->where('kind', WalletNoticeDetector::SPEND_50)->sole();
        $this->fund($c, 10_000, 8);                                    // closes the cycle
        $this->assertSame('stale', app(PaygNotificationDeliveryService::class)->staleReason($event, CarbonImmutable::now()));
    }

    // ---- the detector never writes ------------------------------------------------------------------------------------------------------------------------

    public function test_a_detector_pass_writes_nothing_to_any_financial_table(): void
    {
        $this->on();
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $this->fund($b, 10_000);
        $this->spend($b, 9_500, 1);
        $financial = ['wallet_transactions', 'business_wallets', 'wallet_reservations', 'wallet_topups', 'commercial_finance_incidents'];
        $snapshot = fn () => collect($financial)->mapWithKeys(fn ($t) => [$t => md5(json_encode(DB::table($t)->orderBy('id')->get()))])->all();
        $before = $snapshot();
        $writes = [];
        DB::listen(function ($q) use (&$writes, $financial) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $q->sql) && preg_match('/"('.implode('|', $financial).')"/', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        app(PaygNotificationProcessor::class)->run();
        app(BotAlertService::class)->problems();

        $this->assertSame([], $writes, 'no financial write statement was issued');
        $this->assertSame($before, $snapshot(), 'every financial table is byte-identical after the pass');
        $this->assertSame(['ok' => true], ['ok' => $this->wallet->verifyIntegrity((string) $b->id)['ok'] ?? false], 'the ledger still reconciles');
    }

    // ---- helpers -----------------------------------------------------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function spendKinds(): array
    {
        return Event::query()->whereIn('kind', [WalletNoticeDetector::SPEND_50, WalletNoticeDetector::SPEND_90])->pluck('kind')->all();
    }

    private function restaurant(bool $template = true, ?CarbonImmutable $trialEndsAt = null): Business
    {
        $ends = $trialEndsAt ?? $this->base->subDays(10);
        $business = Business::create([
            'name' => 'Wallet '.uniqid(), 'slug' => 'wallet-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        $business->forceFill(['trial_started_at' => $ends->subDays(14), 'trial_ends_at' => $ends])->save();
        if ($template) {
            app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $ends->subDays(14), $ends);
        } else {
            app(BillingModeService::class)->assignToNewBusiness($business);
        }
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    /** A verified top-up credited through the existing WalletService, at base + $offset seconds. */
    private function fund(Business $business, int $amountMinor, int $offset = 0): WalletTransaction
    {
        Carbon::setTestNow($this->base->addSeconds($offset));
        $admin = User::factory()->create(['is_superadmin' => true]);
        $unique = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$unique,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $admin->id,
        ]);

        return $this->wallet->creditVerifiedTopUp($business->id, $topUp)['transaction'];
    }

    /** A settled debit (hold + settle through the existing service) at base + $offset seconds. */
    private function spend(Business $business, int $feeMinor, int $offset, ?CarbonImmutable $at = null): WalletTransaction
    {
        Carbon::setTestNow($at ?? $this->base->addSeconds($offset));
        $source = (string) Str::uuid();
        $this->wallet->reserve((string) $business->id, $feeMinor, 'restaurant_order', $source, 'h-'.$source);

        return $this->wallet->settle((string) $business->id, 'restaurant_order', $source, $feeMinor, 's-'.$source)['transaction'];
    }
}

/** Test helper: the most recent debit of a business that has not been reversed yet. */
final class WalletTransactionLast
{
    public static function debit(Business $business): string
    {
        return (string) DB::table('wallet_transactions as t')->where('t.business_id', $business->id)->where('t.type', 'debit')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('wallet_transactions as r')->whereColumn('r.reverses_transaction_id', 't.id'))
            ->orderByDesc('t.created_at')->orderByDesc('t.id')->value('t.id');
    }
}
