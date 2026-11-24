<?php

namespace Tests\Feature;

use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Jobs\CommercialOrderBillingJob;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * A prepaid restaurant's WhatsApp AI orders hold their commission when they are created, collect it when they are completed
 * and give it back when they are cancelled, all inside the same database transactions as the order itself.
 */
class WalletOrderIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private WalletService $wallet;

    private PaygPricingSettingsService $settings;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['commercial_billing.prepaid_enabled' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->wallet = app(WalletService::class);
        $this->settings = app(PaygPricingSettingsService::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- create, complete, cancel ---------------------------------------------------------------------------------

    public function test_a_funded_order_holds_its_commission_then_one_debit_is_made_when_it_completes(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);

        $created = $this->placeOrder($business);
        $order = RestaurantOrder::findOrFail($created['order_id'] ?? RestaurantOrder::where('order_number', $created['order_number'])->value('id'));

        $hold = WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->sole();
        $this->assertSame([10_000, 'active', 'new'], [$hold->amount_minor, $hold->status, $order->status]);
        $this->assertNotNull($hold->pricing_version_id);
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 10_000], $this->pick($this->wallet->summary($business->id)));
        $this->assertSame('converted', Cart::withoutGlobalScopes()->where('business_id', $business->id)->value('status'));

        $this->advanceToReady($order);
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count()); // nothing is charged before completion
        app(RestaurantOrderActionService::class)->complete($order->fresh());

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
        $this->assertSame(['charged', 10_000], [$entry->billing_status, $entry->fee_amount_minor]);
        $this->assertSame((string) $hold->pricing_version_id, (string) $entry->pricing_version_id);
        $this->assertSame(['balance_minor' => 40_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());
        $this->assertSame('settled', $hold->fresh()->status);
        $this->assertTrue($this->wallet->verifyIntegrity($business->id)['ok']);
        $this->assertSame(0, DB::table('business_billing_statements')->where('business_id', $business->id)->count());

        // Completing again, and the background billing job, change nothing.
        app(RestaurantOrderActionService::class)->complete($order->fresh());
        (new CommercialOrderBillingJob((string) $order->id))->handle(app(CommercialOrderBillingService::class));
        app(CommercialOrderBillingService::class)->process((string) $order->id);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());
        $this->assertSame(40_000, $this->wallet->summary($business->id)['balance_minor']);
    }

    public function test_an_order_the_wallet_cannot_hold_is_not_created_and_the_customer_hears_nothing_financial(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 5_000); // the commission would be 10,000
        [$conversationId, $cart] = $this->cartFor($business);
        $orders = RestaurantOrder::count();

        try {
            $this->createFromCart($business, $conversationId);
            $this->fail('The order must be refused.');
        } catch (CommercialOrderRestrictedException $exception) {
            $this->assertStringContainsString('temporarily unavailable', $exception->getMessage());
            $this->assertStringNotContainsStringIgnoringCase('wallet', $exception->getMessage());
            $this->assertStringNotContainsString('10000', $exception->getMessage());
        }

        $this->assertSame($orders, RestaurantOrder::count());
        $this->assertSame('active', $cart->fresh()->status);
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, RestaurantOrderItem::count());
        $this->assertSame(['balance_minor' => 5_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
    }

    public function test_orders_competing_for_limited_funds_never_hold_more_than_the_wallet_has(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 30_000); // room for three holds of 10,000
        $granted = 0;
        $refused = 0;

        foreach (range(1, 8) as $n) {
            [$conversationId] = $this->cartFor($business, "Competing {$n}");
            try {
                $this->createFromCart($business, $conversationId);
                $granted++;
            } catch (CommercialOrderRestrictedException) {
                $refused++;
            }
        }

        $this->assertSame([3, 5], [$granted, $refused]);
        $this->assertSame(3, RestaurantOrder::count());
        $this->assertSame(['balance_minor' => 30_000, 'reserved_minor' => 30_000], $this->pick($this->wallet->summary($business->id)));
        $this->assertTrue($this->wallet->verifyIntegrity($business->id)['ok']);
    }

    public function test_a_duplicate_creation_request_reuses_the_order_and_its_hold(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        [$conversationId] = $this->cartFor($business);

        $first = $this->createFromCart($business, $conversationId, 'dup-key-1');
        $again = $this->createFromCart($business, $conversationId, 'dup-key-1');

        $this->assertSame($first['order_number'], $again['order_number']);
        $this->assertTrue($again['is_duplicate'] ?? $again['idempotent_replay'] ?? true);
        $this->assertSame(1, RestaurantOrder::count());
        $this->assertSame(1, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 10_000], $this->pick($this->wallet->summary($business->id)));
    }

    public function test_cancelling_an_order_gives_the_commission_back_once_and_charges_nothing(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business));
        $actions = app(RestaurantOrderActionService::class);

        $actions->cancel($order->fresh(), 'Customer changed their mind');
        $actions->cancel($order->fresh(), 'Customer changed their mind');

        $this->assertSame('released', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'release')->count());
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());

        // The terminal-state rules are unchanged: a completed order still cannot be cancelled, and there is no automatic refund.
        $completed = $this->orderFrom($this->placeOrder($business, 'Second customer'));
        $this->advanceToReady($completed);
        $actions->complete($completed->fresh());
        try {
            $actions->cancel($completed->fresh(), 'Too late');
            $this->fail('A completed order cannot be cancelled.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith('TERMINAL_STATE_LOCKED', $exception->getMessage());
        }
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());
    }

    // ---- pricing and value changes --------------------------------------------------------------------------------

    public function test_a_pricing_change_after_acceptance_does_not_change_the_fee_of_an_accepted_order(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 100_000);
        $order = $this->orderFrom($this->placeOrder($business));

        $this->settings->update(['commission_basis_points' => 900, 'max_fee_minor' => 30_000, 'minimum_topup_minor' => 50_000], 'Higher terms', (string) $this->admin->id);
        $this->advanceToReady($order);
        app(RestaurantOrderActionService::class)->complete($order->fresh());

        $this->assertSame(10_000, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->value('fee_amount_minor'));
        $this->assertSame(90_000, $this->wallet->summary($business->id)['balance_minor']);

        // The next order is accepted under the new terms.
        $next = $this->orderFrom($this->placeOrder($business, 'Next customer'));
        $this->assertSame(30_000, WalletReservation::withoutGlobalScopes()->where('source_id', (string) $next->id)->value('amount_minor'));
    }

    public function test_an_order_whose_value_changed_is_resized_at_completion_or_the_completion_is_refused_whole(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 17_000);
        // The commission of a PKR 1,000 order is 5,000 (5%); one bigger order holds 10,000 of the 17,000.
        $small = $this->orderFrom($this->placeOrder($business, 'Small', 1_000));
        $big = $this->orderFrom($this->placeOrder($business, 'Big', 5_000));
        $this->assertSame(15_000, $this->wallet->summary($business->id)['reserved_minor']);

        // The small order grows to PKR 5,000 (commission 10,000, so 5,000 more) but only 2,000 is free.
        $this->changeOrderValue($small, 5_000);
        $this->advanceToReady($small);
        try {
            app(RestaurantOrderActionService::class)->complete($small->fresh());
            $this->fail('The completion must be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith('WALLET_SETTLEMENT_FAILED', $exception->getMessage());
            $this->assertStringNotContainsString('10000', $exception->getMessage());
        }

        // Nothing changed: still ready, no fee record, no debit, the holds exactly as before.
        $this->assertSame('ready', $small->fresh()->status);
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $small->id)->count());
        $this->assertSame(['balance_minor' => 17_000, 'reserved_minor' => 15_000], $this->pick($this->wallet->summary($business->id)));

        // After a top-up the same completion works: the hold grows and the fee is taken in one step.
        $this->fund($business, 10_000);
        app(RestaurantOrderActionService::class)->complete($small->fresh());
        $this->assertSame(10_000, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $small->id)->value('fee_amount_minor'));
        $this->assertSame(['balance_minor' => 17_000, 'reserved_minor' => 10_000], $this->pick($this->wallet->summary($business->id)));
        $this->assertTrue($this->wallet->verifyIntegrity($business->id)['ok']);
        unset($big);
    }

    public function test_a_trial_order_accepted_before_expiry_and_completed_after_it_stays_free(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 0);
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business));
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('amount_minor'));

        Carbon::setTestNow('2026-12-16 12:00:00'); // after the 14-day trial
        $this->advanceToReady($order);
        app(RestaurantOrderActionService::class)->complete($order->fresh());

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
        $this->assertSame(['charged', 0], [$entry->billing_status, $entry->fee_amount_minor]);
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
        $this->assertSame('settled', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));
    }

    /**
     * D1 (billing contract C-2): the price is pinned when the order is CREATED. An order created in the last second of the
     * trial stays free even when completed later; one created at the trial-end instant (end exclusive) is a paid order.
     */
    public function test_the_price_is_pinned_at_creation_on_both_sides_of_the_trial_end_second(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 0); // trial: 2026-12-01 12:00:00 → 2026-12-15 12:00:00
        $this->fund($business, 50_000);

        Carbon::setTestNow('2026-12-15 11:59:59');
        $lastTrialSecond = $this->orderFrom($this->placeOrder($business, 'Last Trial Second'));
        Carbon::setTestNow('2026-12-15 12:00:00');
        $firstPaidSecond = $this->orderFrom($this->placeOrder($business, 'First Paid Second'));

        $holds = fn () => WalletReservation::withoutGlobalScopes()->whereIn('source_id', [(string) $lastTrialSecond->id, (string) $firstPaidSecond->id])
            ->pluck('amount_minor', 'source_id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([(string) $lastTrialSecond->id => 0, (string) $firstPaidSecond->id => 10_000], $holds(), 'launch terms: 5%, capped at PKR 100');

        Carbon::setTestNow('2026-12-15 18:00:00');
        foreach ([$lastTrialSecond, $firstPaidSecond] as $order) {
            $this->advanceToReady($order);
            app(RestaurantOrderActionService::class)->complete($order->fresh());
        }

        $fees = OrderBillingEntry::withoutGlobalScopes()->whereIn('restaurant_order_id', [$lastTrialSecond->id, $firstPaidSecond->id])
            ->pluck('fee_amount_minor', 'restaurant_order_id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([(string) $lastTrialSecond->id => 0, (string) $firstPaidSecond->id => 10_000], $fees);
        $this->assertSame(['balance_minor' => 40_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
    }

    // ---- what stays free or unchanged -----------------------------------------------------------------------------

    public function test_qr_web_manual_and_test_orders_are_free_for_a_prepaid_restaurant(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $actions = app(RestaurantOrderActionService::class);

        foreach (['web', 'table_qr', 'manual'] as $source) {
            $order = $this->rawOrder($business, $source);
            $this->advanceToReady($order);
            $actions->complete($order->fresh());
            $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->first()
                ?? app(CommercialOrderBillingService::class)->process((string) $order->id);
            $this->assertNotSame('charged', $entry->billing_status, $source);
            $this->assertSame(0, $entry->fee_amount_minor, $source);
            $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->count(), $source);
        }

        // A test conversation's order is never held or charged.
        [$conversationId] = $this->cartFor($business, 'Tester', markAsTest: true);
        $created = $this->createFromCart($business, $conversationId);
        $testOrder = $this->orderFrom($created);
        $this->assertTrue((bool) $testOrder->is_test);
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('source_id', (string) $testOrder->id)->count());

        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->whereIn('type', ['reservation', 'debit'])->count());
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
    }

    public function test_a_weekly_restaurants_orders_follow_the_original_flow_without_the_wallet(): void
    {
        $business = $this->makeBusiness();
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 1000, 'billable_sources' => ['whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->subWeek(),
        ]);
        $order = $this->orderFrom($this->placeOrder($business));
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->count());

        $this->advanceToReady($order);
        app(RestaurantOrderActionService::class)->complete($order->fresh());
        Queue::assertPushed(CommercialOrderBillingJob::class); // billed by the job, as before
        $entry = app(CommercialOrderBillingService::class)->process((string) $order->id);

        $this->assertSame(['charged', 50_000], [$entry->billing_status, $entry->fee_amount_minor]); // 10% of PKR 5,000
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->count());
        $start = now()->startOfDay();
        $this->assertSame(1, app(CommercialStatementService::class)->generateDraft($business->id, $start, $start->copy()->addDay())->billable_orders);
    }

    // ---- never silently uncollected -------------------------------------------------------------------------------

    public function test_a_completed_order_with_no_hold_is_not_free_and_not_a_weekly_debt_it_is_flagged(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->rawOrder($business, 'whatsapp_ai'); // a WhatsApp AI order that somehow never held funds
        $this->advanceToReady($order);

        app(RestaurantOrderActionService::class)->complete($order->fresh());
        $entry = app(CommercialOrderBillingService::class)->process((string) $order->id);

        $this->assertSame('completed', $order->fresh()->status); // fulfilment is never blocked
        $this->assertSame(['pending', 'wallet_hold_missing'], [$entry->billing_status, $entry->exclusion_reason]);
        $this->assertTrue(DB::table('business_incidents')->where('business_id', $business->id)->where('kind', 'wallet_settlement')->whereNull('resolved_at')->exists());
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->whereIn('type', ['reservation', 'debit'])->count());
        $start = now()->startOfDay();
        $this->assertSame(0, DB::table('business_billing_statement_items')->where('business_id', $business->id)->count());
        $this->assertSame($start->toDateString(), now()->startOfDay()->toDateString());
    }

    public function test_a_pricing_that_cannot_be_refreshed_stops_the_order_without_an_unpaid_order_or_a_leak(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $this->fund($business, 100_000);
        $version = app(CommercialPricingVersionService::class);

        // An override is scheduled, and an order priced by its completion date finished a day from now inside the current version.
        $version->supersede($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 100, 'maximum_fee_minor' => 2_000, 'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR',
            'effective_from' => now()->addDays(2), 'pricing_source' => 'payg_override',
        ], 'Special deal', (string) $this->admin->id);
        $datePriced = $this->rawOrder($business, 'whatsapp_ai', 'completed');
        $datePriced->update(['completed_at' => now()->addDay()]);
        OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $datePriced->id)->delete();
        $this->makeDatePricedEntry($datePriced);
        $this->settings->update(['commission_basis_points' => 600, 'max_fee_minor' => 12_000, 'minimum_topup_minor' => 50_000], 'Raise now', (string) $this->admin->id);

        [$conversationId, $cart] = $this->cartFor($business);
        $orders = RestaurantOrder::count();
        Log::spy();
        try {
            $this->createFromCart($business, $conversationId);
            $this->fail('The order must be refused.');
        } catch (CommercialOrderRestrictedException $exception) {
            $this->assertStringNotContainsStringIgnoringCase('pricing', $exception->getMessage());
        }
        // The refusal really came from the pricing refresh (not from the wallet), and it was logged for the operators.
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ($context['reason'] ?? null) === 'pricing_refresh_failed')->once();

        $this->assertSame($orders, RestaurantOrder::count());
        $this->assertSame('active', $cart->fresh()->status);
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    // ---- who may act ----------------------------------------------------------------------------------------------

    public function test_a_user_of_another_restaurant_cannot_complete_or_cancel_an_order_and_nothing_changes(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business));
        $this->advanceToReady($order);

        $other = $this->makeBusiness();
        $outsider = User::factory()->create();
        BusinessMember::create(['business_id' => $other->id, 'user_id' => $outsider->id, 'role' => 'owner', 'is_active' => true]);
        $actions = app(RestaurantOrderActionService::class);

        foreach ([fn () => $actions->complete($order->fresh(), $outsider), fn () => $actions->cancel($order->fresh(), 'Not mine', $outsider)] as $attempt) {
            try {
                $attempt();
                $this->fail('An outsider must be refused.');
            } catch (AuthorizationException $exception) {
                $this->assertStringStartsWith('FORBIDDEN', $exception->getMessage());
            }
        }

        $this->assertSame('ready', $order->fresh()->status);
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 10_000], $this->pick($this->wallet->summary($business->id)));
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
    }

    // ---- a held order completes only when its commission is really settled -------------------------------------------

    public function test_an_order_whose_totals_do_not_add_up_cannot_complete_and_keeps_its_hold_for_a_corrected_retry(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business));
        $this->advanceToReady($order);

        // The item lines no longer add up to the order subtotal (PKR 4,000 against PKR 5,000).
        RestaurantOrderItem::where('restaurant_order_id', $order->id)->update(['line_total' => '4000.00']);
        try {
            app(RestaurantOrderActionService::class)->complete($order->fresh());
            $this->fail('The completion must be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith('WALLET_SETTLEMENT_FAILED', $exception->getMessage());
            $this->assertStringNotContainsString('inconsistent', strtolower($exception->getMessage()));
        }

        // Nothing partial: still ready, no fee record, no debit, the hold exactly as it was.
        $this->assertSame(['ready', null], [$order->fresh()->status, $order->fresh()->completed_at]);
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());
        $this->assertSame('active', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 10_000], $this->pick($this->wallet->summary($business->id)));

        // Once the totals are corrected, the same completion charges exactly once.
        RestaurantOrderItem::where('restaurant_order_id', $order->id)->update(['line_total' => '5000.00']);
        app(RestaurantOrderActionService::class)->complete($order->fresh());
        app(RestaurantOrderActionService::class)->complete($order->fresh());

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
        $this->assertSame(['charged', 10_000], [$entry->billing_status, $entry->fee_amount_minor]);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());
        $this->assertSame(['balance_minor' => 40_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
    }

    public function test_a_released_hold_can_never_stand_in_for_a_collected_commission(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business));
        app(RestaurantOrderActionService::class)->cancel($order->fresh(), 'Cancelled before it was made');
        $this->assertSame('released', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));

        // Corrupt state: the cancelled order is forced to completed. With no fee record yet, billing records it for review, not as paid.
        RestaurantOrder::withoutGlobalScopes()->whereKey($order->id)->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process((string) $order->id);
        $this->assertSame(['pending', 'wallet_hold_closed'], [$entry->billing_status, $entry->exclusion_reason]);
        $this->assertTrue(DB::table('business_incidents')->where('business_id', $business->id)->where('kind', 'wallet_settlement')->exists());

        // Corrupt state 2: a fee record already says "charged" while the hold was released. That is refused, not accepted as collected.
        $entry->forceFill([
            'billing_status' => 'charged', 'fee_amount_minor' => 10_000, 'exclusion_reason' => null, 'finalized_at' => now(),
            'pricing_version_id' => WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('pricing_version_id'),
        ])->save();
        try {
            app(CommercialOrderBillingService::class)->process((string) $order->id);
            $this->fail('A charged record behind a released hold must be refused.');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringStartsWith('WALLET_HOLD_RELEASED', $exception->getMessage());
        }
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
    }

    public function test_a_settled_hold_stays_idempotent_on_retry_but_a_missing_debit_behind_it_is_caught(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business));
        $this->advanceToReady($order);
        app(RestaurantOrderActionService::class)->complete($order->fresh());

        // A retry of billing and of completion changes nothing.
        app(CommercialOrderBillingService::class)->process((string) $order->id);
        app(RestaurantOrderActionService::class)->complete($order->fresh());
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->count());

        // If the debit were ever missing behind a settled hold, a retry must not accept it as collected.
        DB::table('wallet_transactions')->where('business_id', $business->id)->where('type', 'debit')->delete();
        try {
            app(CommercialOrderBillingService::class)->process((string) $order->id);
            $this->fail('A settled hold without a debit must be refused.');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringStartsWith('WALLET_SETTLED_WITHOUT_DEBIT', $exception->getMessage());
        }
    }

    public function test_a_zero_fee_trial_order_still_completes_with_a_settled_zero_debit(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 0);
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business));
        $this->advanceToReady($order);

        app(RestaurantOrderActionService::class)->complete($order->fresh());

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('settled', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));
        $this->assertSame([0], WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->pluck('amount_minor')->all());
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function makeBusiness(): Business
    {
        return Business::create([
            'name' => 'Integration '.uniqid(), 'slug' => 'integration-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => [
                'delivery_fee' => 0.0, 'accept_orders_when_closed' => true,
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'delivery_pricing' => ['zones' => [['name' => 'Default Zone', 'fee' => 0, 'min_order' => 0]]],
            ],
        ]);
    }

    private function prepaidRestaurant(int $approvedDaysAgo = 40): Business
    {
        $business = $this->makeBusiness();
        $approved = now()->subDays($approvedDaysAgo);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business;
    }

    /** @return array{0: string, 1: Cart} */
    private function cartFor(Business $business, string $name = 'Customer', int $pricePkr = 5_000, bool $markAsTest = false): array
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => $name, 'phone' => '+92300'.random_int(1000000, 9999999), 'delivery_address' => 'Test Address 123', 'is_test' => $markAsTest]);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp']);
        $category = MenuCategory::firstOrCreate(['business_id' => $business->id, 'name' => 'Mains'], ['sort_order' => 1, 'is_active' => true]);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Feast '.uniqid(), 'price' => $pricePkr, 'is_available' => true]);
        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($business->id, (string) $conversation->id);
        $cart->update(['customer_id' => $customer->id]);
        $cartService->addItem($cart, $item->id, 1);

        return [(string) $conversation->id, $cart];
    }

    /** @return array<string, mixed> */
    private function createFromCart(Business $business, string $conversationId, ?string $idempotencyKey = null): array
    {
        return app(RestaurantOrderService::class)->createFromCart(
            $business->id, $conversationId,
            ['fulfillment_type' => 'delivery', 'delivery_address' => 'Test Address 123', 'payment_method' => 'cod'],
            $idempotencyKey,
            ServerIssuedAuthorizationContext::issue($business->id, $conversationId, ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER),
        );
    }

    /** @return array<string, mixed> */
    private function placeOrder(Business $business, string $name = 'Customer', int $pricePkr = 5_000): array
    {
        [$conversationId] = $this->cartFor($business, $name, $pricePkr);

        return $this->createFromCart($business, $conversationId);
    }

    /** @param array<string, mixed> $created */
    private function orderFrom(array $created): RestaurantOrder
    {
        return RestaurantOrder::where('order_number', $created['order_number'])->firstOrFail();
    }

    private function advanceToReady(RestaurantOrder $order): void
    {
        $actions = app(RestaurantOrderActionService::class);
        $actions->confirm($order->fresh());
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
    }

    /** An order built directly, in 'confirmed' state unless told otherwise (any source). */
    private function rawOrder(Business $business, string $source, string $status = 'confirmed'): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Raw Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'RAW-'.uniqid(), 'customer_id' => $customer->id, 'status' => $status,
            'fulfillment_type' => 'pickup', 'subtotal' => '5000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '5000.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => $source, 'is_test' => false,
            'placed_at' => now()->subHour(), 'completed_at' => $status === 'completed' ? now() : null,
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Feast', 'unit_price' => '5000.00', 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => '5000.00']);

        return $order->fresh('items');
    }

    private function changeOrderValue(RestaurantOrder $order, int $itemsPkr): void
    {
        $amount = number_format($itemsPkr, 2, '.', '');
        RestaurantOrderItem::where('restaurant_order_id', $order->id)->update(['unit_price' => $amount, 'line_total' => $amount]);
        RestaurantOrder::withoutGlobalScopes()->whereKey($order->id)->update(['subtotal' => $amount, 'total' => $amount]);
    }

    /** A charged fee record priced by the order's completion date (as a legacy-path order would be), for the refresh-failure case. */
    private function makeDatePricedEntry(RestaurantOrder $order): void
    {
        $version = app(CommercialPricingVersionService::class)->resolve((string) $order->business_id, $order->completed_at);
        OrderBillingEntry::withoutGlobalScopes()->create([
            'business_id' => $order->business_id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'whatsapp_ai',
            'pricing_version_id' => $version->id, 'order_value_minor' => 500_000, 'eligible_value_minor' => 500_000, 'billing_model_snapshot' => 'percentage',
            'rate_snapshot_basis_points' => $version->rate_basis_points, 'fee_amount_minor' => 0, 'currency' => 'PKR', 'billing_status' => 'excluded',
            'calculation_breakdown' => [], 'finalized_at' => now(),
        ]);
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $owner = User::factory()->create();
        $unique = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$unique,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) $owner->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);
        $this->wallet->creditVerifiedTopUp($business->id, $topUp);
    }

    /** @param array<string, mixed> $summary @return array<string, int> */
    private function pick(array $summary): array
    {
        return ['balance_minor' => $summary['balance_minor'], 'reserved_minor' => $summary['reserved_minor']];
    }
}
