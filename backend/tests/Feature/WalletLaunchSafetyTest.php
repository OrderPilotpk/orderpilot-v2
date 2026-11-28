<?php

namespace Tests\Feature;

use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\CommissionRefundException;
use App\Domain\CommercialBilling\Wallet\CommissionRefundService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Launch-readiness money-safety audit of the prepaid wallet. It adds what the existing wallet tests (PrepaidWalletTest,
 * WalletTopUpTest, WalletOrderIntegrationTest, the PostgreSQL concurrency suites) do not: replays of every money action in every
 * form, a reconciliation invariant over a long mixed sequence, a commission table checked against an independent formula, and a
 * rollback proof for a failure in the middle of a settlement. Runs on SQLite (CI) and on PostgreSQL (scripts/disposable-pg-test.sh).
 *
 * Product rules the tests pin (read from the code, not assumed):
 *   - launch terms: 5% (500 basis points) of items + delivery after discount, round half up, capped at PKR 100 (10,000 minor);
 *     this is config('commercial_billing.payg_launch_defaults') (owner decision of 24 Nov 2026; before that 3% and PKR 75).
 *     A SuperAdmin can save other terms (a PKR 150 cap is used below).
 *   - the commission is HELD when the order is created, CHARGED when it completes, RELEASED when it is cancelled, REVERSED by a refund.
 *   - a free trial order holds 0 and is charged 0, whenever it is completed. The price is pinned when the order is created.
 *   - a top-up reversal is always posted, so the balance may go below zero ONLY through it; nothing else can overspend.
 */
class WalletLaunchSafetyTest extends TestCase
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
        WalletTransaction::flushEventListeners();
        WalletTransaction::clearBootedModels();
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- (a) every money action, repeated in every form, happens once -----------------------------------------------

    public function test_a_top_up_verified_again_by_any_route_or_admin_is_credited_once(): void
    {
        $business = $this->prepaidRestaurant();
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $pending = $this->pendingTopUp($business, $owner, 120_000, 'ONCE-1');
        $secondAdmin = User::factory()->create(['is_superadmin' => true]);
        $path = "/api/v1/superadmin/commercial-billing/wallet-topups/{$pending->id}/verify";

        $this->actingAs($this->admin)->postJson($path)->assertOk();
        $this->actingAs($this->admin)->postJson($path)->assertOk();              // double click
        $this->actingAs($secondAdmin)->postJson($path)->assertOk();              // another admin, later
        app(\App\Domain\CommercialBilling\Wallet\WalletTopUpService::class)->verify((string) $pending->id, (string) $this->admin->id);
        $this->wallet->creditVerifiedTopUp((string) $business->id, $pending->fresh());   // the ledger entry point itself, replayed

        $this->assertSame(1, $this->rows($business, 'credit'));
        $this->assertSame(['balance_minor' => 120_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_completing_cancelling_and_refunding_an_order_again_moves_the_wallet_only_the_first_time(): void
    {
        $business = $this->prepaidRestaurant();
        $owner = $this->memberOf($business, 'owner');
        $this->fund($business, 100_000);

        // completed: three different ways to ask for the same completion
        $done = $this->orderFrom($this->placeOrder($business, 'Done', 1_000)); // 5% of 1,000 = PKR 50 = 5,000 minor
        $this->advanceToReady($done);
        $http = fn () => $this->actingAs($owner)->withHeaders(['X-Business-Id' => (string) $business->id, 'Accept' => 'application/json'])
            ->patchJson("/api/v1/restaurant/orders/{$done->id}/status", ['status' => 'completed']);
        $http()->assertOk();
        $http();                                                              // a retry after a timeout: whatever it answers, it must not charge again
        app(RestaurantOrderActionService::class)->complete($done->fresh());
        $this->assertSame(1, $this->rows($business, 'debit'));
        $this->assertSame(['balance_minor' => 95_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));

        // cancelled: twice over HTTP and once more with a brand new key straight on the ledger
        $cancelled = $this->orderFrom($this->placeOrder($business, 'Cancelled', 1_000));
        $this->assertSame(5_000, $this->wallet->summary($business->id)['reserved_minor']);
        $cancel = fn () => $this->actingAs($owner)->withHeaders(['X-Business-Id' => (string) $business->id, 'Accept' => 'application/json'])
            ->postJson("/api/v1/restaurant/orders/{$cancelled->id}/cancel", ['reason' => 'Customer changed mind']);
        $cancel()->assertOk();
        $cancel();
        $this->assertRefused('WALLET_RESERVATION_CLOSED', fn () => $this->wallet->release((string) $business->id, 'restaurant_order', (string) $cancelled->id, 'a-brand-new-key'));
        $this->assertSame(1, $this->rows($business, 'release'));
        $this->assertSame(['balance_minor' => 95_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));

        // refunded: the same key twice, then a different key, then a different order's key
        $refunds = app(CommissionRefundService::class);
        $first = $refunds->refund((string) $business->id, (string) $done->id, 'dispute_upheld', 'Customer dispute upheld', 'refund-key-0001', (string) $this->admin->id);
        $again = $refunds->refund((string) $business->id, (string) $done->id, 'dispute_upheld', 'Customer dispute upheld', 'refund-key-0001', (string) $this->admin->id);
        $this->assertFalse($first->replayed);
        $this->assertTrue($again->replayed);
        try {
            $refunds->refund((string) $business->id, (string) $done->id, 'dispute_upheld', 'Customer dispute upheld', 'refund-key-0002', (string) $this->admin->id);
            $this->fail('A second refund of the same commission under a new key must be refused.');
        } catch (CommissionRefundException $exception) {
            $this->assertSame('COMMISSION_ALREADY_REFUNDED', $exception->errorCode);
        }
        // the lifecycle's own reversal key is per order, so asking again is a replay of the first reversal, not a second one
        $this->assertTrue(app(WalletOrderLifecycle::class)->reverseSettlement($done->fresh(), 'again', 'user', (string) $this->admin->id)['replayed']);

        $this->assertSame(1, $this->rows($business, 'reversal'));
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($business->id)));
        $this->assertTrue($this->wallet->verifyIntegrity((string) $business->id)['ok']);
    }

    public function test_settle_release_and_reverse_with_fresh_idempotency_keys_are_refused_not_applied_twice(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 100_000);
        $id = (string) $business->id;

        $this->wallet->reserve($id, 4_000, 'restaurant_order', 'o-1', 'hold-o-1');
        $this->wallet->settle($id, 'restaurant_order', 'o-1', 3_000, 'settle-o-1');
        foreach (['settle-o-1-retry', 'settle-o-1-again'] as $key) {
            $this->assertRefused('WALLET_RESERVATION_CLOSED', fn () => $this->wallet->settle($id, 'restaurant_order', 'o-1', 3_000, $key));
        }
        $this->assertRefused('WALLET_RESERVATION_CLOSED', fn () => $this->wallet->release($id, 'restaurant_order', 'o-1', 'release-o-1-late'));
        $this->assertRefused('WALLET_RESERVATION_EXISTS', fn () => $this->wallet->reserve($id, 4_000, 'restaurant_order', 'o-1', 'hold-o-1-second'));

        $debit = WalletTransaction::withoutGlobalScopes()->where('business_id', $id)->where('type', 'debit')->sole();
        $this->wallet->reverse($id, (string) $debit->id, 'refund', 'reverse-o-1', 'user', (string) $this->admin->id);
        $this->assertRefused('WALLET_ALREADY_REVERSED', fn () => $this->wallet->reverse($id, (string) $debit->id, 'refund again', 'reverse-o-1-new-key', 'user', (string) $this->admin->id));

        $this->assertSame([1, 1, 1], [$this->rows($business, 'debit'), $this->rows($business, 'reversal'), $this->rows($business, 'reservation')]);
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary($id)));
        $this->assertTrue($this->wallet->verifyIntegrity($id)['ok']);
    }

    // ---- (b) an order created twice with one client key holds the commission once ------------------------------------

    public function test_an_order_created_twice_with_one_key_holds_once_even_after_it_was_completed_or_cancelled(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 100_000);

        [$conversationId] = $this->cartFor($business, 'Replay', 1_000);
        $first = $this->createFromCart($business, $conversationId, 'client-key-complete');
        $order = $this->orderFrom($first);
        $this->advanceToReady($order);
        app(RestaurantOrderActionService::class)->complete($order->fresh());
        $balanceAfterCompletion = $this->wallet->summary((string) $business->id);

        // the app retries the creation request long after the order was completed
        $replay = $this->createFromCart($business, $conversationId, 'client-key-complete');
        $this->assertSame($first['order_number'], $replay['order_number']);
        $this->assertSame($balanceAfterCompletion, $this->wallet->summary((string) $business->id));
        $this->assertSame(1, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());

        [$secondConversation] = $this->cartFor($business, 'Replay Two', 1_000);
        $second = $this->createFromCart($business, $secondConversation, 'client-key-cancel');
        app(RestaurantOrderActionService::class)->cancel($this->orderFrom($second)->fresh(), 'changed mind');
        $afterCancel = $this->wallet->summary((string) $business->id);
        $this->createFromCart($business, $secondConversation, 'client-key-cancel');
        $this->assertSame($afterCancel, $this->wallet->summary((string) $business->id));
        $this->assertSame(2, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertTrue($this->wallet->verifyIntegrity((string) $business->id)['ok']);
    }

    public function test_the_same_client_key_in_two_restaurants_creates_two_orders_each_holding_its_own_commission(): void
    {
        $one = $this->prepaidRestaurant();
        $two = $this->prepaidRestaurant();
        $this->fund($one, 50_000);
        $this->fund($two, 50_000);

        [$c1] = $this->cartFor($one, 'Same Key', 1_000);
        [$c2] = $this->cartFor($two, 'Same Key', 1_000);
        $this->createFromCart($one, $c1, 'shared-client-key');
        $this->createFromCart($two, $c2, 'shared-client-key');

        $this->assertSame(1, RestaurantOrder::withoutGlobalScopes()->where('business_id', $one->id)->count());
        $this->assertSame(1, RestaurantOrder::withoutGlobalScopes()->where('business_id', $two->id)->count());
        foreach ([$one, $two] as $business) {
            $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 5_000], $this->pick($this->wallet->summary((string) $business->id)));
        }
    }

    // ---- (d) commission amounts -----------------------------------------------------------------------------------------

    /**
     * Held, charged and recorded amounts must all equal an independent calculation: round-half-up(5% of the order value), at most 10,000.
     * Orders of 1,999, 2,000 and 2,001 sit just below, exactly at and just above the cap (5% of 2,000 is exactly 10,000).
     */
    public function test_the_default_commission_follows_five_percent_with_a_one_hundred_rupee_cap_to_the_paisa(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 5_000_000);
        $expectations = [];

        foreach ([1, 33, 100, 333, 999, 1_000, 1_999, 2_000, 2_001, 4_000, 10_000] as $pricePkr) {
            $minor = $pricePkr * 100;
            $expectations[] = [$pricePkr, min(intdiv($minor * 500 + 5_000, 10_000), 10_000)];
        }
        $this->assertSame(9_995, $expectations[6][1]); // PKR 1,999 x 5% = 99.95: one rupee below the cap, not capped
        $this->assertSame(10_000, $expectations[7][1]); // PKR 2,000 x 5% = 100.00: exactly at the cap
        $this->assertSame(10_000, $expectations[8][1]); // PKR 2,001 x 5% = 100.05: one rupee more, the cap

        foreach ($expectations as [$pricePkr, $expected]) {
            $order = $this->orderFrom($this->placeOrder($business, "Price {$pricePkr}", $pricePkr));
            $hold = (int) WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('amount_minor');
            $this->advanceToReady($order);
            app(RestaurantOrderActionService::class)->complete($order->fresh());
            $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
            $debit = (int) WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->where('source_id', (string) $order->id)->value('amount_minor');

            $this->assertSame([$expected, $expected, $expected], [$hold, (int) $entry->fee_amount_minor, $debit], "order of PKR {$pricePkr}");
        }
    }

    public function test_a_super_admin_can_set_a_one_hundred_fifty_rupee_cap_and_it_applies_to_new_orders_only(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 1_000_000);
        $before = $this->orderFrom($this->placeOrder($business, 'Before', 5_000));
        $this->assertSame(10_000, $this->holdOf($before), 'default: 5% of 5,000 = 250 is capped at PKR 100');

        $this->settings->update(['commission_basis_points' => 500, 'max_fee_minor' => 15_000, 'minimum_topup_minor' => 50_000], 'PKR 150 cap', (string) $this->admin->id);
        $after = $this->orderFrom($this->placeOrder($business, 'After', 5_000));
        $small = $this->orderFrom($this->placeOrder($business, 'Small', 1_000));
        $middle = $this->orderFrom($this->placeOrder($business, 'Middle', 2_500));

        $this->assertSame(15_000, $this->holdOf($after), '5% of 5,000 = 250 is capped at PKR 150');
        $this->assertSame(5_000, $this->holdOf($small));
        $this->assertSame(12_500, $this->holdOf($middle), '5% of 2,500 = PKR 125: above the old cap of PKR 100, below the new one');
        $this->assertSame(10_000, $this->holdOf($before), 'an order created before the change keeps its hold');
        $this->advanceToReady($before);
        app(RestaurantOrderActionService::class)->complete($before->fresh());
        $this->assertSame(10_000, (int) OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $before->id)->value('fee_amount_minor'));
    }

    public function test_delivery_fee_is_part_of_the_value_and_a_discount_comes_off_before_the_percentage(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 1_000_000);
        $order = $this->rawOrder($business, 'whatsapp_ai', 'confirmed', itemsPkr: 1_000, deliveryPkr: 200, discountPkr: 100);

        $hold = app(WalletOrderLifecycle::class)->reserveForOrder($order);

        // launch basis: items + delivery, after discount = 1,000 + 200 - 100 = 1,100 PKR; 5% = 55 PKR
        $this->assertSame(5_500, $hold['reservation']->amount_minor);
    }

    public function test_a_trial_order_is_free_even_if_the_plan_or_the_global_terms_change_afterwards(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 0); // in its 14-day trial
        $this->fund($business, 100_000);
        $trial = $this->orderFrom($this->placeOrder($business, 'Trial', 5_000));
        $this->assertSame(0, $this->holdOf($trial));

        $business->update(['plan' => 'Enterprise']);                                  // a later plan change
        $this->settings->update(['commission_basis_points' => 900, 'max_fee_minor' => 30_000, 'minimum_topup_minor' => 50_000], 'Higher terms', (string) $this->admin->id);
        Carbon::setTestNow('2027-01-20 12:00:00');                                    // the trial is long over

        $this->advanceToReady($trial);
        app(RestaurantOrderActionService::class)->complete($trial->fresh());

        $this->assertSame(0, (int) OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $trial->id)->value('fee_amount_minor'));
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary((string) $business->id)));

        // the first order created after the trial is a paid order, on the terms in force that day
        $paid = $this->orderFrom($this->placeOrder($business, 'Paid', 1_000));
        $this->assertSame(9_000, $this->holdOf($paid));
    }

    public function test_a_restaurant_with_a_special_price_keeps_it_when_the_global_terms_change(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 1_000_000);
        $this->giveSpecialPrice($business);
        $this->assertSame(1_500, $this->holdOf($this->orderFrom($this->placeOrder($business, 'Special', 1_000)))); // 1.5% of 1,000 PKR = 15 PKR
        $this->assertSame(4_000, $this->holdOf($this->orderFrom($this->placeOrder($business, 'Special Big', 5_000))));   // 75 PKR capped at 40 PKR

        $this->settings->update(['commission_basis_points' => 900, 'max_fee_minor' => 90_000, 'minimum_topup_minor' => 50_000], 'Everyone else goes up', (string) $this->admin->id);

        $this->assertSame(1_500, $this->holdOf($this->orderFrom($this->placeOrder($business, 'Special After', 1_000))));
        $this->assertSame('payg_override', \App\Models\BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderByDesc('effective_from')->value('pricing_source'));
    }

    // ---- (c) the ledger always adds up ------------------------------------------------------------------------------------

    public function test_a_long_mixed_sequence_keeps_balance_reserved_and_available_equal_to_the_ledger_at_every_step(): void
    {
        $paid = $this->prepaidRestaurant();
        $trial = $this->prepaidRestaurant(approvedDaysAgo: 0);
        $special = $this->prepaidRestaurant();
        $this->giveSpecialPrice($special);
        $all = [$paid, $trial, $special];
        $this->assertLedgerAddsUp($all, 'start');

        // top-ups
        $topUp1 = $this->fund($paid, 100_000);
        $this->fund($trial, 50_000);
        $this->fund($special, 50_000);
        $this->assertLedgerAddsUp($all, 'funded');

        // holds: small, capped and mid-size commissions
        $o1 = $this->orderFrom($this->placeOrder($paid, 'o1', 1_000));   // 5,000
        $o2 = $this->orderFrom($this->placeOrder($paid, 'o2', 5_000));   // 10,000 (cap)
        $o3 = $this->orderFrom($this->placeOrder($paid, 'o3', 1_500));   // 7,500
        $t1 = $this->orderFrom($this->placeOrder($trial, 't1', 5_000));  // 0 (trial)
        $t2 = $this->orderFrom($this->placeOrder($trial, 't2', 800));    // 0 (trial)
        $s1 = $this->orderFrom($this->placeOrder($special, 's1', 1_000)); // 1,500 (override)
        $s2 = $this->orderFrom($this->placeOrder($special, 's2', 5_000)); // 4,000 (override cap)
        $this->assertLedgerAddsUp($all, 'held');
        $this->assertSame(22_500, $this->wallet->summary((string) $paid->id)['reserved_minor']);

        // settle, release, settle
        $this->complete($o1);
        $this->assertLedgerAddsUp($all, 'o1 completed');
        app(RestaurantOrderActionService::class)->cancel($o2->fresh(), 'customer cancelled');
        $this->assertLedgerAddsUp($all, 'o2 released');
        $this->complete($t1);
        $this->complete($t2);
        $this->complete($s1);
        $this->assertLedgerAddsUp($all, 'trial and special completed');

        // a second top-up, then o3 completes, then o1's commission is refunded
        $this->fund($paid, 50_000);
        $this->complete($o3);
        app(CommissionRefundService::class)->refund((string) $paid->id, (string) $o1->id, 'incorrect_charge', 'Wrong value', 'refund-seq-0001', (string) $this->admin->id);
        $this->assertLedgerAddsUp($all, 'o1 refunded');
        $this->assertSame(['balance_minor' => 100_000 + 50_000 - 7_500, 'reserved_minor' => 0], $this->pick($this->wallet->summary((string) $paid->id)));

        // the first top-up is recalled after most of it was used: the wallet stays positive here, then a new hold is placed
        $o4 = $this->orderFrom($this->placeOrder($paid, 'o4', 5_000)); // 10,000
        app(\App\Domain\CommercialBilling\Wallet\WalletTopUpService::class)->reverse((string) $topUp1->id, 'Bank recalled the transfer', (string) $this->admin->id);
        $this->assertLedgerAddsUp($all, 'top-up 1 reversed');
        $this->assertSame(42_500, $this->wallet->summary((string) $paid->id)['balance_minor']); // 142,500 - 100,000

        // recall the second as well: the balance goes below zero ONLY through a top-up reversal, and new holds are then refused
        $second = WalletTopUp::withoutGlobalScopes()->where('business_id', $paid->id)->where('status', 'verified')->sole();
        app(\App\Domain\CommercialBilling\Wallet\WalletTopUpService::class)->reverse((string) $second->id, 'Bank recalled the second transfer', (string) $this->admin->id);
        $summary = $this->wallet->summary((string) $paid->id);
        $this->assertSame([-7_500, 10_000, -17_500], [$summary['balance_minor'], $summary['reserved_minor'], $summary['available_minor']]);
        $this->assertLedgerAddsUp($all, 'top-up 2 reversed, wallet negative');
        try {
            $this->placeOrder($paid, 'o5', 1_000);
            $this->fail('A restaurant with a negative wallet must not be able to hold new commission.');
        } catch (CommercialOrderRestrictedException) {
        }
        $this->assertLedgerAddsUp($all, 'o5 refused');

        // top up again; the held order completes and is charged what it was held for
        $this->fund($paid, 100_000);
        $this->complete($o4);
        $this->assertLedgerAddsUp($all, 'recovered');
        $this->assertSame(['balance_minor' => -7_500 + 100_000 - 10_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary((string) $paid->id)));

        // cross-check the money against the ORDERS, independently of the wallet code
        $expectedCommission = [(string) $paid->id => 7_500 + 10_000 /* o3, o4 (o1 refunded, o2 cancelled) */, (string) $trial->id => 0, (string) $special->id => 1_500];
        foreach ($all as $business) {
            $charged = (int) OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business->id)->where('billing_status', 'charged')->sum('fee_amount_minor');
            $refunded = (int) WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->where('source_type', 'restaurant_order')->sum('amount_minor');
            $netDebits = (int) WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->sum('amount_minor') - $refunded;
            $this->assertSame($expectedCommission[(string) $business->id], $netDebits, "net commission debited for {$business->name}");
            $this->assertSame($charged - $refunded, $netDebits, "billing entries and wallet debits agree for {$business->name}");
        }
        $this->assertNotNull($s2); // s2 stays open: its 4,000 hold is still reserved
        $this->assertSame(4_000, $this->wallet->summary((string) $special->id)['reserved_minor']);
        $this->assertNotNull($t1);
    }

    // ---- (e) a failure in the middle of a settlement leaves nothing behind ----------------------------------------

    public function test_a_failure_after_the_first_write_of_a_completion_rolls_everything_back_and_the_retry_works_once(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 100_000);
        $order = $this->orderFrom($this->placeOrder($business, 'Rollback', 1_000)); // 5,000
        $this->advanceToReady($order);
        $before = $this->worldOf($business, $order);
        $this->assertSame(5_000, $before['wallet']['reserved_minor']);

        // The ledger row is written AFTER the wallet balance, the hold and the order were already updated inside the transaction.
        WalletTransaction::creating(function (WalletTransaction $row) {
            if ($row->type === WalletTransaction::TYPE_DEBIT) {
                throw new \RuntimeException('disk full while writing the debit');
            }
        });
        try {
            app(RestaurantOrderActionService::class)->complete($order->fresh());
            $this->fail('The completion should have failed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('disk full while writing the debit', $exception->getMessage());
        }

        $this->assertEquals($before, $this->worldOf($business, $order), 'a failed settlement left a half-written state');
        $this->assertSame('ready', $order->fresh()->status);
        $this->assertSame('active', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));
        $this->assertTrue($this->wallet->verifyIntegrity((string) $business->id)['ok']);

        WalletTransaction::flushEventListeners();
        WalletTransaction::clearBootedModels();
        app(RestaurantOrderActionService::class)->complete($order->fresh());
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(1, $this->rows($business, 'debit'));
        $this->assertSame(['balance_minor' => 95_000, 'reserved_minor' => 0], $this->pick($this->wallet->summary((string) $business->id)));
    }

    public function test_a_failure_in_the_middle_of_a_direct_settle_release_or_reversal_changes_nothing(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 100_000);
        $id = (string) $business->id;
        $this->wallet->reserve($id, 5_000, 'restaurant_order', 'x-1', 'hold-x-1');
        $this->wallet->reserve($id, 2_000, 'restaurant_order', 'x-2', 'hold-x-2');
        $this->wallet->reserve($id, 1_000, 'restaurant_order', 'x-3', 'hold-x-3');
        $this->wallet->settle($id, 'restaurant_order', 'x-3', 1_000, 'settle-x-3');
        $debit = WalletTransaction::withoutGlobalScopes()->where('business_id', $id)->where('type', 'debit')->sole();
        $snapshot = fn () => [$this->wallet->summary($id), WalletTransaction::withoutGlobalScopes()->where('business_id', $id)->count(), WalletReservation::withoutGlobalScopes()->where('business_id', $id)->orderBy('source_id')->get(['source_id', 'status', 'amount_minor', 'settled_amount_minor'])->toArray()];
        $before = $snapshot();

        WalletTransaction::creating(function () {
            throw new \RuntimeException('ledger unavailable');
        });
        foreach ([
            fn () => $this->wallet->settle($id, 'restaurant_order', 'x-1', 4_000, 'settle-x-1'),
            fn () => $this->wallet->release($id, 'restaurant_order', 'x-2', 'release-x-2'),
            fn () => $this->wallet->resize($id, 'restaurant_order', 'x-1', 6_000, 'resize-x-1'),
            fn () => $this->wallet->reverse($id, (string) $debit->id, 'refund', 'reverse-x-3', 'user', (string) $this->admin->id),
        ] as $action) {
            try {
                $action();
                $this->fail('The ledger failure should have surfaced.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('ledger unavailable', $exception->getMessage());
            }
            $this->assertEquals($before, $snapshot());
        }

        WalletTransaction::flushEventListeners();
        WalletTransaction::clearBootedModels();
        $this->wallet->settle($id, 'restaurant_order', 'x-1', 4_000, 'settle-x-1'); // the very same call now succeeds, once
        $this->assertSame(1, $this->rows($business, 'debit') - 1);
        $this->assertTrue($this->wallet->verifyIntegrity($id)['ok']);
    }

    // ---- invariants ------------------------------------------------------------------------------------------------------------

    /**
     * For every wallet: recompute balance, reserved and available from the ledger rows by TYPE (not from the stored deltas) and
     * from the open holds, and compare with the running figures; no wallet is negative unless a top-up was reversed, and reserved never is.
     *
     * @param  array<int, Business>  $businesses
     */
    private function assertLedgerAddsUp(array $businesses, string $step): void
    {
        foreach ($businesses as $business) {
            $id = (string) $business->id;
            $sum = fn (string $type, ?string $sourceType = null) => (int) WalletTransaction::withoutGlobalScopes()->where('business_id', $id)->where('type', $type)
                ->when($sourceType, fn ($q) => $q->where('source_type', $sourceType))->sum('amount_minor');

            $reversalsOfCredits = (int) WalletTransaction::withoutGlobalScopes()->where('business_id', $id)->where('type', 'reversal')->where('source_type', 'wallet_topup')->sum('amount_minor');
            $reversalsOfDebits = $sum('reversal') - $reversalsOfCredits;
            $balance = $sum('credit') - $sum('debit') - $reversalsOfCredits + $reversalsOfDebits;
            $reserved = (int) WalletReservation::withoutGlobalScopes()->where('business_id', $id)->where('status', 'active')->sum('amount_minor');
            $summary = $this->wallet->summary($id);

            $this->assertSame($balance, $summary['balance_minor'], "[{$step}] balance of {$business->name} differs from credits - debits - reversals");
            $this->assertSame($reserved, $summary['reserved_minor'], "[{$step}] reserved of {$business->name} differs from its open holds");
            $this->assertSame($balance - $reserved, $summary['available_minor'], "[{$step}] available of {$business->name}");
            $this->assertGreaterThanOrEqual(0, $summary['reserved_minor']);
            if ($summary['balance_minor'] < 0) {
                $this->assertGreaterThan(0, $reversalsOfCredits, "[{$step}] {$business->name} is negative without any top-up reversal");
            }
            $this->assertTrue($this->wallet->verifyIntegrity($id)['ok'], "[{$step}] verifyIntegrity: ".json_encode($this->wallet->verifyIntegrity($id)['issues']));

            // every ledger row carries the running totals it produced, in order
            $running = ['b' => 0, 'r' => 0];
            foreach (WalletTransaction::withoutGlobalScopes()->where('business_id', $id)->orderBy('created_at')->orderBy('id')->get() as $row) {
                $running['b'] += $row->balance_delta_minor;
                $running['r'] += $row->reserved_delta_minor;
            }
            $this->assertSame([$summary['balance_minor'], $summary['reserved_minor']], [$running['b'], $running['r']], "[{$step}] summed deltas of {$business->name}");
        }
    }

    /** @return array<string, mixed> everything a half-finished completion could have touched */
    private function worldOf(Business $business, RestaurantOrder $order): array
    {
        return [
            'wallet' => $this->wallet->summary((string) $business->id),
            'ledger' => WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('id')->get(['id', 'type', 'amount_minor'])->toArray(),
            'holds' => WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('id')->get(['id', 'status', 'amount_minor', 'settled_amount_minor'])->toArray(),
            'entries' => OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('id')->get(['id', 'billing_status', 'fee_amount_minor'])->toArray(),
            'order' => $order->fresh()->only(['status', 'completed_at']),
        ];
    }

    // ---- helpers (the same recipe as WalletOrderIntegrationTest) -------------------------------------------------------------

    /** A hand-set price for one restaurant (1.5%, capped at PKR 40), recorded by the system as a 'payg_override'. */
    private function giveSpecialPrice(Business $business): void
    {
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions/supersede", [
            'billing_model' => 'percentage', 'rate_basis_points' => 150, 'maximum_fee_minor' => 4_000, 'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->addMinute()->toIso8601String(), 'reason' => 'Special deal',
        ])->assertCreated();
        Carbon::setTestNow(now()->addMinutes(2));
    }

    private function rows(Business $business, string $type): int
    {
        return WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', $type)->count();
    }

    private function holdOf(RestaurantOrder $order): int
    {
        return (int) WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('amount_minor');
    }

    private function memberOf(Business $business, string $role): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function complete(RestaurantOrder $order): void
    {
        $this->assertNotSame('completed', $order->fresh()->status, 'order '.$order->order_number.' was completed already');
        $this->advanceToReady($order);
        app(RestaurantOrderActionService::class)->complete($order->fresh());
    }

    private function prepaidRestaurant(int $approvedDaysAgo = 40): Business
    {
        $business = Business::create([
            'name' => 'Launch '.uniqid(), 'slug' => 'launch-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => [
                'delivery_fee' => 0.0, 'accept_orders_when_closed' => true,
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'delivery_pricing' => ['zones' => [['name' => 'Default Zone', 'fee' => 0, 'min_order' => 0]]],
            ],
        ]);
        $approved = now()->subDays($approvedDaysAgo);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business;
    }

    /** @return array{0: string, 1: \App\Models\Cart} */
    private function cartFor(Business $business, string $name = 'Customer', int $pricePkr = 5_000): array
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => $name, 'phone' => '+92300'.random_int(1000000, 9999999), 'delivery_address' => 'Test Address 123', 'is_test' => false]);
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
        // order numbers restart for every restaurant (OP-0001), so the id is the only safe handle
        return RestaurantOrder::withoutGlobalScopes()->findOrFail($created['order_id']);
    }

    private function advanceToReady(RestaurantOrder $order): void
    {
        $actions = app(RestaurantOrderActionService::class);
        $actions->confirm($order->fresh());
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
    }

    private function rawOrder(Business $business, string $source, string $status, int $itemsPkr, int $deliveryPkr = 0, int $discountPkr = 0): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Raw Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $total = number_format($itemsPkr + $deliveryPkr - $discountPkr, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'RAW-'.uniqid(), 'customer_id' => $customer->id, 'status' => $status,
            'fulfillment_type' => 'delivery', 'subtotal' => number_format($itemsPkr, 2, '.', ''), 'delivery_fee' => number_format($deliveryPkr, 2, '.', ''),
            'discount' => number_format($discountPkr, 2, '.', ''), 'total' => $total, 'payment_method' => 'cod', 'payment_status' => 'pending',
            'source' => $source, 'is_test' => false, 'placed_at' => now()->subHour(),
        ]);
        \App\Models\RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Feast', 'unit_price' => number_format($itemsPkr, 2, '.', ''), 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => number_format($itemsPkr, 2, '.', '')]);

        return $order->fresh('items');
    }

    private function fund(Business $business, int $amountMinor): WalletTopUp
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
        $credit = $this->wallet->creditVerifiedTopUp((string) $business->id, $topUp);
        $topUp->update(['wallet_transaction_id' => $credit['transaction']->id]);

        return $topUp->fresh();
    }

    private function pendingTopUp(Business $business, User $submitter, int $amountMinor, string $reference): WalletTopUp
    {
        $unique = strtolower($reference);

        return WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => $reference,
            'reference_key' => 'bank_transfer:'.strtoupper($reference), 'status' => WalletTopUp::STATUS_PENDING, 'idempotency_key' => 'pending-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => "p/{$unique}.png", 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) $submitter->id,
        ]);
    }

    /** @param array<string, mixed> $summary @return array<string, int> */
    private function pick(array $summary): array
    {
        return ['balance_minor' => $summary['balance_minor'], 'reserved_minor' => $summary['reserved_minor']];
    }

    private function assertRefused(string $code, callable $action): void
    {
        try {
            $action();
        } catch (CommercialAccountingException $exception) {
            $this->assertStringStartsWith($code, $exception->getMessage());

            return;
        }

        $this->fail("Expected {$code}.");
    }
}
