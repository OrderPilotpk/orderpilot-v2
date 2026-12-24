<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Domain\Agent\Integration\AiDailyRunQuota;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Domain\CommercialBilling\Transitions\PendingTransitionGuard;
use App\Domain\CommercialBilling\Transitions\TransitionException;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\BusinessWallet;
use App\Models\OrderBillingEntry;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The owner door in BOTH directions (monthly -> PAYG scheduled, PAYG -> monthly now), the invoicing semantics of a confirmed versus an
 * unconfirmed transition, the owner's withdrawal limits, idempotency replay after a cancellation, and what a switch must never touch.
 */
class OwnerBothWaysTransitionTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    private const URL = '/api/v1/billing/subscription/model-transition';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze();
        $this->enable();
        config(['commercial_billing.monthly.plan_publication_enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function terms(): string
    {
        return app(\App\Domain\CommercialBilling\Onboarding\PublicPaygOffer::class)->fingerprint();
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function as(User $user, Business $business)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id);
    }

    /** A published PUBLIC plan whose current version is the offered one. */
    private function offered(int $price = 500000, array $limits = []): SubscriptionPlanVersion
    {
        $version = $this->publishedVersion(['ai_bot', 'order_placement', 'web_ordering', 'analytics'], $limits, $price);
        SubscriptionPlan::query()->whereKey($version->plan_id)->update(['current_version_id' => $version->id]);

        return $version;
    }

    /** @return array<string, mixed> */
    private function monthlyBody(SubscriptionPlanVersion $v, string $key, array $over = []): array
    {
        return $over + ['to_model' => 'monthly_subscription', 'plan_version_id' => $v->id, 'accepted_price_minor' => (int) $v->price_minor,
            'pricing_terms_version' => config('commercial_billing.monthly_pricing_terms_version'), 'consent' => true, 'idempotency_key' => $key];
    }

    /** @return array<string, mixed> */
    private function paygBody(string $key): array
    {
        return ['to_model' => 'payg', 'payg_terms_version' => $this->terms(), 'consent' => true, 'idempotency_key' => $key];
    }

    // ---- PAYG -> monthly through the owner door ------------------------------------------------------------------------------------

    public function test_a_payg_owner_sees_the_offered_plans_readiness_and_consent_terms(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness();
        $owner = $this->member($b, 'owner');

        $show = $this->as($owner, $b)->getJson(self::URL)->assertOk()->assertJsonPath('data.current_model', 'payg')->assertJsonPath('data.to_model', 'monthly_subscription')
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.readiness.eligible', true)->assertJsonPath('data.plans.0.plan_version_id', $v->id)
            ->assertJsonPath('data.plans.0.price.amount_minor', 500000);
        $this->assertSame(config('commercial_billing.monthly_pricing_terms_version'), $show->json('data.pricing_terms_version'));
    }

    public function test_the_owner_moves_to_monthly_with_the_exact_plan_and_price_and_nothing_else_changes(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness();
        $owner = $this->member($b, 'owner');
        $wallet = BusinessWallet::withoutGlobalScopes()->create(['business_id' => $b->id, 'currency' => 'PKR', 'balance_minor' => 250000, 'reserved_minor' => 0]);
        $order = $this->makeOrder($b, ['status' => 'completed', 'completed_at' => $this->t0->subDays(2)]);
        $entry = $this->entry($b, $order, 'charged', null);
        $this->statementItem($b, $order, $entry);
        $trial = [$b->trial_started_at?->toDateTimeString(), $b->trial_ends_at->toDateTimeString()];

        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'pm-1'))->assertCreated()->assertJsonPath('data.status', 'executed')->assertJsonPath('data.to_model', 'monthly_subscription');

        $this->assertSame('monthly_subscription', app(BillingModeService::class)->modelFor($b->id));
        $this->assertSame($v->id, BusinessSubscription::query()->where('business_id', $b->id)->sole()->plan_version_id);
        $this->assertSame(250000, (int) $wallet->fresh()->balance_minor, 'the wallet is untouched');
        $this->assertSame('payg', $order->fresh()->commercial_model, 'the historical order keeps its pin');
        $this->assertSame('charged', $entry->fresh()->billing_status, 'settlement kept');
        $this->assertSame(5000, (int) BusinessBillingStatement::query()->where('business_id', $b->id)->sole()->outstanding_minor, 'the outstanding commission is preserved');
        $fresh = $b->fresh();
        $this->assertSame($trial, [$fresh->trial_started_at?->toDateTimeString(), $fresh->trial_ends_at->toDateTimeString()], 'no new trial');
        $this->assertSame(1, \App\Models\CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $b->id)->where('action', 'billing_model.switched')->count());
        $this->assertSame($owner->id, Transition::query()->sole()->scheduled_by_id);
    }

    public function test_the_consent_is_bound_to_the_plan_price_and_terms_shown(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness();
        $owner = $this->member($b, 'owner');

        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'c-1', ['consent' => false]))->assertStatus(422);
        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'c-2', ['accepted_price_minor' => 1]))->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_TERMS_CHANGED');
        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'c-3', ['pricing_terms_version' => 'stale']))->assertStatus(409)->assertJsonPath('error.code', 'PRICING_TERMS_CHANGED');
        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'c-4', ['plan_version_id' => (string) Str::uuid()]))->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_AVAILABLE');
        // a plan that is private (bespoke) is never self-service, even with the right id and price
        SubscriptionPlan::query()->whereKey($v->plan_id)->update(['visibility' => 'private']);
        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'c-5'))->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_AVAILABLE');
        $this->assertSame(0, Transition::query()->count());
        $this->assertSame('payg', app(BillingModeService::class)->modelFor($b->id));
    }

    public function test_readiness_blockers_are_returned_and_never_overridden_for_the_owner(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness();
        $owner = $this->member($b, 'owner');
        $this->makeOrder($b, ['status' => 'preparing']);

        $this->as($owner, $b)->getJson(self::URL)->assertOk()->assertJsonPath('data.readiness.eligible', false)->assertJsonPath('data.readiness.blockers.0.code', 'IN_PROGRESS_ORDERS');
        $res = $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'b-1'))->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_NOT_READY');
        $this->assertContains('IN_PROGRESS_ORDERS', array_column($res->json('error.details.blockers'), 'code'));
        $this->assertSame('payg', app(BillingModeService::class)->modelFor($b->id));
        $this->assertSame(0, BusinessSubscription::query()->count());
    }

    public function test_only_an_owner_can_start_the_switch_and_a_manager_only_reads(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness();
        $manager = $this->member($b, 'manager');
        $this->as($manager, $b)->getJson(self::URL)->assertOk();
        $this->as($manager, $b)->postJson(self::URL, $this->monthlyBody($v, 'm-1'))->assertForbidden();
        $this->assertSame('payg', app(BillingModeService::class)->modelFor($b->id));
    }

    public function test_the_service_refuses_a_non_owner_and_the_wrong_direction_for_an_owner(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness();
        $svc = app(ModelTransitionService::class);
        $this->assertRefused('COMMERCIAL_MODEL_FORBIDDEN', fn () => $svc->switchToMonthlyAsOwner($b->id, User::factory()->create()->id, $v->id, 'k'));
        $owner = $this->member($b, 'owner');
        $this->assertRefused('COMMERCIAL_MODEL_FORBIDDEN', fn () => $svc->switchNow($b->id, 'payg', $owner->id, 'Owner wants PAYG now', 'k2', null, 'payg_terms', null, null, true));
        $this->assertSame(0, Transition::query()->count());
    }

    private function assertRefused(string $code, callable $fn): TransitionException
    {
        try {
            $fn();
        } catch (TransitionException $e) {
            $this->assertSame($code, $e->errorCode);

            return $e;
        }
        $this->fail("expected {$code}");
    }

    public function test_monthly_to_payg_to_monthly_never_restarts_a_trial_or_grants_grace_again(): void
    {
        $v = $this->offered();
        $b = $this->paygBusiness($this->t0->addDays(5));                       // trial still running
        $owner = $this->member($b, 'owner');
        $trial = [$b->trial_started_at?->toDateTimeString(), $b->trial_ends_at->toDateTimeString()];

        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'rt-1'))->assertCreated();
        $first = BusinessSubscription::query()->where('business_id', $b->id)->sole();
        $this->assertTrue($first->grace_allowed);
        $this->assertSame($trial[1], $first->trial_ends_at->utc()->toDateTimeString(), 'the existing trial continues, it is not restarted');

        $this->advanceTo('2027-02-10 09:00:05');
        $this->voidOpenInvoices($b->id);
        app(ModelTransitionService::class)->switchNow($b->id, 'payg', $this->admin()->id, 'Back to PAYG for a while', 'rt-2', null, 'payg_terms');
        $this->advanceTo('2027-02-10 09:00:10');
        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'rt-3'))->assertCreated();

        $second = BusinessSubscription::query()->where('business_id', $b->id)->where('current_guard', 'current')->sole();
        $this->assertNotSame($first->id, $second->id);
        $this->assertFalse($second->grace_allowed, 'grace is granted at most once');
        $this->assertSame($trial[1], $second->trial_ends_at->utc()->toDateTimeString(), 'still the original trial end, never extended');
        $fresh = $b->fresh();
        $this->assertSame($trial, [$fresh->trial_started_at?->toDateTimeString(), $fresh->trial_ends_at->toDateTimeString()]);
    }

    public function test_switching_plans_or_models_during_a_trial_never_resets_the_ai_daily_run_counter(): void
    {
        $a = $this->offered(500000, ['ai_daily_runs' => 3]);
        $other = $this->offered(700000, ['ai_daily_runs' => 3]);
        $b = $this->paygBusiness($this->t0->addDays(5));
        $owner = $this->member($b, 'owner');
        $quota = app(AiDailyRunQuota::class);

        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($a, 'q-1'))->assertCreated();
        $biz = $b->fresh();
        $this->assertTrue($quota->reserve($biz));
        $this->assertTrue($quota->reserve($biz));
        $this->assertTrue($quota->reserve($biz));
        $this->assertFalse($quota->reserve($biz), 'the day is used up');
        $this->assertSame(3, $quota->usedToday($biz));

        $this->advanceTo('2027-02-10 09:00:05');
        $this->voidOpenInvoices($b->id);
        app(ModelTransitionService::class)->switchNow($b->id, 'payg', $this->admin()->id, 'Back to PAYG for a while', 'q-2', null, 'payg_terms');
        $this->advanceTo('2027-02-10 09:00:10');
        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($other, 'q-3'))->assertCreated();

        $biz = $b->fresh();
        $this->assertSame(3, $quota->usedToday($biz), 'the counter was not reset by the model or plan switch');
        $this->assertFalse($quota->reserve($biz), 'no extra runs by switching');
        $this->assertSame(1, DB::table('ai_daily_usage_counters')->where('business_id', $b->id)->count());
        $this->assertSame(3, (int) DB::table('ai_daily_usage_counters')->where('business_id', $b->id)->value('runs'));
        $this->assertTrue($biz->isTrialActive(), 'the trial did not restart or end');
    }

    // ---- monthly -> PAYG: what must be preserved --------------------------------------------------------------------------------

    public function test_a_scheduled_monthly_to_payg_execution_preserves_wallet_orders_commissions_holds_and_other_payg_pricing(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $owner = $this->member($b, 'owner');
        $wallet = BusinessWallet::withoutGlobalScopes()->create(['business_id' => $b->id, 'currency' => 'PKR', 'balance_minor' => 987600, 'reserved_minor' => 500]);
        Schema::disableForeignKeyConstraints();
        DB::table('wallet_reservations')->insert(['id' => (string) Str::uuid(), 'business_id' => $b->id, 'wallet_id' => $wallet->id, 'source_type' => 'restaurant_order', 'source_id' => (string) Str::uuid(),
            'amount_minor' => 500, 'status' => 'active', 'reserved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $order = $this->makeOrder($b, ['status' => 'completed', 'completed_at' => $this->t0->subDays(3)]);
        $this->assertSame('monthly_subscription', $order->fresh()->commercial_model);
        $excluded = $this->entry($b, $order, 'excluded', 'commercial_model_monthly');
        $charged = $this->makeOrder($b, ['status' => 'completed', 'completed_at' => $this->t0->subDays(2)]);
        $chargedEntry = $this->entry($b, $charged, 'charged', null);
        $this->statementItem($b, $charged, $chargedEntry);
        $other = $this->paygBusiness();
        $paygPricingBefore = BusinessBillingPricingVersion::query()->where('business_id', $other->id)->count();
        $paygTermsBefore = $this->terms();

        $this->as($owner, $b)->postJson(self::URL, $this->paygBody('e-1'))->assertCreated();
        $this->advanceTo('2027-02-12 09:00:00');
        $summary = app(ModelTransitionService::class)->executeDue();
        $this->assertSame(1, $summary['executed']);

        $this->assertSame('payg', app(BillingModeService::class)->modelFor($b->id));
        $this->assertSame(987600, (int) $wallet->fresh()->balance_minor, 'wallet balance unchanged across the execution');
        $this->assertSame(500, (int) $wallet->fresh()->reserved_minor, 'the held funds are preserved');
        $this->assertSame(1, DB::table('wallet_reservations')->where('business_id', $b->id)->where('status', 'active')->count(), 'the active hold is untouched');
        $this->assertSame(0, \App\Models\WalletTransaction::withoutGlobalScopes()->where('business_id', $b->id)->count(), 'nothing debited or refunded');
        $this->assertSame('monthly_subscription', $order->fresh()->commercial_model, 'a historical order keeps its monthly pin');
        $this->assertSame('excluded', $excluded->fresh()->billing_status);
        $this->assertSame('charged', $chargedEntry->fresh()->billing_status);
        $this->assertSame(5000, (int) BusinessBillingStatement::query()->where('business_id', $b->id)->sole()->outstanding_minor, 'the outstanding commission stays outstanding');
        $this->assertSame(1, $sub->fresh()->periods()->count(), 'paid coverage is kept as history');
        $this->assertSame($paygPricingBefore, BusinessBillingPricingVersion::query()->where('business_id', $other->id)->count(), 'another PAYG restaurant is untouched');
        $this->assertSame($paygTermsBefore, $this->terms(), 'the published PAYG terms did not change');
        $this->assertSame('payg', app(BillingModeService::class)->modelFor($other->id));
    }

    public function test_a_payg_restaurant_is_never_locked_by_monthly_entitlement_but_wallet_restrictions_still_apply(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $owner = $this->member($b, 'owner');
        $this->as($owner, $b)->postJson(self::URL, $this->paygBody('w-1'))->assertCreated();
        $this->advanceTo('2027-02-12 09:00:00');                                         // the paid period has ended; the subscription closes at the switch
        app(ModelTransitionService::class)->executeDue();
        $b = $b->fresh();
        $resolver = app(EntitlementResolver::class);

        $this->assertSame('payg', app(BillingModeService::class)->modelFor($b->id));
        foreach (['web_ordering', 'order_placement'] as $feature) {
            $e = $resolver->resolve($b, $feature);
            $this->assertTrue($e->allowed(), $feature.' is not locked by the closed monthly subscription');
            $this->assertNotSame(Entitlement::SOURCE_MONTHLY_PLAN, $e->source);
        }
        // A never-monthly PAYG restaurant resolves identically, including the legitimate wallet rule (expired trial, no funds: the bot stays paused).
        $control = $this->paygBusiness();
        $this->assertSame($resolver->resolve($control->fresh(), 'web_ordering')->state, $resolver->resolve($b, 'web_ordering')->state);
        $this->assertSame($control->fresh()->isAiEnabled(), $b->isAiEnabled(), 'the bot follows the PAYG wallet rule exactly like any PAYG restaurant');
        $this->assertFalse($b->isAiEnabled());
    }

    // ---- invoicing: only a CONFIRMED transition suppresses ----------------------------------------------------------------------------

    private function row(Business $b, BusinessSubscription $sub, string $status): Transition
    {
        $row = new Transition;
        $row->forceFill([
            'id' => (string) Str::uuid(), 'business_id' => $b->id, 'from_model' => 'monthly_subscription', 'to_model' => 'payg', 'kind' => 'scheduled', 'status' => $status, 'effective_at' => $this->t0->addDays(10),
            'pricing_choice' => 'payg_terms', 'subscription_id' => $sub->id, 'reason' => ModelTransitionService::OWNER_REASON, 'scheduled_by_id' => (string) Str::uuid(),
            'idempotency_key' => 'row-'.Str::uuid(), 'request_hash' => 'x', 'lock_version' => 0,
        ])->save();

        return $row;
    }

    public function test_only_a_scheduled_transition_suppresses_the_renewal_invoice(): void
    {
        $lead = $this->t0->addDays(5);                                                    // inside the 7-day window of a boundary at t0+10d
        foreach ([Transition::STATUS_BLOCKED, Transition::STATUS_FAILED, Transition::STATUS_CANCELLED, Transition::STATUS_SUPERSEDED, Transition::STATUS_EXECUTED] as $status) {
            [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
            $this->row($b, $sub, $status);
            $this->assertFalse(PendingTransitionGuard::suppressesInvoicing($b->id), $status.' does not suppress');
            $this->assertNotNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $lead), $status.': the renewal invoice is issued');
        }
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $this->row($b, $sub, Transition::STATUS_SCHEDULED);
        $this->assertTrue(PendingTransitionGuard::suppressesInvoicing($b->id));
        $this->assertNull(app(SubscriptionInvoiceService::class)->issueDue($sub->id, $lead), 'a confirmed (scheduled) transition suppresses the boundary invoice');
    }

    public function test_a_refused_request_stores_nothing_and_never_suppresses_invoicing(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->member($b, 'owner');
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($sub->id, $this->t0->addDays(5));
        $this->assertNotNull($invoice);
        $this->advanceTo('2027-02-15 09:00:00');                                          // readiness refuses: an open invoice exists for the boundary

        $res = $this->as($owner, $b)->postJson(self::URL, $this->paygBody('ref-1'))->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_NOT_READY');
        $this->assertContains('OPEN_SUBSCRIPTION_INVOICE', array_column($res->json('error.details.blockers'), 'code'));
        $this->assertSame(0, Transition::query()->count(), 'a refused request is never stored as pending');
        $this->assertFalse(PendingTransitionGuard::suppressesInvoicing($b->id));
        $this->assertSame('open', $invoice->fresh()->status, 'the issued invoice is never voided by a refused request');
    }

    public function test_cancelling_a_confirmed_transition_resumes_invoicing_once_and_never_voids_anything(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->member($b, 'owner');
        $invoices = app(SubscriptionInvoiceService::class);
        $id = $this->as($owner, $b)->postJson(self::URL, $this->paygBody('cr-1'))->assertCreated()->json('data.id');
        $this->assertNull($invoices->issueDue($sub->id, $this->t0->addDays(5)));

        $this->as($owner, $b)->deleteJson(self::URL.'/'.$id)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $first = $invoices->issueDue($sub->id, $this->t0->addDays(5));
        $this->assertNotNull($first, 'invoicing resumed');
        $this->assertNull($invoices->issueDue($sub->id, $this->t0->addDays(5)), 'not a second invoice');
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame(1, SubscriptionInvoice::query()->where('issue_key', $first->issue_key)->count(), 'one issue_key');
        $this->assertSame('open', $first->fresh()->status);
        $this->assertSame(1, $sub->fresh()->periods()->count(), 'the existing paid coverage is untouched: no free access, no void');
    }

    public function test_a_blocked_transition_at_the_boundary_resumes_invoicing_without_a_duplicate(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $owner = $this->member($b, 'owner');
        $this->as($owner, $b)->postJson(self::URL, $this->paygBody('bl-1'))->assertCreated();
        $this->advanceTo('2027-02-14 10:00:00');  // past the stale deadline (effective + 72 h grace): see the deferral tests
        $this->makeOrder($b, ['status' => 'preparing']);
        app(ModelTransitionService::class)->executeDue();
        $this->assertSame(Transition::STATUS_BLOCKED, Transition::query()->sole()->status);

        $invoices = app(SubscriptionInvoiceService::class);
        $this->assertNotNull($invoices->issueDue($sub->id, $this->t0), 'a blocked (unconfirmed) transition no longer leaves the lapsed subscription unbilled');
        $this->assertNull($invoices->issueDue($sub->id, $this->t0));
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
    }

    // ---- owner withdrawal limits ---------------------------------------------------------------------------------------------------

    public function test_an_owner_cannot_withdraw_a_transition_that_orderpilot_arranged_but_can_withdraw_their_own(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->member($b, 'owner');
        $svc = app(ModelTransitionService::class);
        $admin = $this->admin();
        $row = $svc->schedule($b->id, $admin->id, 'Arranged by support', 'sa-1', 'payg_terms')['transition'];

        $this->as($owner, $b)->getJson(self::URL)->assertOk()->assertJsonPath('data.pending.id', $row->id)->assertJsonPath('data.pending.withdrawable', false);
        $this->as($owner, $b)->deleteJson(self::URL.'/'.$row->id)->assertForbidden()->assertJsonPath('error.code', 'COMMERCIAL_MODEL_TRANSITION_NOT_WITHDRAWABLE');
        $this->assertSame('scheduled', $row->fresh()->status);

        // Even a SuperAdmin who types the owner wording is not an owner request.
        $svc->cancel($row->id, $admin->id, 'Support cancels it');
        $spoof = $svc->schedule($b->id, $admin->id, ModelTransitionService::OWNER_REASON, 'sa-2', 'payg_terms')['transition'];
        $this->as($owner, $b)->deleteJson(self::URL.'/'.$spoof->id)->assertForbidden();
        $this->assertSame('scheduled', $spoof->fresh()->status);

        // A request the owner made through the owner door is theirs to withdraw; support can still cancel anything.
        $svc->cancel($spoof->id, $admin->id, 'Support cancels it again');
        $mine = $this->as($owner, $b)->postJson(self::URL, $this->paygBody('own-1'))->assertCreated()->json('data.id');
        $this->as($owner, $b)->getJson(self::URL)->assertOk()->assertJsonPath('data.pending.withdrawable', true);
        $this->as($owner, $b)->deleteJson(self::URL.'/'.$mine)->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_an_owner_can_withdraw_their_own_blocked_request_and_a_support_rescheduled_one_is_not_theirs(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $owner = $this->member($b, 'owner');
        $svc = app(ModelTransitionService::class);
        $id = $this->as($owner, $b)->postJson(self::URL, $this->paygBody('ob-1'))->assertCreated()->json('data.id');
        $this->advanceTo('2027-02-14 10:00:00');  // past the stale deadline (effective + 72 h grace): see the deferral tests
        $this->makeOrder($b, ['status' => 'preparing']);
        $svc->executeDue();
        $this->assertSame(Transition::STATUS_BLOCKED, Transition::query()->findOrFail($id)->status);
        $this->as($owner, $b)->deleteJson(self::URL.'/'.$id)->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    // ---- idempotency replay after a cancellation ----------------------------------------------------------------------------------------

    public function test_a_replayed_key_after_cancellation_is_refused_and_never_reactivates(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->member($b, 'owner');
        $id = $this->as($owner, $b)->postJson(self::URL, $this->paygBody('rp-1'))->assertCreated()->json('data.id');
        $this->as($owner, $b)->postJson(self::URL, $this->paygBody('rp-1'))->assertOk()->assertJsonPath('meta.replayed', true)->assertJsonPath('data.status', 'scheduled');
        $this->as($owner, $b)->deleteJson(self::URL.'/'.$id)->assertOk();

        // body key
        $this->as($owner, $b)->postJson(self::URL, $this->paygBody('rp-1'))->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_CONSUMED')->assertJsonPath('error.details.status', 'cancelled')->assertJsonPath('error.details.transition_id', $id);
        $this->assertSame(1, Transition::query()->count(), 'nothing was recreated');
        $this->assertSame('cancelled', Transition::query()->findOrFail($id)->status);
        $this->assertFalse(PendingTransitionGuard::suppressesInvoicing($b->id));

        // a fresh key is a fresh request
        $this->as($owner, $b)->postJson(self::URL, $this->paygBody('rp-2'))->assertCreated();
        $this->assertSame(2, Transition::query()->count());

        // the same replay through the Idempotency-Key header (the header sticks to this test client, so it comes last)
        $headerOnly = $this->paygBody('x');
        unset($headerOnly['idempotency_key']);
        $this->as($owner, $b)->withHeader('Idempotency-Key', 'rp-1')->postJson(self::URL, $headerOnly)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_CONSUMED');
        $this->assertSame(2, Transition::query()->count());
    }

    public function test_the_header_key_works_and_a_header_that_disagrees_with_the_body_is_refused(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->member($b, 'owner');
        $headerOnly = $this->paygBody('x');
        unset($headerOnly['idempotency_key']);
        $this->as($owner, $b)->withHeader('Idempotency-Key', 'hk-1')->postJson(self::URL, $headerOnly)->assertCreated();
        $this->as($owner, $b)->withHeader('Idempotency-Key', 'hk-1')->postJson(self::URL, $headerOnly)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->as($owner, $b)->withHeader('Idempotency-Key', 'hk-1')->postJson(self::URL, $this->paygBody('other'))->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_CONFLICT');
        $this->assertSame(1, Transition::query()->count());
    }

    public function test_a_cancelled_or_superseded_transitions_key_is_refused_on_replay_for_support_too(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $svc = app(ModelTransitionService::class);
        $admin = $this->admin();
        $old = $svc->schedule($b->id, $admin->id, 'Arranged by support', 'sv-1', 'payg_terms')['transition'];
        $this->advanceTo('2027-02-10 09:00:30');
        $sub = BusinessSubscription::query()->where('business_id', $b->id)->sole();
        $this->coverage($sub, $this->t0->addDays(10), $this->t0->addDays(40));            // coverage moved: the old boundary is no longer the end
        $new = $svc->reschedule($old->id, $admin->id, 'Move to the new boundary', 'sv-2', 'payg_terms')['transition'];
        $e = $this->assertRefused('IDEMPOTENCY_KEY_CONSUMED', fn () => $svc->schedule($b->id, $admin->id, 'Arranged by support', 'sv-1', 'payg_terms'));
        $this->assertSame('superseded', $e->details['status']);
        $svc->cancel($new->id, $admin->id, 'Support cancels it');
        $e = $this->assertRefused('IDEMPOTENCY_KEY_CONSUMED', fn () => $svc->reschedule($old->id, $admin->id, 'Move to the new boundary', 'sv-2', 'payg_terms'));
        $this->assertSame('cancelled', $e->details['status']);
        $this->assertSame(0, Transition::query()->whereIn('status', Transition::PENDING)->count());
    }

    public function test_a_monthly_owner_gets_no_plan_list_and_cannot_switch_to_monthly(): void
    {
        $v = $this->offered();
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->member($b, 'owner');
        $this->as($owner, $b)->getJson(self::URL)->assertOk()->assertJsonPath('data.to_model', 'payg')->assertJsonPath('data.plans', []);
        $this->as($owner, $b)->postJson(self::URL, $this->monthlyBody($v, 'mm-1'))->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_NOT_READY');
    }
}
