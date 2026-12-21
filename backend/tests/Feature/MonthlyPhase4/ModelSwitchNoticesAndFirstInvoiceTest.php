<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeDeliveryService;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Mail\SubscriptionNoticeMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * QA-BILL-2: a switch to PAYG never sends "Your subscription was cancelled"; a monthly notice is never delivered once the restaurant is on
 * PAYG (checked again at send time); each switch raises its own "You moved to ..." notice.
 * QA-BILL-13: PAYG -> monthly issues the first invoice inside the switch (the scheduled run then issues nothing more), the consent window and
 * the switch response state it, and `paid_until` is null for a period that was never paid.
 */
class ModelSwitchNoticesAndFirstInvoiceTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    private const URL = '/api/v1/billing/subscription/model-transition';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze();
        $this->enable();
        config(['commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.monthly.notices_mode' => 'on',
            'commercial_billing.notices.email_enabled' => true, 'commercial_billing.notices.approved_copy' => ['*']]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function owner(Business $business): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);

        return $user;
    }

    private function offered(int $price = 800000): SubscriptionPlanVersion
    {
        $version = $this->publishedVersion(['ai_bot', 'order_placement', 'web_ordering', 'analytics'], [], $price);
        SubscriptionPlan::query()->whereKey($version->plan_id)->update(['current_version_id' => $version->id]);

        return $version;
    }

    private function toMonthly(User $owner, Business $b, SubscriptionPlanVersion $v, string $key)
    {
        return $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->postJson(self::URL, ['to_model' => 'monthly_subscription', 'plan_version_id' => $v->id,
            'accepted_price_minor' => (int) $v->price_minor, 'pricing_terms_version' => config('commercial_billing.monthly_pricing_terms_version'), 'consent' => true, 'idempotency_key' => $key]);
    }

    /** @return list<string> */
    private function kinds(Business $b): array
    {
        return CommercialNotificationEvent::query()->where('business_id', $b->id)->orderBy('created_at')->pluck('kind')->all();
    }

    public function test_payg_to_monthly_issues_the_first_invoice_in_the_switch_and_the_scheduled_run_adds_none(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness();                                    // trial ended 60 days ago
        $owner = $this->owner($b);

        $show = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson(self::URL)->assertOk();
        $this->assertSame($this->t0->toIso8601String(), $show->json('data.first_invoice.due_at'));
        $this->assertTrue($show->json('data.first_invoice.due_now'));
        $this->assertSame($this->t0->addHours(72)->toIso8601String(), $show->json('data.first_invoice.grace_ends_at'));
        $this->assertSame(800000, $show->json('data.plans.0.price.amount_minor'));

        $r = $this->toMonthly($owner, $b, $v, 'first-inv')->assertCreated();
        $invoice = SubscriptionInvoice::query()->where('business_id', $b->id)->sole();
        $this->assertSame(['initial', 'open', 800000], [$invoice->kind, $invoice->status, (int) $invoice->amount_minor]);
        $r->assertJsonPath('data.first_invoice.id', $invoice->id)->assertJsonPath('data.first_invoice.amount_minor', 800000)
            ->assertJsonPath('data.first_invoice.due_at', $invoice->due_at->toIso8601String())->assertJsonPath('data.first_invoice.status', 'open');

        Artisan::call('subscriptions:issue-invoices');
        $this->advanceTo('2027-02-10 09:20:00');
        Artisan::call('subscriptions:issue-invoices');
        $this->assertSame(1, SubscriptionInvoice::query()->where('business_id', $b->id)->count(), 'the scheduled run never issues a second invoice');

        // A replay of the same request returns the same switch and the same invoice.
        $this->toMonthly($owner, $b, $v, 'first-inv')->assertOk()->assertJsonPath('data.first_invoice.id', $invoice->id);
        $this->assertSame(1, SubscriptionInvoice::query()->where('business_id', $b->id)->count());

        // The old PAYG trial end is coverage, never a payment: nothing is "paid until" yet.
        $sub = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/subscription')->assertOk();
        $this->assertNull($sub->json('data.subscription.paid_until'));
        $this->assertSame('grace', $sub->json('data.subscription.state'));
        $this->assertContains(E::MODEL_SWITCHED_TO_MONTHLY, $this->kinds($b));
        $this->assertContains(E::INVOICE_ISSUED, $this->kinds($b));
    }

    public function test_a_switch_during_a_long_trial_issues_nothing_early_and_states_the_trial_end_as_the_due_date(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness($this->t0->addDays(20));
        $owner = $this->owner($b);

        $show = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson(self::URL)->assertOk();
        $this->assertSame($this->t0->addDays(20)->toIso8601String(), $show->json('data.first_invoice.due_at'));
        $this->assertFalse($show->json('data.first_invoice.due_now'));

        $this->toMonthly($owner, $b, $v, 'trial-inv')->assertCreated()->assertJsonPath('data.first_invoice', null);
        $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $b->id)->count(), 'outside the lead window, as the scheduled run');
    }

    public function test_no_invoice_is_issued_in_the_switch_while_monthly_servicing_is_off(): void
    {
        $this->enable(true, false);
        $v = $this->offered();
        $b = $this->paygBusiness();
        $owner = $this->owner($b);

        $this->toMonthly($owner, $b, $v, 'off-inv')->assertCreated()->assertJsonPath('data.first_invoice', null);
        $this->assertSame(0, SubscriptionInvoice::query()->where('business_id', $b->id)->count());
    }

    public function test_paid_until_is_the_end_of_the_paid_period_not_the_trial(): void
    {
        [$b, $subscription] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->owner($b);

        $sub = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id)->getJson('/api/v1/billing/subscription')->assertOk();
        $this->assertSame($this->t0->addDays(10)->toIso8601String(), $sub->json('data.subscription.paid_until'));
        $this->assertSame($subscription->id, $sub->json('data.subscription.id'));
    }

    public function test_monthly_to_payg_sends_the_move_notice_and_never_a_cancelled_notice(): void
    {
        [$b, $subscription] = $this->monthlyWithPeriod($this->t0->subHour());    // the paid period has just ended
        $owner = $this->owner($b);

        app(ModelTransitionService::class)->switchNow($b->id, 'payg', $this->admin()->id, 'Owner asked for PAYG', 'to-payg', null, 'payg_terms');

        $this->assertNotContains(E::CANCELLED, $this->kinds($b), 'a switch is not a cancellation');
        $this->assertContains(E::MODEL_SWITCHED_TO_PAYG, $this->kinds($b));
        $this->assertNotNull(BusinessSubscription::query()->find($subscription->id)->cancelled_at);

        app(SubscriptionNoticeDeliveryService::class)->run();
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->hasTo($owner->email) && str_contains($m->render(), 'You moved to Pay-as-you-go'));
        Mail::assertNotSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => str_contains($m->render(), 'Your subscription was cancelled'));
    }

    public function test_a_monthly_notice_recorded_before_a_switch_to_payg_is_suppressed_at_send_time(): void
    {
        [$b, $subscription] = $this->monthlyWithPeriod($this->t0->subHour());
        $owner = $this->owner($b);
        // A genuine cancellation notice recorded while the restaurant was monthly, still pending...
        DB::table('business_subscriptions')->where('id', $subscription->id)->update(['cancel_at_period_end' => true]);
        event(new E(E::CANCELLED, (string) $b->id, (string) $subscription->id, (string) $subscription->id, 'cancel:'.$subscription->id, $this->t0, []));
        $this->assertSame(1, Delivery::query()->where('status', Delivery::PENDING)->count());

        // ...then the restaurant moves to PAYG before it is sent.
        DB::table('business_subscriptions')->where('id', $subscription->id)->update(['cancel_at_period_end' => false]);
        app(ModelTransitionService::class)->switchNow($b->id, 'payg', $this->admin()->id, 'Owner asked for PAYG', 'to-payg-2', null, 'payg_terms');

        app(SubscriptionNoticeDeliveryService::class)->run();
        $cancelled = CommercialNotificationEvent::query()->where('business_id', $b->id)->where('kind', E::CANCELLED)->sole();
        $row = Delivery::query()->where('event_id', $cancelled->id)->sole();
        $this->assertSame([Delivery::SUPPRESSED, 'billing_model_changed'], [$row->status, $row->suppression_reason]);
        Mail::assertNotSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => str_contains($m->render(), 'Your subscription was cancelled'));
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->hasTo($owner->email) && str_contains($m->render(), 'You moved to Pay-as-you-go'));
    }

    public function test_a_move_notice_goes_stale_when_the_restaurant_has_moved_again(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness();
        $owner = $this->owner($b);
        config(['commercial_billing.notices.email_enabled' => false]);        // record now, send later
        $this->toMonthly($owner, $b, $v, 'move-1')->assertCreated();
        $toMonthly = CommercialNotificationEvent::query()->where('business_id', $b->id)->where('kind', E::MODEL_SWITCHED_TO_MONTHLY)->sole();

        $this->assertNull(app(\App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeRecorder::class)->reevaluate($toMonthly));
        // Back to PAYG (SuperAdmin, immediate): the "You moved to Monthly" notice is no longer true.
        $admin = $this->admin();
        app(\App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService::class)->voidOpenInvoice((string) SubscriptionInvoice::query()->where('business_id', $b->id)->sole()->id, (string) $admin->id, 'Owner changed their mind');
        $this->advanceTo('2027-02-10 09:00:05');
        app(ModelTransitionService::class)->switchNow($b->id, 'payg', $admin->id, 'Back to PAYG', 'move-2', null, 'payg_terms');
        $this->assertSame('billing_model_changed', app(\App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeRecorder::class)->reevaluate($toMonthly->fresh()));
    }
}
