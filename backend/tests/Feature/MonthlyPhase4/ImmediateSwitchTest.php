<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\MonthlyEnrollmentService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionState;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Domain\CommercialBilling\Transitions\TransitionException;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\Subscription;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Immediate PAYG <-> monthly switches (spec §5.1, MT-1, MT-3, MT-7, MT-8, MT-9, A-2). */
class ImmediateSwitchTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    private ModelTransitionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze();
        $this->enable();
        $this->service = app(ModelTransitionService::class);
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function refused(string $code, callable $fn): TransitionException
    {
        try {
            $fn();
        } catch (TransitionException $e) {
            $this->assertSame($code, $e->errorCode);

            return $e;
        }
        $this->fail("expected {$code}");
    }

    public function test_payg_to_monthly_after_trial_writes_history_subscription_and_audit_in_one_step(): void
    {
        $business = $this->paygBusiness();
        $version = $this->publishedVersion();
        $admin = $this->admin();

        $result = $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'Owner asked for the monthly plan', 'key-1', $version->id);

        $this->assertFalse($result['replayed']);
        $row = $result['transition'];
        $this->assertSame(Transition::STATUS_EXECUTED, $row->status);
        $this->assertSame('payg', $row->from_model);
        $this->assertSame('monthly_subscription', app(BillingModeService::class)->modelFor($business->id));

        $history = BusinessCommercialModel::query()->where('business_id', $business->id)->sole();
        $this->assertSame(1, $history->sequence);
        $this->assertSame($this->t0->toDateTimeString(), $history->effective_from->utc()->toDateTimeString(), 'MT-3: the real execution time, never back-dated');
        $this->assertSame('payg', $history->previous_model);
        $this->assertSame($row->id, $history->source_transition_id);
        $this->assertTrue($history->grace_granted);
        $this->assertSame($history->id, $row->executed_history_id);
        $this->assertNotEmpty($history->readiness_snapshot);

        $subscription = BusinessSubscription::query()->where('business_id', $business->id)->sole();
        $this->assertSame('current', $subscription->current_guard);
        $this->assertTrue($subscription->grace_allowed);
        $this->assertSame(0, Subscription::query()->where('business_id', $business->id)->count(), 'no legacy zero-amount compatibility subscription');
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'billing_model.switched')->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'billing_model.monthly_enrolled')->count());
        $this->assertSame('none', $row->result['money_movement']);
    }

    public function test_after_trial_expiry_the_first_invoice_is_due_immediately_and_grace_starts_at_the_switch(): void
    {
        $business = $this->paygBusiness();
        $this->service->switchNow($business->id, 'monthly_subscription', $this->admin()->id, 'Move to monthly now', 'k', $this->publishedVersion()->id);
        $subscription = BusinessSubscription::query()->where('business_id', $business->id)->sole();

        // QA-BILL-13: the switch itself issued the first invoice; the scheduled issuer finds nothing more to issue.
        $this->assertNull(app(SubscriptionInvoiceService::class)->issueDue($subscription->id, $this->t0));
        $invoice = \App\Models\SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame('initial', $invoice->kind);
        $this->assertSame($this->t0->toDateTimeString(), $invoice->due_at->utc()->toDateTimeString(), 'MT-7: due immediately');
        $reader = app(SubscriptionStatusReader::class);
        $this->assertSame(SubscriptionState::GRACE, $reader->statusOf($subscription, $this->t0->addHours(1))->state, 'A-2: grace starts at the switch');
        $this->assertSame(SubscriptionState::EXPIRED, $reader->statusOf($subscription, $this->t0->addHours(73))->state);
    }

    public function test_during_the_trial_the_trial_continues_unchanged_and_the_first_invoice_is_due_at_trial_end(): void
    {
        $trialEnds = $this->t0->addDays(5);
        $business = $this->paygBusiness($trialEnds);
        $this->service->switchNow($business->id, 'monthly_subscription', $this->admin()->id, 'Switch during the trial', 'k', $this->publishedVersion()->id);
        $subscription = BusinessSubscription::query()->where('business_id', $business->id)->sole();

        $this->assertSame($trialEnds->toDateTimeString(), $subscription->trial_ends_at->utc()->toDateTimeString());
        $this->assertSame($trialEnds->toDateTimeString(), $business->fresh()->trial_ends_at->utc()->toDateTimeString(), 'the trial dates are never rewritten');
        $this->assertSame(SubscriptionState::TRIALING, app(SubscriptionStatusReader::class)->statusOf($subscription)->state);
    }

    public function test_the_same_idempotency_key_replays_and_another_request_with_that_key_is_refused(): void
    {
        $business = $this->paygBusiness();
        $version = $this->publishedVersion();
        $admin = $this->admin();
        $first = $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'Owner asked for monthly', 'same-key', $version->id);
        $again = $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'Owner asked for monthly', 'same-key', $version->id);

        $this->assertTrue($again['replayed']);
        $this->assertSame($first['transition']->id, $again['transition']->id);
        $this->assertSame(1, BusinessCommercialModel::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, BusinessSubscription::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, Transition::query()->where('business_id', $business->id)->count());
        $this->refused('IDEMPOTENCY_KEY_REUSED', fn () => $this->service->switchNow($business->id, 'payg', $admin->id, 'A different request', 'same-key', null, 'payg_terms'));
    }

    public function test_reason_key_target_inputs_actor_and_rollout_control_are_enforced_and_nothing_changes(): void
    {
        $business = $this->paygBusiness();
        $version = $this->publishedVersion();
        $admin = $this->admin();
        $this->refused('REASON_REQUIRED', fn () => $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, '  ', 'k', $version->id));
        $this->refused('IDEMPOTENCY_KEY_REQUIRED', fn () => $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'A proper reason', '', $version->id));
        $this->refused('PLAN_VERSION_REQUIRED', fn () => $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'A proper reason', 'k', null));
        $this->refused('COMMERCIAL_MODEL_FORBIDDEN', fn () => $this->service->switchNow($business->id, 'monthly_subscription', \App\Models\User::factory()->create()->id, 'A proper reason', 'k', $version->id));
        $this->enable(false);
        $this->refused('COMMERCIAL_MODEL_TRANSITIONS_DISABLED', fn () => $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'A proper reason', 'k', $version->id));
        $this->assertSame(0, BusinessCommercialModel::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessSubscription::query()->count());
    }

    public function test_a_blocked_switch_lists_every_blocker_and_changes_nothing(): void
    {
        $business = $this->paygBusiness();
        $this->makeOrder($business, ['status' => 'preparing']);
        $e = $this->refused('COMMERCIAL_MODEL_NOT_READY', fn () => $this->service->switchNow($business->id, 'monthly_subscription', $this->admin()->id, 'A proper reason', 'k', $this->publishedVersion()->id));

        $this->assertContains('IN_PROGRESS_ORDERS', array_column($e->details['blockers'], 'code'));
        $this->assertSame(0, BusinessCommercialModel::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, Transition::query()->count());
    }

    public function test_legacy_weekly_to_monthly_is_unsupported(): void
    {
        $business = $this->makeBusiness();                       // no history, no prepaid row: legacy weekly
        $e = $this->refused('COMMERCIAL_MODEL_NOT_READY', fn () => $this->service->switchNow($business->id, 'monthly_subscription', $this->admin()->id, 'A proper reason', 'k', $this->publishedVersion()->id));
        $this->assertContains('COMMERCIAL_MODEL_UNSUPPORTED_SOURCE', array_column($e->details['blockers'], 'code'));
        $this->assertSame(0, BusinessCommercialModel::query()->count());
    }

    public function test_monthly_to_payg_now_closes_the_subscription_keeps_paid_data_and_starts_payg_pricing(): void
    {
        [$business, $subscription] = $this->monthlyWithPeriod();
        $result = $this->service->switchNow($business->id, 'payg', $this->admin()->id, 'Restaurant wants PAYG', 'k', null, BillingModeService::PRICING_PAYG_TERMS);

        $this->assertSame('payg', app(BillingModeService::class)->modelFor($business->id));
        $latest = BusinessCommercialModel::query()->where('business_id', $business->id)->orderByDesc('sequence')->first();
        $this->assertSame('payg', $latest->model);
        $this->assertSame('monthly_subscription', $latest->previous_model);
        $this->assertSame(2, $latest->sequence);
        $closed = $subscription->fresh();
        $this->assertNull($closed->current_guard);
        $this->assertNotNull($closed->cancelled_at);
        $this->assertSame(1, $closed->periods()->count(), 'paid periods are kept');
        $this->assertSame('none', $result['transition']->result['money_movement']);
        $this->assertSame('untouched', $result['transition']->result['wallet']);
        $this->assertNotEmpty($result['transition']->result['pricing_version_id']);
    }

    public function test_switching_back_and_forth_never_regrants_trial_or_grace(): void
    {
        $business = $this->paygBusiness();
        $admin = $this->admin();
        $version = $this->publishedVersion();
        $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'First switch to monthly', 'k1', $version->id);
        $first = BusinessSubscription::query()->where('business_id', $business->id)->sole();
        $this->assertTrue($first->grace_allowed);

        $this->advanceTo('2027-02-10 09:00:05');
        $this->voidOpenInvoices($business->id);
        $this->service->switchNow($business->id, 'payg', $admin->id, 'Back to PAYG after a try', 'k2', null, BillingModeService::PRICING_PAYG_TERMS);
        $this->advanceTo('2027-02-10 09:00:10');
        $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'Again to monthly', 'k3', $version->id);

        $second = BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', 'current')->sole();
        $this->assertNotSame($first->id, $second->id);
        $this->assertFalse($second->grace_allowed, 'A-2: grace is granted at most once per restaurant');
        $this->assertTrue($second->trial_ends_at === null || $second->trial_ends_at->lessThanOrEqualTo($this->t0), 'the elapsed trial is not renewed');
        $this->assertFalse(BusinessCommercialModel::query()->where('business_id', $business->id)->orderByDesc('sequence')->first()->grace_granted);
        $this->assertSame(SubscriptionState::EXPIRED, app(SubscriptionStatusReader::class)->statusOf($second, $this->t0->addMinute())->state, 'no free access after the third switch');
        $this->assertSame(3, BusinessCommercialModel::query()->where('business_id', $business->id)->count());
    }

    public function test_two_switches_in_the_same_second_are_refused_not_backdated(): void
    {
        $business = $this->paygBusiness();
        $admin = $this->admin();
        $this->service->switchNow($business->id, 'monthly_subscription', $admin->id, 'First switch to monthly', 'k1', $this->publishedVersion()->id);
        $this->voidOpenInvoices($business->id);
        $this->refused('COMMERCIAL_MODEL_CHANGED_THIS_SECOND', fn () => $this->service->switchNow($business->id, 'payg', $admin->id, 'Immediately back again', 'k2', null, BillingModeService::PRICING_PAYG_TERMS));
        $this->assertSame('monthly_subscription', app(BillingModeService::class)->modelFor($business->id), 'the refused switch was rolled back completely');
    }

    public function test_orders_pins_wallet_and_payments_are_preserved_by_a_switch(): void
    {
        $business = $this->paygBusiness();
        $order = $this->makeOrder($business, ['status' => 'completed', 'completed_at' => $this->t0->subDay()]);
        $this->entry($business, $order, 'charged', null);
        $pin = $order->fresh()->commercial_model;
        $this->assertSame('payg', $pin);
        $wallet = \App\Models\BusinessWallet::withoutGlobalScopes()->create(['business_id' => $business->id, 'currency' => 'PKR', 'balance_minor' => 123400, 'reserved_minor' => 0]);

        $this->service->switchNow($business->id, 'monthly_subscription', $this->admin()->id, 'Switch with data to keep', 'k', $this->publishedVersion()->id);

        $this->assertSame('payg', $order->fresh()->commercial_model, 'MT-9: the order keeps its pin');
        $this->assertSame(123400, (int) $wallet->fresh()->balance_minor, 'MT-8: the wallet is untouched');
        $this->assertSame(1, \App\Models\OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, \App\Models\WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'nothing is debited or refunded');
    }

    public function test_enrollment_service_contract_for_onboarding_and_refusals(): void
    {
        $service = app(MonthlyEnrollmentService::class);
        $version = $this->publishedVersion();
        $admin = $this->admin();

        $new = $this->makeBusiness();                                                  // brand new: legacy by absence, no billing history
        $subscription = $service->enroll($new, $version, $admin->id, 'Approved onto monthly', MonthlyEnrollmentService::SOURCE_ONBOARDING);
        $this->assertSame('monthly_subscription', app(BillingModeService::class)->modelFor($new->id));
        $this->assertTrue($subscription->grace_allowed);
        $this->assertSame('onboarding', BusinessCommercialModel::query()->where('business_id', $new->id)->sole()->source);
        $this->assertSame(0, Subscription::query()->where('business_id', $new->id)->count());
        $this->refused('COMMERCIAL_MODEL_ALREADY_MONTHLY', fn () => $service->enroll($new, $version, $admin->id, 'Twice', MonthlyEnrollmentService::SOURCE_ONBOARDING));

        $legacy = $this->makeBusiness();
        $this->refused('COMMERCIAL_MODEL_UNSUPPORTED_SOURCE', fn () => $service->enroll($legacy, $version, $admin->id, 'Not onboarding', 'transition'));

        $draft = SubscriptionPlanVersion::query()->whereKey($version->id)->first();
        $payg = $this->paygBusiness();
        $draft->forceFill(['status' => 'superseded'])->save();
        try {
            $service->enroll($payg, $draft, $admin->id, 'Unpublished version', 'transition');
            $this->fail('expected refusal');
        } catch (\App\Domain\CommercialBilling\Subscriptions\SubscriptionException $e) {
            $this->assertSame('PLAN_VERSION_NOT_PUBLISHED', $e->errorCode);
        }
        $this->assertSame('payg', app(BillingModeService::class)->modelFor($payg->id), 'a refused enrollment wrote no history');
    }
}
