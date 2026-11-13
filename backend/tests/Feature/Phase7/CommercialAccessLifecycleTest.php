<?php

namespace Tests\Feature\Phase7;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Access\CommercialAccessDecision;
use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Access\CommercialAccessPolicySettings;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\BusinessCommercialAccessState;
use App\Models\BusinessCommercialAccessTransition;
use App\Models\BusinessMember;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialFinanceIncident;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use App\Services\ConversationService;
use App\Support\TableToken;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Phase 7 (contract §11, §11a, W-5d; plan §4.2, §8, T13–T16): the commercial access lifecycle of a PAYG restaurant after its
 * trial — healthy / grace / paused — its default-off activation, the configurable storefront policy, recovery by verified
 * funding, the precedence of manual suspension, and negative-wallet finance incidents. Grace is NEVER an input to a WhatsApp
 * AI order: the exact commission hold decides.
 *
 * The 72-hour grace length used here is a TEST VALUE taken from the plan's proposal (contract §15.3); it is not approved.
 */
class CommercialAccessLifecycleTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use RefreshDatabase;

    private const PASSWORD = 'Password123!';

    private const TEST_GRACE_HOURS = 72;

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->configureWalletReceivingAccounts();
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true,
            'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- activation ------------------------------------------------------------------------------------------------

    public function test_the_lifecycle_is_off_by_default_records_nothing_and_changes_nothing(): void
    {
        $this->assertSame('off', config('commercial_billing.access_lifecycle.mode'));
        $this->assertNull(config('commercial_billing.access_lifecycle.grace_hours'), 'no grace length is approved, so none is configured');
        [, $business] = $this->restaurant(trialEndsAt: now()->subDays(10));

        $this->assertNull($this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL));
        $decision = $this->lifecycle()->decide($business);
        $this->assertSame([CommercialAccessDecision::STATE_NOT_APPLICABLE, CommercialAccessDecision::REASON_LIFECYCLE_OFF], [$decision->state, $decision->reasonCode]);
        $this->fund($business, 50_000);
        $this->wallet()->reverseTopUpCredit($business->id, WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->firstOrFail(), 'bank recall', (string) $this->admin->id);

        Artisan::call('commercial:reconcile-access-lifecycle');
        $this->assertStringContainsString('off', Artisan::output());
        $this->assertSame([0, 0, 0], [BusinessCommercialAccessState::count(), BusinessCommercialAccessTransition::count(), CommercialFinanceIncident::count()]);
        // Behaviour is exactly that of Phase 6: the expired, unfunded storefront stays open.
        $this->webOrder($business)->assertCreated();
        $this->qrOrder($business)->assertCreated();
        $this->getJson("/api/v1/storefront/{$business->slug}/menu")->assertOk()
            ->assertJsonPath('data.restaurant.onlineOrdering', ['tableQr' => true, 'web' => true, 'pausedMessage' => null]);
    }

    public function test_enforce_without_a_configured_grace_length_never_pauses(): void
    {
        config(['commercial_billing.access_lifecycle.mode' => 'enforce']);
        [, $business] = $this->restaurant(trialEndsAt: now()->subDays(10));

        $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        Carbon::setTestNow(now()->addDays(30));
        $decision = $this->lifecycle()->decide($business);

        $this->assertSame(CommercialAccessDecision::STATE_GRACE, $decision->state);
        $this->assertNull($decision->graceEndsAt, 'no length, no end');
        $this->assertFalse($decision->enforcing);
        $this->assertSame(['mode' => 'enforce', 'grace_hours' => null, 'policy_configured' => false, 'enforcing' => false], array_intersect_key($this->lifecycle()->settings()->toArray(), array_flip(['mode', 'grace_hours', 'policy_configured', 'enforcing'])));
        $this->webOrder($business)->assertCreated();
    }

    public function test_invalid_policy_values_never_restrict_anyone(): void
    {
        $settings = new CommercialAccessPolicySettings;
        foreach (['abc', '0', '721', '-5', '7.5', true, ''] as $bad) {
            config(['commercial_billing.access_lifecycle.grace_hours' => $bad]);
            $this->assertNull($settings->graceHours(), var_export($bad, true));
        }
        config(['commercial_billing.access_lifecycle.grace_hours' => '72']);
        $this->assertSame(72, $settings->graceHours());
        foreach (['', 'ENFORCED', 'on', 'true'] as $mode) {
            config(['commercial_billing.access_lifecycle.mode' => $mode]);
            $this->assertSame('off', $settings->mode(), $mode);
        }
        config(['commercial_billing.access_lifecycle.mode' => ' Enforce ']);
        $this->assertTrue($settings->enforcing());
        config(['commercial_billing.access_lifecycle.storefront.paused.web' => 'closd']);
        $this->assertTrue($settings->channelOpen('paused', 'web'), 'a typo opens, it never closes');
    }

    // ---- T13 / T14: AI orders are decided by the exact hold, never by grace -------------------------------------------

    public function test_an_expired_unfunded_trial_refuses_new_paid_ai_orders_immediately_while_qr_and_web_stay_in_grace(): void
    {
        $this->enforce();
        $end = now()->subSecond();
        [, $business] = $this->restaurant(trialEndsAt: $end);

        // No job has run: the trial ended one second ago.
        $this->assertSame(0, BusinessCommercialAccessTransition::count());
        $this->assertFalse($business->fresh()->isAiEnabled(), 'the bot is off at once');
        $this->assertAiOrderRefused($business, 2000);
        $this->assertSame(CommercialAccessDecision::STATE_GRACE, $this->lifecycle()->decide($business)->state);
        $this->webOrder($business)->assertCreated();
        $this->qrOrder($business)->assertCreated();
    }

    public function test_ai_admission_ignores_the_lifecycle_state_and_follows_the_exact_hold(): void
    {
        $this->enforce();
        [, $business] = $this->restaurant(trialEndsAt: now()->subDays(5));
        $this->fund($business, 3_000); // PKR 30: above the 1-paisa admission floor, below a PKR 100 commission
        $this->assertSame(CommercialAccessDecision::STATE_HEALTHY, $this->lifecycle()->decide($business)->state);

        $this->assertAiOrderRefused($business, 2000);   // 5% of PKR 2,000 = PKR 100 > PKR 30: refused alone
        $this->assertSame(3_000, $this->wallet()->summary($business->id)['available_minor'], 'nothing held');
        $created = $this->aiOrder($business, 500);      // PKR 25 ≤ PKR 30: admitted with its exact hold
        $this->assertSame(2_500, (int) WalletReservation::withoutGlobalScopes()->where('source_id', $this->orderFrom($created)->id)->value('amount_minor'));

        // A stale state row can neither admit nor refuse an AI order: forcing "healthy" on an empty wallet admits nothing,
        // forcing "paused" on a funded wallet refuses nothing.
        [, $empty] = $this->restaurant(trialEndsAt: now()->subDays(5));
        $this->forceState($empty, BusinessCommercialAccessState::HEALTHY);
        $this->assertAiOrderRefused($empty, 500);
        [, $funded] = $this->restaurant(trialEndsAt: now()->subDays(5));
        $this->fund($funded, 50_000);
        $this->forceState($funded, BusinessCommercialAccessState::PAUSED);
        $this->aiOrder($funded, 500);
        $this->assertTrue($funded->fresh()->isAiEnabled());
    }

    public function test_the_queue_worker_makes_no_model_call_for_an_unfunded_restaurant_in_grace(): void
    {
        $this->enforce();
        [, $business] = $this->restaurant(trialEndsAt: now()->subHour());
        $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        $this->assertSame(CommercialAccessDecision::STATE_GRACE, $this->lifecycle()->decide($business)->state);

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Grace', 'phone' => '+923009998877']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp', 'metadata' => ['is_test' => true]]);
        $llm = new ScriptedLlm([ScriptedLlm::text('Bot answer.')]);
        $this->app->instance(AiLlmClient::class, $llm);
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->never())->method('respond');
        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation, 'One biryani please');
        (new ProcessConversationMessage($conversation->id, $inbound->id))->handle($engine);

        $this->assertSame([], $llm->requests, 'grace never turns a paid AI conversation on');
        $this->assertDatabaseHas('messages', ['id' => $inbound->id]); // the inbound message is still kept for the inbox
    }

    // ---- T15: grace elapses -------------------------------------------------------------------------------------------

    public function test_t15_grace_ends_at_the_exact_second_then_new_qr_and_web_orders_pause_with_a_friendly_message(): void
    {
        $this->enforce();
        [$owner, $business] = $this->restaurant(trialEndsAt: now()->subMinute());
        $this->fund($business, 50_000);
        $existing = $this->orderFrom($this->aiOrder($business, 1000)); // an accepted order from when funds were there
        $this->wallet()->reverseTopUpCredit($business->id, WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->firstOrFail(), 'bank recall', (string) $this->admin->id);

        $graceStart = now()->toImmutable();
        $transition = BusinessCommercialAccessTransition::query()->where('business_id', $business->id)->sole();
        $this->assertSame(['healthy', 'grace', 'INSUFFICIENT_FUNDS', CommercialAccessLifecycle::TRIGGER_WALLET], [$transition->from_state, $transition->to_state, $transition->reason_code, $transition->trigger]);
        $this->assertEquals($graceStart->addHours(72), $transition->grace_ends_at);

        Carbon::setTestNow($graceStart->addHours(72)->subSecond());
        $this->webOrder($business)->assertCreated();
        $this->qrOrder($business)->assertCreated();

        Carbon::setTestNow($graceStart->addHours(72)); // no job has run yet: the pause is already in force
        foreach ([$this->webOrder($business), $this->qrOrder($business)] as $refused) {
            $refused->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED')
                ->assertJsonPath('error.message', 'This restaurant is not taking online orders right now. Please contact the restaurant directly.')
                ->assertJsonPath('error.details.restaurant_name', $business->name);
            $this->assertStringNotContainsStringIgnoringCase('wallet', (string) $refused->getContent());
        }
        $this->getJson("/api/v1/storefront/{$business->slug}/menu")->assertOk()
            ->assertJsonPath('data.restaurant.onlineOrdering.tableQr', false)->assertJsonPath('data.restaurant.onlineOrdering.web', false)
            ->assertJsonPath('data.restaurant.onlineOrdering.pausedMessage', 'This restaurant is not taking online orders right now. Please contact the restaurant directly.');

        // The job records the pause exactly once.
        Artisan::call('commercial:reconcile-access-lifecycle');
        Artisan::call('commercial:reconcile-access-lifecycle');
        $paused = BusinessCommercialAccessTransition::query()->where('business_id', $business->id)->where('sequence', 2)->sole();
        $this->assertSame(['grace', 'paused', 'GRACE_ELAPSED', CommercialAccessLifecycle::TRIGGER_SCHEDULE], [$paused->from_state, $paused->to_state, $paused->reason_code, $paused->trigger]);
        $this->assertSame(2, BusinessCommercialAccessTransition::query()->where('business_id', $business->id)->count());

        // Accepted orders are safe: the existing AI order is fulfilled from the dashboard and its hold settles.
        $this->complete($existing);
        $this->assertSame('completed', $existing->fresh()->status);
        $this->as($owner, $business)->getJson('/api/v1/restaurant/orders')->assertOk();
        $tracked = RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->where('source', 'web')->firstOrFail();
        $this->getJson("/api/v1/storefront/orders/{$tracked->id}/status")->assertStatus(404); // tracking needs its token, unchanged route
    }

    public function test_the_storefront_policy_is_configurable_per_state_and_channel(): void
    {
        $this->enforce([
            'commercial_billing.access_lifecycle.storefront.grace.web' => 'closed',
            'commercial_billing.access_lifecycle.storefront.paused.table_qr' => 'open',
        ]);
        [, $business] = $this->restaurant(trialEndsAt: now()->subMinute());
        $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);

        $this->webOrder($business)->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED');
        $this->qrOrder($business)->assertCreated();

        Carbon::setTestNow(now()->addHours(72));
        $this->assertSame(CommercialAccessDecision::STATE_PAUSED, $this->lifecycle()->decide($business)->state);
        $this->webOrder($business)->assertStatus(403);
        $this->qrOrder($business, '2')->assertCreated(); // a product decision may keep dine-in QR open while paused
    }

    // ---- recovery -----------------------------------------------------------------------------------------------------

    public function test_a_verified_top_up_restores_access_without_restarting_the_trial_or_touching_past_charges(): void
    {
        $this->enforce();
        [$owner, $business] = $this->restaurant(trialEndsAt: now()->subDays(3));
        $this->fund($business, 20_000);
        $charged = $this->orderFrom($this->aiOrder($business, 4000)); // PKR 200 commission
        $this->complete($charged);
        $this->assertSame(0, $this->wallet()->summary($business->id)['available_minor']);
        Carbon::setTestNow(now()->addHours(80));
        $this->webOrder($business)->assertStatus(403);
        $trial = [$business->fresh()->trial_started_at?->toIso8601String(), $business->fresh()->trial_ends_at->toIso8601String()];
        $ledger = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('id')->get()->map->only(['id', 'type', 'amount_minor', 'balance_after_minor'])->all();

        // A pending claim is not money: still paused.
        $topUp = $this->submitTopUp($owner, $business, 100_000, 'JC-RECOVER-1');
        $this->webOrder($business)->assertStatus(403);
        $this->assertFalse($business->fresh()->isAiEnabled());

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/commercial-billing/wallet-topups/{$topUp}/verify")->assertOk();

        $recovery = BusinessCommercialAccessTransition::query()->where('business_id', $business->id)->orderByDesc('sequence')->first();
        $credit = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('source_id', $topUp)->sole();
        $this->assertSame(['healthy', 'FUNDED', CommercialAccessLifecycle::TRIGGER_WALLET, (string) $credit->id], [$recovery->to_state, $recovery->reason_code, $recovery->trigger, (string) $recovery->wallet_transaction_id]);
        $this->webOrder($business)->assertCreated();
        $this->qrOrder($business)->assertCreated();
        $this->assertTrue($business->fresh()->isAiEnabled());
        $this->aiOrder($business, 1000);
        $this->assertSame($trial, [$business->fresh()->trial_started_at?->toIso8601String(), $business->fresh()->trial_ends_at->toIso8601String()], 'the trial is never restarted');
        $after = WalletTransaction::withoutGlobalScopes()->whereIn('id', array_column($ledger, 'id'))->orderBy('id')->get()->map->only(['id', 'type', 'amount_minor', 'balance_after_minor'])->all();
        $this->assertSame($ledger, $after, 'no historical wallet row changed');
        $this->assertTrue($this->wallet()->verifyIntegrity($business->id)['ok']);
    }

    public function test_funds_that_come_and_go_never_reset_the_grace_clock_only_a_new_verified_top_up_does(): void
    {
        $this->enforce();
        [, $business] = $this->restaurant(trialEndsAt: now()->subDays(2));
        $this->fund($business, 10_000);
        $start = now()->toImmutable();

        // A hold takes every available paisa: grace starts. Its release brings the same money back: healthy.
        $this->wallet()->reserve($business->id, 10_000, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'hold-1');
        $this->assertSame(BusinessCommercialAccessState::GRACE, $this->state($business)->state);
        $this->assertEquals($start, $this->state($business)->grace_started_at);
        $holdId = WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->sole()->source_id;
        Carbon::setTestNow($start->addHours(50));
        $this->wallet()->release($business->id, WalletService::SOURCE_ORDER, $holdId, 'release-1');
        $this->assertSame(BusinessCommercialAccessState::HEALTHY, $this->state($business)->state);

        // Short again 10 hours later, with no new money: the SAME clock continues (22 hours left, not 72).
        Carbon::setTestNow($start->addHours(60));
        $this->wallet()->reserve($business->id, 10_000, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'hold-2');
        $this->assertSame([BusinessCommercialAccessState::GRACE, $start->getTimestamp()], [$this->state($business)->state, $this->state($business)->grace_started_at->getTimestamp()]);
        $this->assertEquals($start->addHours(72), $this->lifecycle()->decide($business->fresh())->graceEndsAt);

        // Healthy again, then short after the original grace has ended: paused at once.
        $hold2 = WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->where('status', 'active')->sole()->source_id;
        $this->wallet()->release($business->id, WalletService::SOURCE_ORDER, $hold2, 'release-2');
        Carbon::setTestNow($start->addHours(80));
        $this->wallet()->reserve($business->id, 10_000, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'hold-3');
        $this->assertSame([BusinessCommercialAccessState::PAUSED, 'GRACE_ALREADY_USED'], [$this->state($business)->state, $this->state($business)->reason_code]);
        $this->webOrder($business)->assertStatus(403);

        // New verified money gives a fresh grace the next time funds run short.
        $this->fund($business, 5_000);
        $this->assertSame(BusinessCommercialAccessState::HEALTHY, $this->state($business)->state);
        Carbon::setTestNow($start->addHours(81));
        $this->wallet()->reserve($business->id, 5_000, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'hold-4');
        $this->assertSame([BusinessCommercialAccessState::GRACE, $start->addHours(81)->getTimestamp()], [$this->state($business)->state, $this->state($business)->grace_started_at->getTimestamp()]);
        $this->webOrder($business)->assertCreated();
        $this->assertSame(range(1, 7), BusinessCommercialAccessTransition::query()->where('business_id', $business->id)->orderBy('sequence')->pluck('sequence')->all(), 'contiguous history');
    }

    public function test_an_episode_that_started_while_observing_gets_a_full_grace_when_enforcement_starts(): void
    {
        config(['commercial_billing.access_lifecycle.mode' => 'observe', 'commercial_billing.access_lifecycle.grace_hours' => self::TEST_GRACE_HOURS]);
        [, $business] = $this->restaurant(trialEndsAt: now()->subDays(10));
        $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        Carbon::setTestNow(now()->addHours(100));
        $observed = $this->lifecycle()->decide($business);
        $this->assertSame([CommercialAccessDecision::STATE_PAUSED, false], [$observed->state, $observed->enforcing], 'observe: recorded, not enforced');
        $this->webOrder($business)->assertCreated();

        config(['commercial_billing.access_lifecycle.mode' => 'enforce']);
        $enforced = $this->lifecycle()->decide($business);
        $this->assertSame(CommercialAccessDecision::STATE_GRACE, $enforced->state);
        $this->assertEquals(now()->toImmutable()->addHours(72), $enforced->graceEndsAt);
        $this->webOrder($business)->assertCreated();
        $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        $this->assertSame('enforce', $this->state($business)->grace_mode);
    }

    // ---- T16: precedence ----------------------------------------------------------------------------------------------

    public function test_manual_suspension_wins_over_funding_and_the_lifecycle_never_lifts_it(): void
    {
        $this->enforce();
        [$owner, $business] = $this->restaurant(trialEndsAt: now()->subDays(10));
        $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        Carbon::setTestNow(now()->addHours(80));
        $this->assertSame(CommercialAccessDecision::STATE_PAUSED, $this->lifecycle()->decide($business)->state);
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/toggle-status", ['reason' => 'Fraud review'])->assertOk()->assertJsonPath('data.is_active', false);

        $topUp = $this->pendingTopUp($business, 500_000);
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/commercial-billing/wallet-topups/{$topUp}/verify")->assertOk();

        $this->assertSame(BusinessCommercialAccessState::HEALTHY, $this->state($business)->state, 'the money is real, so the commercial dimension is healthy');
        $this->assertFalse((bool) $business->fresh()->is_active, 'the lifecycle never writes is_active');
        $this->getJson("/api/v1/storefront/{$business->slug}/menu")->assertNotFound();
        $this->webOrder($business)->assertNotFound();
        $this->qrOrder($business)->assertNotFound();
        $this->postJson('/api/v1/auth/login', ['email' => $owner->email, 'password' => self::PASSWORD])->assertStatus(403)->assertJsonPath('error.code', 'BUSINESS_SUSPENDED');
        $this->assertFalse($business->fresh()->isAiEnabled());
        $this->assertTrue(app(BusinessAccessPolicy::class)->status($business->fresh())['paid_features_restricted']);

        // Only a SuperAdmin reactivation restores what the funds allow.
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/toggle-status")->assertOk()->assertJsonPath('data.is_active', true);
        $this->webOrder($business->fresh())->assertCreated();
        $this->assertTrue($business->fresh()->isAiEnabled());
    }

    // ---- requirement 5: nothing but new public intake pauses ----------------------------------------------------------

    public function test_a_paused_restaurant_keeps_login_billing_top_ups_history_and_its_existing_orders(): void
    {
        $this->enforce();
        [$owner, $business] = $this->restaurant(trialEndsAt: now()->subDays(10));
        $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL); // grace starts when first recorded
        Carbon::setTestNow(now()->addHours(73));
        $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        $this->assertSame(CommercialAccessDecision::STATE_PAUSED, $this->lifecycle()->decide($business)->state);

        $this->postJson('/api/v1/auth/login', ['email' => $owner->email, 'password' => self::PASSWORD])->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/orders')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/billing/overview')->assertOk();
        $this->as($owner, $business)->getJson('/api/v1/restaurant/orders')->assertOk();
        $access = $this->as($owner, $business)->getJson('/api/v1/billing/access')->assertOk();
        $access->assertJsonPath('data.state', 'paused')->assertJsonPath('data.public_ordering', ['table_qr' => false, 'web' => false]);
        $this->assertArrayNotHasKey('available_minor', $access->json('data'), 'no wallet amounts in the owner view');
        $this->as($owner, $business)->getJson('/api/v1/workspace')->assertOk()->assertJsonPath('data.commercial_access.state', 'paused');
        $this->submitTopUp($owner, $business, 100_000, 'JC-PAUSED-1');
        // The restaurant's own staff can still take a dashboard order (not public intake, never commissioned).
        $this->as($owner, $business)->postJson('/api/v1/restaurant/orders', [
            'customer_name' => 'Walk-in', 'customer_phone' => '+923001112233', 'fulfillment_type' => 'pickup', 'payment_method' => 'cod',
            'items' => [['menu_item_id' => $this->menuItem($business)->id, 'name' => 'House Karahi', 'price' => 1500, 'quantity' => 1]],
        ])->assertSuccessful();
    }

    // ---- requirement 8: negative wallet -------------------------------------------------------------------------------

    public function test_a_negative_wallet_opens_exactly_one_auditable_finance_incident_and_charges_nothing(): void
    {
        $this->enforce();
        [$owner, $business] = $this->restaurant(trialEndsAt: now()->subDays(10));
        $this->fund($business, 50_000);
        $this->complete($this->orderFrom($this->aiOrder($business, 2000))); // PKR 100 spent
        $recalled = WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->firstOrFail();
        app(WalletTopUpService::class)->reverse($recalled->id, 'Bank recalled the transfer', (string) $this->admin->id);

        $this->assertSame(-10_000, $this->wallet()->summary($business->id)['balance_minor']);
        $incident = CommercialFinanceIncident::query()->where('business_id', $business->id)->sole();
        $reversal = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->sole();
        $this->assertSame(['open', -10_000, (string) $reversal->id], [$incident->status(), $incident->opening_balance_minor, (string) $incident->opening_wallet_transaction_id]);
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'finance_incident_opened')->count());
        $this->assertSame(CommercialAccessDecision::STATE_GRACE, $this->lifecycle()->decide($business)->state);
        $rows = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count();

        // Retries, the scheduler and other wallet events never open a second incident nor charge anything.
        foreach (range(1, 3) as $i) {
            Artisan::call('commercial:reconcile-access-lifecycle');
        }
        $this->assertSame(1, CommercialFinanceIncident::count());
        $this->assertSame($rows, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'no automatic recovery debit');

        // A top-up that does not cover the debt leaves it open (and the restaurant still short); one that does clears it.
        $this->fund($business, 5_000);
        $this->assertSame(['open', CommercialAccessDecision::STATE_GRACE], [$incident->fresh()->status(), $this->lifecycle()->decide($business)->state]);
        $this->fund($business, 15_000);
        $this->assertSame(['cleared', 10_000], [$incident->fresh()->status(), $incident->fresh()->clearing_balance_minor]);
        $this->assertSame(CommercialAccessDecision::STATE_HEALTHY, $this->lifecycle()->decide($business)->state);

        // Only a SuperAdmin resolves it, with a reason; the same request replays, a different one conflicts.
        $url = "/api/v1/superadmin/commercial-billing/finance-incidents/{$incident->id}/resolve";
        $this->actingAs($owner)->postJson($url, ['reason' => 'Covered by the owner'])->assertForbidden();
        $this->actingAs($this->admin)->postJson($url, ['reason' => 'x'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson($url, ['reason' => 'Owner covered the recalled transfer'])->assertOk()->assertJsonPath('data.incident.status', 'resolved')->assertJsonPath('data.replayed', false);
        $this->actingAs($this->admin)->postJson($url, ['reason' => 'Owner covered the recalled transfer'])->assertOk()->assertJsonPath('data.replayed', true);
        $this->actingAs($this->admin)->postJson($url, ['reason' => 'Another reason'])->assertStatus(409)->assertJsonPath('error.code', 'FINANCE_INCIDENT_ALREADY_RESOLVED');
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'finance_incident_resolved')->count());
        $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/finance-incidents?status=resolved')->assertOk()->assertJsonPath('data.incidents.0.id', (string) $incident->id);
        $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/access-lifecycle")->assertOk()
            ->assertJsonPath('data.finance_incidents.0.status', 'resolved')->assertJsonPath('data.commercial_access.state', 'healthy');

        // The opening facts are immutable.
        $this->expectException(\LogicException::class);
        $incident->fresh()->update(['opening_balance_minor' => 0]);
    }

    public function test_a_negative_wallet_during_the_trial_raises_an_incident_but_zero_fee_trial_orders_continue(): void
    {
        $this->enforce();
        [, $business] = $this->restaurant(trialEndsAt: now()->addDays(5));
        $this->fund($business, 50_000);
        // Synthetic earlier spending (ledger operations only), then the top-up is recalled: the balance goes below zero.
        $source = (string) Str::uuid();
        $this->wallet()->reserve($business->id, 30_000, WalletService::SOURCE_ORDER, $source, 'synthetic-hold');
        $this->wallet()->settle($business->id, WalletService::SOURCE_ORDER, $source, 30_000, 'synthetic-settle');
        $this->wallet()->reverseTopUpCredit($business->id, WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->firstOrFail(), 'recall', (string) $this->admin->id);
        $this->assertSame(-30_000, $this->wallet()->summary($business->id)['balance_minor']);

        $this->assertSame(1, CommercialFinanceIncident::count());
        $this->assertSame([CommercialAccessDecision::STATE_HEALTHY, CommercialAccessDecision::REASON_TRIAL_ACTIVE], [$this->lifecycle()->decide($business)->state, $this->lifecycle()->decide($business)->reasonCode]);
        $this->aiOrder($business, 2000); // a 0% trial order: a zero hold is allowed on a negative wallet (D5)
        $this->webOrder($business)->assertCreated();
    }

    // ---- idempotency, immutability, scope -----------------------------------------------------------------------------

    public function test_transitions_are_recorded_once_numbered_and_immutable(): void
    {
        $this->enforce();
        [, $business] = $this->restaurant(trialEndsAt: now()->subDay());
        foreach (range(1, 5) as $i) {
            $this->lifecycle()->reconcile($business->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        }
        Artisan::call('commercial:reconcile-access-lifecycle');
        Artisan::call('commercial:reconcile-access-lifecycle', ['--business' => $business->id]);
        $this->assertSame(1, BusinessCommercialAccessTransition::count());
        $this->assertSame(1, $this->state($business)->sequence);

        $transition = BusinessCommercialAccessTransition::query()->sole();
        try {
            $transition->update(['to_state' => 'healthy']);
            $this->fail('a transition must be immutable');
        } catch (\LogicException) {
        }
        $this->expectException(\LogicException::class);
        $this->state($business)->delete();
    }

    public function test_legacy_weekly_restaurants_are_not_touched(): void
    {
        $this->enforce();
        $weekly = Business::create(['name' => 'Weekly '.uniqid(), 'slug' => 'weekly-'.uniqid(), 'type' => 'restaurant', 'is_active' => true, 'approval_status' => 'approved']);
        $weekly->forceFill(['trial_ends_at' => now()->subDays(3)])->save();
        $this->assertFalse(app(BillingModeService::class)->isPrepaid($weekly->id));

        $this->assertNull($this->lifecycle()->reconcile($weekly->id, CommercialAccessLifecycle::TRIGGER_MANUAL));
        $this->assertSame(CommercialAccessDecision::REASON_NOT_PREPAID, $this->lifecycle()->decide($weekly)->reasonCode);
        Artisan::call('commercial:reconcile-access-lifecycle');
        $this->assertSame(0, BusinessCommercialAccessState::count());
        // The legacy trial-expired storefront rule is unchanged.
        $this->getJson("/api/v1/storefront/{$weekly->slug}/menu")->assertStatus(403)->assertJsonPath('error.code', 'TRIAL_EXPIRED');
    }

    public function test_a_running_trial_and_unreadable_pricing_never_start_grace(): void
    {
        $this->enforce();
        [, $trial] = $this->restaurant(trialEndsAt: now()->addDays(2));
        $this->lifecycle()->reconcile($trial->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        $this->assertSame([CommercialAccessDecision::STATE_HEALTHY, CommercialAccessDecision::REASON_TRIAL_ACTIVE], [$this->lifecycle()->decide($trial)->state, $this->lifecycle()->decide($trial)->reasonCode]);
        $this->webOrder($trial)->assertCreated();

        [, $unpriced] = $this->restaurant(trialEndsAt: now()->subDays(2));
        // The pricing lookup fails (an OrderPilot problem): topping up would not help, so no grace starts.
        $policy = \Mockery::mock(app(BusinessAccessPolicy::class))->makePartial();
        $policy->shouldReceive('admissionFloorMinor')->andReturn(null);
        $this->app->instance(BusinessAccessPolicy::class, $policy);
        $this->lifecycle()->reconcile($unpriced->id, CommercialAccessLifecycle::TRIGGER_MANUAL);
        $this->assertSame([CommercialAccessDecision::STATE_HEALTHY, CommercialAccessDecision::REASON_PRICING_UNAVAILABLE], [$this->lifecycle()->decide($unpriced)->state, $this->lifecycle()->decide($unpriced)->reasonCode]);
        $this->webOrder($unpriced)->assertCreated();
        $this->assertSame(0, BusinessCommercialAccessTransition::count(), 'neither is a shortfall');
    }

    public function test_the_access_endpoints_are_tenant_scoped(): void
    {
        $this->enforce();
        [$owner, $business] = $this->restaurant(trialEndsAt: now()->subDays(2));
        [$otherOwner, $other] = $this->restaurant(trialEndsAt: now()->subDays(2));
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $operator = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $operator->id, 'role' => 'operator', 'is_active' => true]);

        $this->as($owner, $business)->getJson('/api/v1/billing/access')->assertOk();
        $this->as($manager, $business)->getJson('/api/v1/billing/access')->assertOk();
        $this->as($operator, $business)->getJson('/api/v1/billing/access')->assertForbidden();
        $this->as($otherOwner, $business)->getJson('/api/v1/billing/access')->assertForbidden();
        $this->actingAs($owner)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/access-lifecycle")->assertForbidden();
        $this->actingAs($owner)->getJson('/api/v1/superadmin/commercial-billing/finance-incidents')->assertForbidden();
        $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$other->id}/access-lifecycle")->assertOk()
            ->assertJsonPath('data.business.id', $other->id)->assertJsonPath('data.policy.enforcing', true);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function enforce(array $overrides = []): void
    {
        config(array_merge(['commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => self::TEST_GRACE_HOURS], $overrides));
    }

    private function lifecycle(): CommercialAccessLifecycle
    {
        return app(CommercialAccessLifecycle::class);
    }

    private function wallet(): WalletService
    {
        return app(WalletService::class);
    }

    private function state(Business $business): BusinessCommercialAccessState
    {
        return BusinessCommercialAccessState::query()->findOrFail($business->id);
    }

    private function forceState(Business $business, string $state): void
    {
        BusinessCommercialAccessState::query()->updateOrCreate(['business_id' => $business->id], [
            'state' => $state, 'reason_code' => 'TEST', 'grace_started_at' => now()->subDays(10), 'grace_ends_at' => now()->subDays(7), 'grace_hours' => 72, 'grace_mode' => 'enforce', 'sequence' => 0,
        ]);
    }

    /** @return array{0: User, 1: Business} an approved PAYG restaurant priced as an approval prices it, with a storefront */
    private function restaurant(\DateTimeInterface $trialEndsAt): array
    {
        $n = ++$this->seq;
        $business = Business::create([
            'name' => "Phase7 Kitchen {$n}", 'slug' => "phase7-kitchen-{$n}", 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => [
                'ai_active' => true, 'delivery_fee' => 0.0, 'accept_orders_when_closed' => true, 'opening_time' => '00:00', 'closing_time' => '00:00',
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'delivery_pricing' => ['zones' => [['name' => 'Default Zone', 'fee' => 0, 'min_order' => 0]]],
                'table_ordering' => ['enabled' => true, 'tables' => ['1', '2'], 'require_customer_name' => true, 'require_customer_phone' => true, 'auto_confirm' => true],
            ],
        ]);
        $end = Carbon::instance($trialEndsAt);
        $start = $end->copy()->subDays(14);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $start, $end));
        $business->forceFill(['trial_started_at' => $start, 'trial_ends_at' => $end, 'ai_enabled' => true])->save();
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        $owner = User::factory()->create(['password' => bcrypt(self::PASSWORD), 'email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->menuItem($business);

        return [$owner, $business->fresh()];
    }

    private function menuItem(Business $business): MenuItem
    {
        $category = MenuCategory::firstOrCreate(['business_id' => $business->id, 'name' => 'Mains'], ['sort_order' => 1, 'is_active' => true]);

        return MenuItem::firstOrCreate(['business_id' => $business->id, 'name' => 'House Karahi'], ['category_id' => $category->id, 'price' => 1500, 'is_available' => true]);
    }

    private function as(User $user, Business $business)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id);
    }

    private function webOrder(Business $business)
    {
        return $this->postJson("/api/v1/storefront/{$business->slug}/web-orders", [
            'fulfillment_type' => 'pickup', 'customer_name' => 'Ayesha', 'customer_phone' => '+923001234567', 'payment_method' => 'cod',
            'idempotency_key' => 'web-'.Str::random(12),
            'items' => [['menu_item_id' => $this->menuItem($business)->id, 'quantity' => 1]],
        ]);
    }

    private function qrOrder(Business $business, string $table = '1')
    {
        return $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => $table, 'table_token' => TableToken::generate($business->id, $table), 'idempotency_key' => 'qr-'.Str::random(12),
            'items' => [['menu_item_id' => $this->menuItem($business)->id, 'quantity' => 1]],
            'customer_name' => 'Table Guest', 'customer_phone' => '+923007654321',
        ]);
    }

    /** @return array<string, mixed> a WhatsApp AI order through the real creation path (exact commission held at creation) */
    private function aiOrder(Business $business, int $pricePkr): array
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'AI Customer', 'phone' => '+92300'.random_int(1000000, 9999999), 'delivery_address' => 'Test Address 123']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp']);
        $category = MenuCategory::firstOrCreate(['business_id' => $business->id, 'name' => 'Mains'], ['sort_order' => 1, 'is_active' => true]);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Dish '.uniqid(), 'price' => $pricePkr, 'is_available' => true]);
        $carts = app(RestaurantCartService::class);
        $cart = $carts->getOrCreateCart($business->id, (string) $conversation->id);
        $cart->update(['customer_id' => $customer->id]);
        $carts->addItem($cart, $item->id, 1);

        return app(RestaurantOrderService::class)->createFromCart(
            $business->id, (string) $conversation->id,
            ['fulfillment_type' => 'delivery', 'delivery_address' => 'Test Address 123', 'payment_method' => 'cod'],
            null,
            ServerIssuedAuthorizationContext::issue($business->id, (string) $conversation->id, ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER),
        );
    }

    private function assertAiOrderRefused(Business $business, int $pricePkr): void
    {
        $before = RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->where('source', 'whatsapp_ai')->count();
        try {
            $this->aiOrder($business, $pricePkr);
            $this->fail('the AI order should have been refused');
        } catch (CommercialOrderRestrictedException) {
        }
        $this->assertSame($before, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->where('source', 'whatsapp_ai')->count(), 'no order, no hold');
    }

    /** @param  array<string, mixed>  $created */
    private function orderFrom(array $created): RestaurantOrder
    {
        return RestaurantOrder::withoutGlobalScopes()->where('order_number', $created['order_number'])->firstOrFail();
    }

    private function complete(RestaurantOrder $order): void
    {
        $actions = app(RestaurantOrderActionService::class);
        if ($order->fresh()->status === 'new') {
            $actions->confirm($order->fresh());
        }
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
        $actions->complete($order->fresh());
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $topUp = WalletTopUp::withoutGlobalScopes()->findOrFail($this->pendingTopUp($business, $amountMinor));
        $topUp->update(['status' => WalletTopUp::STATUS_VERIFIED, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id]);
        $this->wallet()->creditVerifiedTopUp($business->id, $topUp);
    }

    private function pendingTopUp(Business $business, int $amountMinor): string
    {
        $u = Str::lower(Str::random(12));

        return (string) WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_PENDING, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id,
        ])->id;
    }

    private function submitTopUp(User $owner, Business $business, int $amountMinor, string $reference): string
    {
        $png = (base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true) ?: '').$reference;
        $response = $this->as($owner, $business)->post('/api/v1/billing/wallet/topups', [
            'amount_minor' => $amountMinor, 'payment_method' => 'jazzcash', 'reference' => $reference, 'idempotency_key' => 'k-'.$reference,
            'file' => UploadedFile::fake()->createWithContent('proof.png', $png),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', WalletTopUp::STATUS_PENDING);

        return (string) $response->json('data.id');
    }
}
