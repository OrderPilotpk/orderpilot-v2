<?php

namespace Tests\Feature\Notifications;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Notifications\AccessNoticeDetector;
use App\Domain\CommercialBilling\Notifications\NoticeCopy;
use App\Domain\CommercialBilling\Notifications\PaygNoticeTransport;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Jobs\SendPaygNotification;
use App\Models\Business;
use App\Models\BusinessCommercialAccessState;
use App\Models\BusinessCommercialAccessTransition as Transition;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent as Event;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Access lifecycle notices: one event per immutable transition (healthy -> grace -> paused -> healthy), the actual recorded
 * grace end, lifecycle OFF/OBSERVE/ENFORCE differences, send-time staleness, and no writes to access, wallet or commission tables.
 * The transitions are produced by the real CommercialAccessLifecycle (fixtures only). The grace length used (72 h) is a TEST VALUE;
 * wording is provisional (D6) and the D7 reminder does not exist. Every switch is off by default.
 */
class PaygAccessNoticesTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $base;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true]);
        $this->base = CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC');
        Carbon::setTestNow($this->base);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lifecycle(string $mode = 'enforce', ?int $graceHours = 72): void
    {
        config(['commercial_billing.access_lifecycle.mode' => $mode, 'commercial_billing.access_lifecycle.grace_hours' => $graceHours]);
        app()->forgetInstance(CommercialAccessLifecycle::class);
        app()->forgetInstance(AccessNoticeDetector::class);
        app()->forgetInstance(PaygNotificationProcessor::class);
        app()->forgetInstance(PaygNotificationDeliveryService::class);
    }

    private function on(): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.access.enabled' => true]);
    }

    private function reconcile(Business $b): ?Transition
    {
        return app(CommercialAccessLifecycle::class)->reconcile((string) $b->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
    }

    private function pass(): array
    {
        return app(PaygNotificationProcessor::class)->run();
    }

    // ---- defaults ------------------------------------------------------------------------------------------------------------------------------

    public function test_access_notices_are_off_by_default_and_need_their_own_switch(): void
    {
        $this->assertFalse(config('commercial_notifications.access.enabled'));
        $this->assertSame('off', config('commercial_notifications.mode'));
        $this->lifecycle();
        $b = $this->restaurant();
        $this->assertNotNull($this->reconcile($b));

        config(['commercial_notifications.mode' => 'on']);           // mode on, access switch still off
        $stats = $this->pass();

        $this->assertSame(0, $stats['access_events']);
        $this->assertSame(0, Event::query()->whereIn('kind', AccessNoticeDetector::KINDS)->count());
        $this->assertSame(['payg_access_grace', 'payg_access_paused', 'payg_access_recovered'], AccessNoticeDetector::KINDS, 'no D7 reminder kind exists');
    }

    // ---- every transition, exactly once --------------------------------------------------------------------------------------------------------------

    public function test_every_transition_is_one_event_keyed_by_its_transition_id_with_the_actual_grace(): void
    {
        $this->lifecycle();
        $this->on();
        $b = $this->restaurant();
        $this->member($b, 'owner');

        $grace = $this->reconcile($b);                                        // healthy -> grace
        $this->assertSame(['healthy', 'grace', 72], [$grace->from_state, $grace->to_state, $grace->grace_hours]);
        foreach (range(1, 3) as $i) {
            $this->pass();
        }
        Carbon::setTestNow($this->base->addHours(73));                         // grace elapsed
        $paused = $this->reconcile($b);                                        // grace -> paused
        $this->assertSame('paused', $paused->to_state);
        foreach (range(1, 3) as $i) {
            $this->pass();
        }
        $this->fund($b, 10_000_000);
        $recovered = Transition::query()->where('business_id', $b->id)->where('to_state', 'healthy')->first() ?? $this->reconcile($b);   // paused -> healthy
        $this->assertNotNull($recovered);
        foreach (range(1, 3) as $i) {
            $this->pass();
        }

        $events = Event::query()->whereIn('kind', AccessNoticeDetector::KINDS)->get()->keyBy('kind');
        $this->assertEqualsCanonicalizing([AccessNoticeDetector::GRACE, AccessNoticeDetector::PAUSED, AccessNoticeDetector::RECOVERED], $events->keys()->all());
        $this->assertSame(3, Event::query()->whereIn('kind', AccessNoticeDetector::KINDS)->count(), 'exactly once per transition however often the scheduler runs');
        $this->assertSame((string) $grace->id, $events[AccessNoticeDetector::GRACE]->dedupe_key);
        $this->assertSame((string) $paused->id, $events[AccessNoticeDetector::PAUSED]->dedupe_key);
        $this->assertSame((string) $recovered->id, $events[AccessNoticeDetector::RECOVERED]->dedupe_key);
        $facts = $events[AccessNoticeDetector::GRACE]->publicFacts();
        $this->assertSame($grace->grace_ends_at->toIso8601String(), CarbonImmutable::parse($facts['grace_ends_at'])->toIso8601String(), 'the ACTUAL recorded grace end');
        $this->assertSame([72, 'enforce', []], [$facts['grace_hours'], $facts['policy_mode'], $facts['closed_channels']]);
        $this->assertSame(['table_qr', 'web'], $events[AccessNoticeDetector::PAUSED]->publicFacts()['closed_channels'], 'the configured paused policy');
        $this->assertSame('Asia/Karachi', $facts['timezone']);
    }

    public function test_a_direct_recovery_from_grace_is_noticed_and_old_transitions_are_not_replayed(): void
    {
        $this->lifecycle();
        $this->on();
        $b = $this->restaurant();
        $old = $this->reconcile($b);                                          // grace
        $this->fund($b, 10_000_000);                                          // grace -> healthy through the real wallet hook
        Carbon::setTestNow($this->base->addHours(60));                         // beyond the 48 h lookback of both transitions

        $stats = $this->pass();

        $this->assertSame(0, $stats['access_events'], 'enabling never replays history');
        $this->assertNotNull($old);

        Carbon::setTestNow($this->base->addHours(1));
        $this->pass();
        $this->assertEqualsCanonicalizing([AccessNoticeDetector::GRACE, AccessNoticeDetector::RECOVERED], Event::query()->pluck('kind')->all());
    }

    // ---- OFF / OBSERVE / ENFORCE -----------------------------------------------------------------------------------------------------------------------

    public function test_lifecycle_off_creates_no_access_notice_and_makes_a_pending_one_stale(): void
    {
        $this->lifecycle();
        $this->on();
        $b = $this->restaurant();
        $this->reconcile($b);
        $this->pass();
        $event = Event::query()->where('kind', AccessNoticeDetector::GRACE)->sole();

        $this->lifecycle('off', null);
        $b2 = $this->restaurant();                                             // nothing recorded while off
        $stats = $this->pass();

        $this->assertSame(0, $stats['access_events']);
        $this->assertSame('stale', app(PaygNotificationDeliveryService::class)->staleReason($event, CarbonImmutable::now()));
        $this->assertNotNull($b2);
    }

    public function test_lifecycle_observe_stays_internal_no_owner_email_no_in_app_notice_no_false_restriction_claim(): void
    {
        $this->lifecycle('observe', 72);
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $manager = $this->member($b, 'manager');
        $this->reconcile($b);
        $this->pass();
        Carbon::setTestNow($this->base->addHours(73));
        $this->reconcile($b);
        $this->fund($b, 10_000_000);
        $this->reconcile($b);
        Mail::fake();

        $stats = $this->pass();

        $this->assertGreaterThanOrEqual(2, Transition::query()->where('business_id', $b->id)->where('policy_mode', 'observe')->count(), 'the transitions exist for SuperAdmin');
        $this->assertSame(0, $stats['access_events']);
        $this->assertSame([0, 0], [Event::query()->whereIn('kind', AccessNoticeDetector::KINDS)->count(), Delivery::query()->count()]);
        Mail::assertNothingSent();
        foreach ([$owner, $manager] as $user) {
            $this->assertSame([], $this->actingAs($user)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data'));
        }
        // The separate GLOBAL notification observe mode is unaffected: it still records its own (non-delivered) events.
        config(['commercial_notifications.mode' => 'observe']);
        $this->assertSame(0, $this->pass()['access_events'], 'lifecycle observe is internal in every notification mode');
    }

    public function test_enforce_without_a_configured_grace_length_is_effective_observe_and_stays_internal(): void
    {
        $this->lifecycle('enforce', null);                                    // enforce needs an explicit grace length: none configured
        $this->on();
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $transition = $this->reconcile($b);
        $this->assertSame(['observe', null, null], [$transition->policy_mode, $transition->grace_hours, $transition->grace_ends_at], 'recorded as observe, no invented duration');

        $stats = $this->pass();

        $this->assertSame(0, $stats['access_events']);
        $this->assertSame(0, Event::query()->count());
        $this->assertSame([], $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->json('data'));
    }

    public function test_enforce_transitions_keep_working_in_every_listed_state(): void
    {
        $this->lifecycle('enforce', 72);
        $this->on();
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $this->reconcile($b);
        $this->pass();

        $row = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data.0');

        $this->assertSame([AccessNoticeDetector::GRACE, true], [$row['kind'], $row['applies']]);
        $this->assertStringContainsString('A grace period is active until', $row['message']);
    }

    public function test_a_healthy_transition_without_funding_evidence_is_not_a_recovery_notice(): void
    {
        $this->lifecycle('enforce', 72);
        $this->on();
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $this->reconcile($b);                                                  // grace
        $this->pass();
        // The pricing becomes unreadable: the real lifecycle derives HEALTHY with PRICING_UNAVAILABLE (no floor, so nothing proves funds).
        $policy = \Mockery::mock(app(BusinessAccessPolicy::class))->makePartial();
        $policy->shouldReceive('admissionFloorMinor')->andReturn(null);
        $this->app->instance(BusinessAccessPolicy::class, $policy);
        $this->lifecycle('enforce', 72);                                       // rebuilds the lifecycle and the detectors on the mocked policy
        Carbon::setTestNow($this->base->addHours(1));
        $healthy = $this->reconcile($b);
        $this->assertSame(['healthy', 'PRICING_UNAVAILABLE', null], [$healthy->to_state, $healthy->reason_code, $healthy->admission_floor_minor]);

        $this->pass();
        $this->pass();

        $this->assertSame([AccessNoticeDetector::GRACE], Event::query()->whereIn('kind', AccessNoticeDetector::KINDS)->pluck('kind')->all(), 'no recovery claim without evidence');
        $this->assertSame('stale', app(PaygNotificationDeliveryService::class)->staleReason(Event::query()->where('kind', AccessNoticeDetector::GRACE)->sole(), CarbonImmutable::now()), 'and the grace notice is stale');
    }

    public function test_a_funded_recovery_is_noticed_only_with_reason_funded_and_floor_evidence(): void
    {
        $this->lifecycle('enforce', 72);
        $this->on();
        $b = $this->restaurant();
        $this->reconcile($b);
        $this->pass();
        $this->fund($b, 10_000_000);
        $recovered = Transition::query()->where('business_id', $b->id)->where('to_state', 'healthy')->sole();
        $this->assertSame('FUNDED', $recovered->reason_code);

        $this->pass();

        $facts = Event::query()->where('kind', AccessNoticeDetector::RECOVERED)->sole()->publicFacts();
        $this->assertGreaterThanOrEqual($facts['admission_floor_minor'], $facts['available_minor']);
    }

    public function test_ineligible_transitions_never_crowd_out_an_eligible_one_before_the_limit(): void
    {
        $this->lifecycle('enforce', 72);
        $this->on();
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $row = fn (int $seq, string $from, string $to, string $reason, ?int $floor, int $available, string $mode, CarbonImmutable $at) => [
            'id' => (string) Str::uuid(), 'business_id' => $b->id, 'sequence' => $seq, 'from_state' => $from, 'to_state' => $to, 'reason_code' => $reason,
            'trigger' => 'manual', 'policy_mode' => $mode, 'available_minor' => $available, 'admission_floor_minor' => $floor, 'occurred_at' => $at, 'created_at' => $at,
        ];
        $rows = [];
        foreach (range(1, 210) as $i) {                                        // 210 OLDER ineligible rows, in every ineligible shape
            $at = $this->base->subHours(2)->addSeconds($i);
            $rows[] = match ($i % 6) {
                0 => $row($i, 'grace', 'healthy', 'PRICING_UNAVAILABLE', null, 0, 'enforce', $at),
                1 => $row($i, 'healthy', 'healthy', 'FUNDED', 100, 500, 'enforce', $at),         // not from grace/paused
                2 => $row($i, 'grace', 'healthy', 'FUNDED', null, 500, 'enforce', $at),          // floor unknown
                3 => $row($i, 'paused', 'healthy', 'FUNDED', 100, 50, 'enforce', $at),           // funds below the floor
                4 => $row($i, 'grace', 'healthy', 'FUNDED', 100, 500, 'observe', $at),           // observe stays internal
                default => $row($i, 'grace', 'healthy', 'TRIAL_ACTIVE', 100, 500, 'enforce', $at),
            };
        }
        $eligible = $row(211, 'grace', 'healthy', 'FUNDED', 100, 500, 'enforce', $this->base->subMinutes(30));      // the newest row
        $rows[] = $eligible;
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('business_commercial_access_transitions')->insert($chunk);
        }

        $stats = $this->pass();

        $this->assertSame(1, $stats['access_events'], 'the eligible recovery was selected although 210 ineligible rows are older');
        $event = Event::query()->whereIn('kind', AccessNoticeDetector::KINDS)->sole();
        $this->assertSame([AccessNoticeDetector::RECOVERED, $eligible['id']], [$event->kind, $event->dedupe_key]);
        $this->assertSame(0, $this->pass()['access_events'], 'and nothing else, however often it runs');
    }

    public function test_a_funded_recovery_is_cancelled_when_the_funding_evidence_disappears_without_a_new_transition(): void
    {
        $this->lifecycle('enforce', 72);
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $this->reconcile($b);
        $this->pass();
        $this->fund($b, 10_000_000);
        $recovery = Transition::query()->where('business_id', $b->id)->where('to_state', 'healthy')->sole();
        $spy = $this->transportSpy();
        Queue::fake();
        $this->pass();
        $event = Event::query()->where('kind', AccessNoticeDetector::RECOVERED)->sole();
        $delivery = Delivery::query()->where('event_id', $event->id)->where('channel', 'email')->sole();
        $rows = fn () => $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->json('data');
        $api = fn () => collect($rows())->firstWhere('kind', AccessNoticeDetector::RECOVERED);
        $service = fn () => app(PaygNotificationDeliveryService::class);
        $this->assertNull($service()->staleReason($event, CarbonImmutable::now()), 'fresh and funded: relevant');
        // (the API is first called after the change below: the router keeps one controller instance per route for the whole test)

        // The pricing becomes unreadable: the live decision is still HEALTHY (same stored sequence, same state, same mode), but with
        // PRICING_UNAVAILABLE it no longer proves funds. No new transition has been recorded.
        $policy = \Mockery::mock(app(BusinessAccessPolicy::class))->makePartial();
        $policy->shouldReceive('admissionFloorMinor')->andReturn(null);
        $this->app->instance(BusinessAccessPolicy::class, $policy);
        $this->lifecycle('enforce', 72);
        $decision = app(CommercialAccessLifecycle::class)->decide($b->fresh());
        $this->assertSame(['healthy', 'PRICING_UNAVAILABLE'], [$decision->state, $decision->reasonCode]);
        $this->assertSame($recovery->sequence, (int) BusinessCommercialAccessState::query()->find($b->id)->sequence, 'the stored sequence is unchanged');

        $this->assertSame('stale', $service()->staleReason($event, CarbonImmutable::now()));
        $this->assertSame(AccessNoticeDetector::RECOVERED, $api()['kind']);
        $this->assertFalse($api()['applies'], 'the API reflects the lost evidence');
        $this->assertSame('aborted_cancelled', $service()->process((string) $delivery->id));
        $this->assertSame([Delivery::CANCELLED, 'stale', 0], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason, $spy->calls], 'cancelled before the transport');
    }

    public function test_a_changed_channel_policy_makes_a_saved_notice_stale_even_when_state_and_mode_are_unchanged(): void
    {
        $this->lifecycle('enforce', 72);
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $owner = $this->member($b, 'owner');
        $this->reconcile($b);
        $spy = $this->transportSpy();
        Queue::fake();
        $this->pass();
        $event = Event::query()->where('kind', AccessNoticeDetector::GRACE)->sole();
        $delivery = Delivery::query()->where('event_id', $event->id)->where('channel', 'email')->sole();
        $api = fn () => $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/notifications')->json('data.0.applies');
        $this->assertTrue($api());

        config(['commercial_billing.access_lifecycle.storefront.grace.web' => 'closed']);      // policy edit only: same state, same mode

        $this->assertSame('enforce', app(CommercialAccessLifecycle::class)->decide($b->fresh())->mode);
        $this->assertSame('stale', app(PaygNotificationDeliveryService::class)->staleReason($event, CarbonImmutable::now()));
        $this->assertFalse($api(), 'the API reflects the current validity');
        $this->assertSame('aborted_cancelled', app(PaygNotificationDeliveryService::class)->process((string) $delivery->id));
        $this->assertSame([Delivery::CANCELLED, 'stale', 0], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason, $spy->calls]);
    }

    public function test_enforce_copy_uses_the_recorded_grace_end_and_the_configured_channel_policy(): void
    {
        $this->lifecycle();
        config(['commercial_billing.access_lifecycle.storefront.paused.web' => 'open']);   // only QR closes when paused
        $this->on();
        $b = $this->restaurant();
        $grace = $this->reconcile($b);
        $this->pass();
        Carbon::setTestNow($this->base->addHours(73));
        $this->reconcile($b);
        $this->pass();

        $graceText = NoticeCopy::body(AccessNoticeDetector::GRACE, Event::query()->where('kind', AccessNoticeDetector::GRACE)->sole()->publicFacts(), 'K');
        $pausedText = NoticeCopy::body(AccessNoticeDetector::PAUSED, Event::query()->where('kind', AccessNoticeDetector::PAUSED)->sole()->publicFacts(), 'K');

        $expectedEnd = $grace->grace_ends_at->setTimezone('Asia/Karachi')->format('j M Y, g:i a T');
        $this->assertStringContainsString("A grace period is active until {$expectedEnd}.", $graceText);
        $this->assertStringContainsString('The current policy closes no public ordering channel.', $graceText);
        $this->assertStringContainsString('Closed by the current policy: QR table ordering.', $pausedText);
        $this->assertStringNotContainsString('web ordering', $pausedText);
        $this->assertStringContainsString('checked separately against your wallet funds', $pausedText);
    }

    // ---- stale cancellation ---------------------------------------------------------------------------------------------------------------------------------

    public function test_a_grace_notice_is_stale_after_the_pause_and_after_a_recovery_and_a_paused_notice_after_a_recovery(): void
    {
        $this->lifecycle();
        $this->on();
        $b = $this->restaurant();
        $this->reconcile($b);
        $this->pass();
        $service = app(PaygNotificationDeliveryService::class);
        $grace = Event::query()->where('kind', AccessNoticeDetector::GRACE)->sole();
        $this->assertNull($service->staleReason($grace, CarbonImmutable::now()), 'fresh: relevant');

        Carbon::setTestNow($this->base->addHours(73));                         // the grace ended: paused at that exact second, before any job runs
        $this->assertSame('stale', $service->staleReason($grace, CarbonImmutable::now()), 'grace notice after the pause (derived state)');
        $this->reconcile($b);
        $this->pass();
        $paused = Event::query()->where('kind', AccessNoticeDetector::PAUSED)->sole();
        $this->assertNull($service->staleReason($paused, CarbonImmutable::now()));

        $this->fund($b, 10_000_000);
        $this->reconcile($b);
        $this->assertSame('stale', $service->staleReason($grace->fresh(), CarbonImmutable::now()), 'grace notice after the recovery');
        $this->assertSame('stale', $service->staleReason($paused->fresh(), CarbonImmutable::now()), 'paused notice after the recovery');
        $this->pass();
        $recovered = Event::query()->where('kind', AccessNoticeDetector::RECOVERED)->sole();
        $this->assertNull($service->staleReason($recovered, CarbonImmutable::now()));
    }

    public function test_a_suspended_restaurant_never_gets_a_recovery_notice_and_a_pending_delivery_is_cancelled_with_zero_sends(): void
    {
        $this->lifecycle();
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $this->reconcile($b);
        $this->fund($b, 10_000_000);
        $this->reconcile($b);
        $spy = $this->transportSpy();
        Queue::fake();
        $this->pass();                                                         // records grace + recovery and queues their emails
        Business::withoutGlobalScopes()->whereKey($b->id)->update(['is_active' => false]);        // suspended before the jobs ran
        $recovery = Event::query()->where('kind', AccessNoticeDetector::RECOVERED)->sole();
        $delivery = Delivery::query()->where('event_id', $recovery->id)->where('channel', 'email')->sole();

        $outcome = app(PaygNotificationDeliveryService::class)->process((string) $delivery->id);

        $this->assertSame('aborted_cancelled', $outcome);
        $this->assertSame([Delivery::CANCELLED, 'condition_cleared', 0], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason, $spy->calls]);
    }

    public function test_a_policy_mode_change_after_recording_makes_the_notice_stale(): void
    {
        $this->lifecycle('enforce', 72);
        $this->on();
        $b = $this->restaurant();
        $this->reconcile($b);
        $this->pass();
        $event = Event::query()->where('kind', AccessNoticeDetector::GRACE)->sole();

        $this->lifecycle('observe', 72);                                      // the enforced claim (grace until ...) no longer holds

        $this->assertSame('stale', app(PaygNotificationDeliveryService::class)->staleReason($event, CarbonImmutable::now()));
    }

    // ---- switch at send time, queue race, mode transitions, isolation -------------------------------------------------------------------------------------

    public function test_the_access_switch_is_enforced_at_send_time_and_a_duplicate_job_sends_once(): void
    {
        $this->lifecycle();
        $this->on();
        config(['commercial_notifications.email_enabled' => true]);
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $this->reconcile($b);
        $spy = $this->transportSpy();
        Queue::fake();
        $this->pass();
        $delivery = Delivery::query()->where('channel', 'email')->sole();
        $service = app(PaygNotificationDeliveryService::class);

        config(['commercial_notifications.access.enabled' => false]);
        $this->assertSame('aborted_pending', $service->process((string) $delivery->id));
        $this->assertSame(0, $spy->calls, 'disabled after queueing: zero transport calls');

        config(['commercial_notifications.access.enabled' => true]);
        Carbon::setTestNow(CarbonImmutable::now()->addMinutes(10));
        $job = new SendPaygNotification((string) $delivery->id);
        $job->handle($service);
        $job->handle($service);                                               // the race: a duplicate job
        $this->assertSame([1, Delivery::SENT], [$spy->calls, $delivery->fresh()->status]);
    }

    public function test_off_observe_on_transitions_and_cross_tenant_isolation_for_the_api(): void
    {
        $this->lifecycle();
        $a = $this->restaurant();
        $other = $this->restaurant();
        $ownerA = $this->member($a, 'owner');
        $managerA = $this->member($a, 'manager');
        $operatorA = $this->member($a, 'operator');
        $ownerB = $this->member($other, 'owner');
        $this->reconcile($a);
        $this->reconcile($other);
        $api = fn (User $u, Business $biz) => array_column($this->actingAs($u)->withHeader('X-Business-Id', $biz->id)->getJson('/api/v1/billing/notifications')->json('data') ?? [], 'kind');

        config(['commercial_notifications.mode' => 'off', 'commercial_notifications.access.enabled' => true]);
        $this->pass();
        $this->assertSame(0, Event::query()->count(), 'off: nothing recorded');

        config(['commercial_notifications.mode' => 'observe']);
        $this->pass();
        $this->assertSame([2, 0, []], [Event::query()->where('generation_mode', 'observe')->count(), Delivery::query()->count(), $api($ownerA, $a)], 'observe: recorded, no deliveries, hidden');

        config(['commercial_notifications.mode' => 'on']);
        $this->pass();
        $this->assertSame(2, Event::query()->count(), 'the observed transitions are not re-recorded as on');
        $this->assertSame([], $api($ownerA, $a), 'observe -> on: never exposed');

        // A genuinely new transition while on is recorded and shown, to owners and managers of its own restaurant only.
        Carbon::setTestNow($this->base->addHours(73));
        $this->reconcile($a);
        $this->pass();
        $this->assertSame([AccessNoticeDetector::PAUSED], $api($ownerA, $a));
        $this->assertSame([AccessNoticeDetector::PAUSED], $api($managerA, $a));
        $this->actingAs($operatorA)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
        $this->actingAs($ownerB)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
        $this->assertSame([], $api($ownerB, $other), 'the other restaurant sees nothing of A');
        $row = $this->actingAs($ownerA)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->json('data.0');
        $this->assertStringNotContainsString((string) $other->id, json_encode($row));

        config(['commercial_notifications.access.enabled' => false]);
        $this->assertSame([], $api($ownerA, $a), 'the access switch hides access notices');
    }

    // ---- no writes -------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_detector_pass_writes_nothing_to_access_wallet_or_commission_tables(): void
    {
        $this->lifecycle();
        $this->on();
        $b = $this->restaurant();
        $this->member($b, 'owner');
        $this->reconcile($b);
        $this->pass();
        Carbon::setTestNow($this->base->addHours(73));
        $this->reconcile($b);
        $this->pass();                                                        // both transitions are recorded here
        $tables = ['business_commercial_access_states', 'business_commercial_access_transitions', 'business_wallets', 'wallet_transactions', 'wallet_reservations',
            'wallet_topups', 'commercial_finance_incidents', 'business_billing_pricing_versions', 'business_billing_modes'];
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

        $this->assertSame([], $writes);
        $this->assertSame($before, $snapshot());
        $this->assertSame(2, Event::query()->whereIn('kind', AccessNoticeDetector::KINDS)->count());
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------------------------------------------------

    private function restaurant(): Business
    {
        $ends = $this->base->subDays(10);
        $business = Business::create([
            'name' => 'Access '.uniqid(), 'slug' => 'access-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        $business->forceFill(['trial_started_at' => $ends->subDays(14), 'trial_ends_at' => $ends])->save();
        app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $ends->subDays(14), $ends);
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $unique = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$unique,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $admin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp);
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
