<?php

namespace Tests\Feature\MonthlyPhase4\Controls;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionRefund;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Spec §8.7 and A-3: cancellation, its withdrawal (no resurrection once closed) and audited complimentary periods. */
class CancellationAndComplimentaryTest extends TestCase
{
    use AdminControlsFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootControls();
    }

    private function cancelBody(BusinessSubscription $s, string $mode = 'period_end', array $extra = []): array
    {
        return ['mode' => $mode, 'reason' => 'Customer asked to stop', 'lock_version' => $s->fresh()->lock_version] + $extra;
    }

    public function test_cancel_at_period_end_keeps_coverage_audits_and_is_idempotent(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $coveredUntil = CarbonImmutable::now()->addMonth();

        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), $this->cancelBody($s), $this->idem('c-1'))->assertOk()
            ->assertJsonPath('data.detail.subscription.cancellation.at_period_end', true)->assertJsonPath('data.detail.subscription.state', 'active')
            ->assertJsonPath('data.detail.actions.uncancel', true)->assertJsonPath('data.result.money_movement', 'none');
        $row = $s->fresh();
        $this->assertTrue($row->cancel_at_period_end);
        $this->assertSame($coveredUntil->toIso8601String(), CarbonImmutable::instance($row->cancelled_at)->toIso8601String());
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.cancel_at_period_end')->where('actor_id', $admin->id)->where('reason', 'Customer asked to stop')->exists());

        $version = $row->lock_version;
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), $this->cancelBody($s) , $this->idem('c-1'))->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame($version, $s->fresh()->lock_version, 'replay changes nothing');
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.cancel_at_period_end')->count());
    }

    public function test_stale_lock_version_reason_and_immediate_confirmation_are_enforced(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), ['mode' => 'period_end', 'reason' => 'stale call', 'lock_version' => 99])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_VERSION_CONFLICT');
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), ['mode' => 'period_end', 'lock_version' => 0])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), ['mode' => 'period_end', 'reason' => 'no version'])->assertStatus(422);
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), ['mode' => 'soon', 'reason' => 'bad mode', 'lock_version' => 0])->assertStatus(422);
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), $this->cancelBody($s, 'immediate'))->assertStatus(422)->assertJsonPath('error.code', 'IMMEDIATE_CANCELLATION_NOT_CONFIRMED');
        $this->assertFalse($s->fresh()->cancel_at_period_end);
        $this->assertNull($s->fresh()->cancelled_at);
    }

    public function test_immediate_cancellation_closes_the_subscription_with_no_money_movement(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), $this->cancelBody($s, 'immediate', ['confirm_immediate' => true]))->assertOk()
            ->assertJsonPath('data.detail.subscription.state', 'cancelled')->assertJsonPath('data.detail.actions.cancel_immediately', false);
        $this->assertNull($s->fresh()->current_guard);
        $this->assertSame(0, SubscriptionPayment::count() + SubscriptionRefund::count());
        $this->assertSame(1, SubscriptionPeriod::where('subscription_id', $s->id)->whereNull('voided_at')->count(), 'coverage is kept as history, not deleted');
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.cancelled_immediately')->exists());
        // a further cancel finds the subscription closed
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), $this->cancelBody($s))->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_CLOSED');
    }

    public function test_uncancel_withdraws_a_pending_cancellation_and_restores_nothing_else(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $target = $this->publishedVersion();
        $service = app(SubscriptionService::class);
        $service->schedulePlanChange($s->id, $target->id, CarbonImmutable::now()->addDays(60), 'move up', $this->actor());
        $service->cancelAtPeriodEnd($s->id, 'customer leaving', $this->actor());
        $this->assertNull($s->fresh()->scheduled_plan_version_id, 'the cancellation dropped the scheduled change');

        $this->actingAs($admin)->postJson($this->url($s->business_id, 'uncancel'), ['reason' => 'Customer changed their mind', 'lock_version' => $s->fresh()->lock_version], $this->idem('u-1'))->assertOk()
            ->assertJsonPath('data.detail.subscription.cancellation.at_period_end', false)->assertJsonPath('data.detail.actions.cancel_at_period_end', true);
        $row = $s->fresh();
        $this->assertFalse($row->cancel_at_period_end);
        $this->assertNull($row->cancelled_at);
        $this->assertNull($row->cancel_reason);
        $this->assertNull($row->scheduled_plan_version_id, 'a dropped scheduled change is not silently restored');
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.cancellation_withdrawn')->firstOrFail();
        $this->assertSame('Customer changed their mind', $audit->reason);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertFalse($audit->new_values['scheduled_plan_change_restored']);

        // replay and a call on a subscription that is not cancelling are harmless
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'uncancel'), ['reason' => 'Customer changed their mind', 'lock_version' => 0], $this->idem('u-1'))->assertOk()->assertJsonPath('data.replayed', true);
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'uncancel'), ['reason' => 'again without key', 'lock_version' => $row->lock_version])->assertOk();
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.cancellation_withdrawn')->count());
    }

    public function test_renewal_invoicing_resumes_after_uncancel_inside_the_lead_window(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'cancel'), $this->cancelBody($s))->assertOk();
        $this->travelTo(CarbonImmutable::now()->addDays(26));                                       // 4 days before the period ends: inside the 7 day lead window
        $this->assertSame(0, \App\Models\SubscriptionInvoice::count(), 'no invoice while cancelling');
        $response = $this->actingAs($admin)->postJson($this->url($s->business_id, 'uncancel'), ['reason' => 'Stays after all', 'lock_version' => $s->fresh()->lock_version])->assertOk();
        $this->assertNotNull($response->json('data.result.invoice_id'));
        $this->assertSame('renewal', \App\Models\SubscriptionInvoice::firstOrFail()->kind);
    }

    public function test_no_resurrection_once_the_cancellation_took_effect(): void
    {
        $admin = $this->superAdmin();
        // closed by the clock after a period-end cancellation
        $s = $this->coveredSubscription();
        app(SubscriptionService::class)->cancelAtPeriodEnd($s->id, 'leaving', $this->actor());
        $this->travelTo(CarbonImmutable::now()->addMonth()->addMinute());
        app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionTransitionRecorder::class)->record($s->fresh(), CarbonImmutable::now(), 'reconcile');
        $this->assertNull($s->fresh()->current_guard);
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'uncancel'), ['reason' => 'too late', 'lock_version' => $s->fresh()->lock_version])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_CLOSED');
        $this->assertTrue($s->fresh()->cancel_at_period_end);

        // closed by an immediate cancellation
        $this->bootControls();
        $i = $this->coveredSubscription();
        app(SubscriptionService::class)->cancelImmediately($i->id, 'closed now', $this->actor());
        $this->actingAs($admin)->postJson($this->url($i->business_id, 'uncancel'), ['reason' => 'too late', 'lock_version' => $i->fresh()->lock_version])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_CLOSED');
        $this->assertNotNull($i->fresh()->cancelled_at);

        // service level: the effective instant itself is closed (half-open), even before any recorder ran
        $this->bootControls();
        $j = $this->coveredSubscription();
        app(SubscriptionService::class)->cancelAtPeriodEnd($j->id, 'leaving', $this->actor());
        $this->expectExceptionMessageMatches('/closed/');
        app(SubscriptionService::class)->uncancel($j->id, 'at the boundary', $this->actor(), null, CarbonImmutable::parse($j->fresh()->cancelled_at));
    }

    public function test_complimentary_period_needs_a_key_extends_coverage_once_and_shows_on_the_timeline(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $body = ['months' => 2, 'reason' => 'Goodwill after an outage', 'lock_version' => $s->lock_version];

        $this->actingAs($admin)->postJson($this->url($s->business_id, 'complimentary'), $body)->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'complimentary'), ['months' => 13] + $body, $this->idem('comp-x'))->assertStatus(422);
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'complimentary'), ['reason' => 'x'] + $body, $this->idem('comp-x'))->assertStatus(422);

        $created = $this->actingAs($admin)->postJson($this->url($s->business_id, 'complimentary'), $body, $this->idem('comp-1'))->assertCreated();
        $timeline = collect($created->json('data.detail.subscription.coverage_timeline'));
        $this->assertSame(['complimentary', 'complimentary'], $timeline->pluck('source')->all());
        $this->assertSame('Goodwill after an outage', $timeline->last()['reason']);
        $this->assertSame(CarbonImmutable::now()->addMonths(3)->toIso8601String(), CarbonImmutable::parse($created->json('data.detail.subscription.status.covered_until'))->toIso8601String());

        $this->actingAs($admin)->postJson($this->url($s->business_id, 'complimentary'), $body, $this->idem('comp-1'))->assertOk()->assertJsonPath('data.replayed', true);
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'complimentary'), ['months' => 3] + $body, $this->idem('comp-1'))->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(2, SubscriptionPeriod::where('subscription_id', $s->id)->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.complimentary_period_granted')->where('reason', 'Goodwill after an outage')->count());
    }

    public function test_complimentary_period_is_refused_on_a_stale_version_or_a_closed_subscription(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'complimentary'), ['months' => 1, 'reason' => 'stale', 'lock_version' => 77], $this->idem('stale'))->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_VERSION_CONFLICT');
        app(SubscriptionService::class)->cancelImmediately($s->id, 'closed', $this->actor());
        $this->actingAs($admin)->postJson($this->url($s->business_id, 'complimentary'), ['months' => 1, 'reason' => 'closed one', 'lock_version' => $s->fresh()->lock_version], $this->idem('closed'))->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_CLOSED');
        $this->assertSame(1, SubscriptionPeriod::where('subscription_id', $s->id)->count());
    }
}
