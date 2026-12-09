<?php

namespace Tests\Feature\MonthlyPhase4\Controls;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Models\CommercialAuditRecord;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Spec §8.6, D-7, D-13, A-4: scheduled plan changes only (no immediate change in v1), with notice, consent and the price delta confirmed. */
class PlanChangeControlsTest extends TestCase
{
    use AdminControlsFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootControls();
    }

    private function schedule(string $businessId, array $body, string $key = 'sched-1'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->superAdmin())->postJson($this->url($businessId, 'plan-change'), $body, $this->idem($key));
    }

    public function test_preview_shows_the_price_delta_the_notice_and_the_first_renewal_boundary(): void
    {
        $s = $this->coveredSubscription($this->publishedVersion(price: 500000, name: 'Growth'));
        $up = $this->publishedVersion(price: 800000, name: 'Pro');
        $preview = $this->actingAs($this->superAdmin())->getJson($this->url($s->business_id, 'plan-change/preview').'?plan_version_id='.$up->id)->assertOk();
        $preview->assertJsonPath('data.price_delta_minor', 300000)->assertJsonPath('data.direction', 'upgrade')->assertJsonPath('data.notice_days', 30)
            ->assertJsonPath('data.from.price_minor', 500000)->assertJsonPath('data.to.price_minor', 800000);
        $this->assertSame(CarbonImmutable::now()->addDays(30)->toIso8601String(), CarbonImmutable::parse($preview->json('data.earliest_effective_start'))->toIso8601String());
        // the covered month ends in 30/31 days: the suggested start is the boundary at or after the earliest date
        $this->assertGreaterThanOrEqual(CarbonImmutable::now()->addDays(30)->getTimestamp(), CarbonImmutable::parse($preview->json('data.suggested_effective_start'))->getTimestamp());
        $consent = $this->actingAs($this->superAdmin())->getJson($this->url($s->business_id, 'plan-change/preview').'?plan_version_id='.$up->id.'&customer_consent=1')->assertOk();
        $this->assertSame(CarbonImmutable::now()->toIso8601String(), CarbonImmutable::parse($consent->json('data.earliest_effective_start'))->toIso8601String());
    }

    public function test_schedules_a_plan_change_with_notice_confirms_the_delta_audits_and_raises_the_owner_notice_event(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        $s = $this->coveredSubscription($this->publishedVersion(price: 800000, name: 'Pro'));
        $down = $this->publishedVersion(price: 500000, name: 'Growth');
        $effective = CarbonImmutable::now()->addDays(45);
        $body = ['plan_version_id' => $down->id, 'effective_start' => $effective->toIso8601String(), 'reason' => 'Downgrade agreed with the customer', 'lock_version' => $s->lock_version, 'confirm_price_delta_minor' => -300000];

        $this->schedule($s->business_id, array_merge($body, ['confirm_price_delta_minor' => 0]))->assertStatus(409)->assertJsonPath('error.code', 'PLAN_CHANGE_PRICE_CONFIRMATION_MISMATCH')->assertJsonPath('error.details.price_delta_minor', -300000);
        $this->assertNull($s->fresh()->scheduled_plan_version_id);

        $this->schedule($s->business_id, $body)->assertCreated()->assertJsonPath('data.result.direction', 'downgrade')
            ->assertJsonPath('data.detail.subscription.scheduled_change.price_delta_minor', -300000)->assertJsonPath('data.detail.actions.cancel_plan_change', true)->assertJsonPath('data.detail.actions.schedule_plan_change', false);
        $this->assertSame($down->id, $s->fresh()->scheduled_plan_version_id);
        $this->assertSame($s->plan_version_id, $s->fresh()->plan_version_id, 'the pinned version does not change now (no immediate change in v1)');
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.plan_change_scheduled')->where('reason', 'Downgrade agreed with the customer')->exists());
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PLAN_CHANGE_SCHEDULED && $e->subscriptionId === $s->id);

        // replay, and a second schedule while one exists
        $this->schedule($s->business_id, $body)->assertOk()->assertJsonPath('data.replayed', true);
        $this->schedule($s->business_id, ['lock_version' => $s->fresh()->lock_version] + $body, 'sched-2')->assertStatus(409)->assertJsonPath('error.code', 'PLAN_CHANGE_ALREADY_SCHEDULED');
    }

    public function test_notice_rules_short_notice_needs_a_recorded_consent_reference(): void
    {
        $s = $this->coveredSubscription();
        $target = $this->publishedVersion(price: 700000);
        $body = ['plan_version_id' => $target->id, 'effective_start' => CarbonImmutable::now()->addDays(10)->toIso8601String(), 'reason' => 'Customer asked by phone', 'lock_version' => $s->lock_version, 'confirm_price_delta_minor' => 200000];

        $this->schedule($s->business_id, $body)->assertStatus(422)->assertJsonPath('error.code', 'PLAN_CHANGE_NOTICE_TOO_SHORT');
        // consent shortens the notice but never lets the change replace a period already paid or an invoice already issued
        $this->schedule($s->business_id, ['effective_start' => CarbonImmutable::now()->toIso8601String(), 'consent_reference' => 'WA-ticket-4471'] + $body, 'k-2')->assertStatus(422)->assertJsonPath('error.code', 'PLAN_CHANGE_TOO_EARLY');
        $this->schedule($s->business_id, $body + ['consent_reference' => 'WA-ticket-4471'], 'k-3')->assertCreated();
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.plan_change_scheduled')->firstOrFail();
        $this->assertSame('WA-ticket-4471', $audit->reference);
        $this->assertTrue($audit->new_values['customer_consent_recorded']);
    }

    public function test_validation_same_version_unavailable_version_and_cancelling_subscription(): void
    {
        $s = $this->coveredSubscription();
        $effective = CarbonImmutable::now()->addDays(60)->toIso8601String();
        $base = ['effective_start' => $effective, 'reason' => 'Plan move', 'lock_version' => $s->lock_version, 'confirm_price_delta_minor' => 0];

        $this->schedule($s->business_id, ['plan_version_id' => $s->plan_version_id] + $base)->assertStatus(422)->assertJsonPath('error.code', 'PLAN_CHANGE_SAME_VERSION');
        $this->schedule($s->business_id, ['plan_version_id' => (string) \Illuminate\Support\Str::uuid()] + $base, 'k-b')->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_AVAILABLE');
        $this->schedule($s->business_id, ['plan_version_id' => $s->plan_version_id, 'reason' => 'x'] + $base, 'k-c')->assertStatus(422);
        $this->schedule($s->business_id, ['plan_version_id' => $s->plan_version_id, 'effective_start' => $effective, 'reason' => 'no confirm', 'lock_version' => 0], 'k-d')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $target = $this->publishedVersion(price: 600000);
        app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionService::class)->cancelAtPeriodEnd($s->id, 'leaving', $this->actor());
        $this->schedule($s->business_id, ['plan_version_id' => $target->id, 'lock_version' => $s->fresh()->lock_version, 'confirm_price_delta_minor' => 100000] + $base, 'k-e')->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_CANCELLING');
    }

    public function test_cancels_a_scheduled_change_with_an_audit_and_a_notice_event(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        $s = $this->coveredSubscription();
        $target = $this->publishedVersion(price: 600000);
        $this->schedule($s->business_id, ['plan_version_id' => $target->id, 'effective_start' => CarbonImmutable::now()->addDays(60)->toIso8601String(), 'reason' => 'Plan move', 'lock_version' => $s->lock_version, 'confirm_price_delta_minor' => 100000])->assertCreated();
        $admin = $this->superAdmin();
        $url = $this->url($s->business_id, 'plan-change');

        $this->actingAs($admin)->deleteJson($url, ['reason' => 'Customer declined', 'lock_version' => 0])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_VERSION_CONFLICT');
        $this->actingAs($admin)->deleteJson($url, ['lock_version' => $s->fresh()->lock_version])->assertStatus(422);
        $this->actingAs($admin)->deleteJson($url, ['reason' => 'Customer declined', 'lock_version' => $s->fresh()->lock_version], $this->idem('del-1'))->assertOk()->assertJsonPath('data.detail.subscription.scheduled_change', null);
        $this->assertNull($s->fresh()->scheduled_plan_version_id);
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription.plan_change_cancelled')->where('reason', 'Customer declined')->exists());
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PLAN_CHANGE_CANCELLED);
        $this->actingAs($admin)->deleteJson($url, ['reason' => 'Customer declined', 'lock_version' => 0], $this->idem('del-1'))->assertOk()->assertJsonPath('data.replayed', true);
        $this->actingAs($admin)->deleteJson($url, ['reason' => 'nothing left', 'lock_version' => $s->fresh()->lock_version])->assertStatus(409)->assertJsonPath('error.code', 'PLAN_CHANGE_NOT_SCHEDULED');
    }

    public function test_the_detail_lists_plan_version_history_timeline_invoices_and_transitions(): void
    {
        $s = $this->coveredSubscription();
        $target = $this->publishedVersion(price: 900000);
        $this->schedule($s->business_id, ['plan_version_id' => $target->id, 'effective_start' => CarbonImmutable::now()->addDays(60)->toIso8601String(), 'reason' => 'Plan move', 'lock_version' => $s->lock_version, 'confirm_price_delta_minor' => 400000])->assertCreated();
        $detail = $this->actingAs($this->superAdmin())->getJson($this->url($s->business_id))->assertOk()->json('data');
        $this->assertSame($s->id, $detail['subscription']['id']);
        $this->assertCount(2, $detail['subscription']['plan_version_history']);
        $this->assertSame('complimentary', $detail['subscription']['coverage_timeline'][0]['source']);
        $this->assertSame(0, $detail['subscription']['invoices_summary']['total']);
        $this->assertIsArray($detail['subscription']['transitions']);
        $this->assertTrue($detail['servicing_enabled']);
        $this->assertFalse($detail['transition_pending']);
    }
}
