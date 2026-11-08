<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Wallet\WalletInsufficientFundsException;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CommercialPayment;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The prepaid PKR wallet: verified credits, held funds, settled debits, releases and explicit reversals. */
class PrepaidWalletTest extends TestCase
{
    use RefreshDatabase;

    private WalletService $wallet;

    private Business $business;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->wallet = app(WalletService::class);
        $this->business = $this->makeBusiness('main');
        $this->superadmin = User::factory()->create(['is_superadmin' => true]);
    }

    // ---- credits ------------------------------------------------------------------------------------------------

    public function test_a_verified_payment_credits_the_wallet_with_a_complete_ledger_row(): void
    {
        $payment = $this->payment($this->business, 50_000);

        $result = $this->wallet->creditVerifiedPayment($this->business->id, $payment);

        $this->assertSame(50_000, $result['wallet']['balance_minor']);
        $this->assertSame(50_000, $result['wallet']['available_minor']);
        $tx = $result['transaction'];
        $this->assertSame('credit', $tx->type);
        $this->assertSame(50_000, $tx->amount_minor);
        $this->assertSame($this->business->id, $tx->business_id);
        $this->assertSame('commercial_payment', $tx->source_type);
        $this->assertSame((string) $payment->id, $tx->source_id);
        $this->assertSame(50_000, $tx->balance_after_minor);
        $this->assertNotNull($tx->created_at);
        $this->assertSame((string) $this->superadmin->id, $tx->actor_id);
    }

    public function test_a_receipt_that_no_superadmin_verified_never_credits_the_wallet(): void
    {
        $pending = $this->payment($this->business, 50_000, ['status' => CommercialPayment::STATUS_PENDING, 'verified_at' => null, 'verified_by_type' => null, 'verified_by_id' => null]);
        $this->assertRefused('WALLET_PAYMENT_NOT_VERIFIED', fn () => $this->wallet->creditVerifiedPayment($this->business->id, $pending));

        $rejected = $this->payment($this->business, 50_000, ['status' => CommercialPayment::STATUS_REJECTED]);
        $this->assertRefused('WALLET_PAYMENT_NOT_VERIFIED', fn () => $this->wallet->creditVerifiedPayment($this->business->id, $rejected));

        $notAdmin = User::factory()->create(['is_superadmin' => false]);
        $selfVerified = $this->payment($this->business, 50_000, ['verified_by_id' => (string) $notAdmin->id]);
        $this->assertRefused('WALLET_PAYMENT_NOT_VERIFIED', fn () => $this->wallet->creditVerifiedPayment($this->business->id, $selfVerified));

        $this->assertSame(0, $this->wallet->summary($this->business->id)['balance_minor']);
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->count());
    }

    public function test_a_payment_that_already_settled_statements_cannot_also_fund_the_wallet(): void
    {
        $payment = $this->payment($this->business, 50_000);
        $statementId = $this->statement($this->business);
        DB::table('commercial_payment_allocations')->insert([
            'id' => (string) Str::uuid(), 'commercial_payment_id' => $payment->id, 'business_billing_statement_id' => $statementId,
            'business_id' => $this->business->id, 'amount_minor' => 50_000, 'created_at' => now(),
        ]);

        $this->assertRefused('WALLET_PAYMENT_ALREADY_ALLOCATED', fn () => $this->wallet->creditVerifiedPayment($this->business->id, $payment));
    }

    public function test_crediting_the_same_payment_twice_records_one_credit(): void
    {
        $payment = $this->payment($this->business, 50_000);

        $first = $this->wallet->creditVerifiedPayment($this->business->id, $payment);
        $second = $this->wallet->creditVerifiedPayment($this->business->id, $payment);

        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['transaction']->id, $second['transaction']->id);
        $this->assertSame(50_000, $this->wallet->summary($this->business->id)['balance_minor']);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->count());
    }

    // ---- reservations and spending ------------------------------------------------------------------------------

    public function test_funds_can_be_held_only_up_to_the_available_balance(): void
    {
        $this->fund(10_000);

        $this->wallet->reserve($this->business->id, 6_000, 'restaurant_order', 'order-1', 'k-1');
        $summary = $this->wallet->summary($this->business->id);
        $this->assertSame(10_000, $summary['balance_minor']);
        $this->assertSame(6_000, $summary['reserved_minor']);
        $this->assertSame(4_000, $summary['available_minor']);

        $this->expectException(WalletInsufficientFundsException::class);
        $this->wallet->reserve($this->business->id, 4_001, 'restaurant_order', 'order-2', 'k-2');
    }

    public function test_competing_reservations_cannot_overspend_the_wallet(): void
    {
        $this->fund(10_000);
        $granted = 0;
        $refused = 0;

        // Eight orders each ask for 3,000 of the 10,000: only three can be promised, in whatever order they arrive.
        foreach (range(1, 8) as $n) {
            try {
                $this->wallet->reserve($this->business->id, 3_000, 'restaurant_order', "race-{$n}", "race-key-{$n}");
                $granted++;
            } catch (WalletInsufficientFundsException) {
                $refused++;
            }
        }

        $this->assertSame(3, $granted);
        $this->assertSame(5, $refused);
        $summary = $this->wallet->summary($this->business->id);
        $this->assertSame(9_000, $summary['reserved_minor']);
        $this->assertSame(1_000, $summary['available_minor']);
        $this->assertTrue($this->wallet->verifyIntegrity($this->business->id)['ok']);
    }

    public function test_a_second_hold_for_the_same_order_is_refused_even_with_another_key(): void
    {
        $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 1_000, 'restaurant_order', 'order-1', 'k-1');

        $this->assertRefused('WALLET_RESERVATION_EXISTS', fn () => $this->wallet->reserve($this->business->id, 1_000, 'restaurant_order', 'order-1', 'k-other'));
        $this->assertSame(1_000, $this->wallet->summary($this->business->id)['reserved_minor']);
    }

    public function test_settling_charges_the_real_fee_and_returns_the_rest_of_the_hold(): void
    {
        $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 5_000, 'restaurant_order', 'order-1', 'r-1');

        $result = $this->wallet->settle($this->business->id, 'restaurant_order', 'order-1', 3_200, 's-1');

        $summary = $result['wallet'];
        $this->assertSame(6_800, $summary['balance_minor']);
        $this->assertSame(0, $summary['reserved_minor']);
        $this->assertSame(6_800, $summary['available_minor']);
        $this->assertSame('debit', $result['transaction']->type);
        $this->assertSame(3_200, $result['transaction']->amount_minor);
        $this->assertSame(5_000, $result['transaction']->metadata['reserved_released_minor']);
        $this->assertSame('settled', $result['reservation']->status);
        $this->assertSame(3_200, $result['reservation']->settled_amount_minor);
    }

    public function test_settling_twice_charges_once_and_a_closed_hold_cannot_be_used_again(): void
    {
        $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 5_000, 'restaurant_order', 'order-1', 'r-1');

        $first = $this->wallet->settle($this->business->id, 'restaurant_order', 'order-1', 3_000, 's-1');
        $again = $this->wallet->settle($this->business->id, 'restaurant_order', 'order-1', 3_000, 's-1');

        $this->assertTrue($again['replayed']);
        $this->assertSame($first['transaction']->id, $again['transaction']->id);
        $this->assertSame(7_000, $this->wallet->summary($this->business->id)['balance_minor']);

        $this->assertRefused('WALLET_RESERVATION_CLOSED', fn () => $this->wallet->settle($this->business->id, 'restaurant_order', 'order-1', 3_000, 's-different-key'));
        $this->assertRefused('WALLET_RESERVATION_CLOSED', fn () => $this->wallet->release($this->business->id, 'restaurant_order', 'order-1', 'rel-1'));
        $this->assertSame(7_000, $this->wallet->summary($this->business->id)['balance_minor']);
    }

    public function test_a_fee_larger_than_the_hold_is_charged_in_full_and_recorded(): void
    {
        $this->fund(1_000);
        $this->wallet->reserve($this->business->id, 500, 'restaurant_order', 'order-1', 'r-1');

        $result = $this->wallet->settle($this->business->id, 'restaurant_order', 'order-1', 700, 's-1');

        $this->assertSame(300, $result['wallet']['balance_minor']);
        $this->assertSame(200, $result['transaction']->metadata['exceeds_reservation_minor']);
    }

    public function test_releasing_a_hold_frees_the_funds_without_charging(): void
    {
        $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 4_000, 'restaurant_order', 'order-1', 'r-1');

        $result = $this->wallet->release($this->business->id, 'restaurant_order', 'order-1', 'rel-1');
        $replay = $this->wallet->release($this->business->id, 'restaurant_order', 'order-1', 'rel-1');

        $this->assertSame(10_000, $result['wallet']['balance_minor']);
        $this->assertSame(0, $result['wallet']['reserved_minor']);
        $this->assertSame('released', $result['reservation']->status);
        $this->assertTrue($replay['replayed']);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('type', 'release')->count());
    }

    public function test_the_same_key_for_a_different_operation_is_refused(): void
    {
        $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 1_000, 'restaurant_order', 'order-1', 'shared-key');

        $this->assertRefused('WALLET_IDEMPOTENCY_CONFLICT', fn () => $this->wallet->reserve($this->business->id, 2_000, 'restaurant_order', 'order-1', 'shared-key'));
        $this->assertRefused('WALLET_IDEMPOTENCY_CONFLICT', fn () => $this->wallet->reserve($this->business->id, 1_000, 'restaurant_order', 'order-9', 'shared-key'));
    }

    public function test_amounts_and_keys_are_validated(): void
    {
        $this->fund(10_000);
        $this->assertRefused('WALLET_AMOUNT_INVALID', fn () => $this->wallet->reserve($this->business->id, 0, 'restaurant_order', 'o', 'k'));
        $this->assertRefused('WALLET_AMOUNT_INVALID', fn () => $this->wallet->reserve($this->business->id, -5, 'restaurant_order', 'o', 'k'));
        $this->assertRefused('WALLET_IDEMPOTENCY_KEY_INVALID', fn () => $this->wallet->reserve($this->business->id, 10, 'restaurant_order', 'o', ''));
        $this->assertRefused('WALLET_RESERVATION_NOT_FOUND', fn () => $this->wallet->settle($this->business->id, 'restaurant_order', 'never-held', 10, 'k'));
        $this->assertRefused('WALLET_BUSINESS_NOT_FOUND', fn () => $this->wallet->reserve((string) Str::uuid(), 10, 'restaurant_order', 'o', 'k'));
    }

    // ---- reversals ----------------------------------------------------------------------------------------------

    public function test_a_debit_can_be_reversed_once_and_the_balance_returns(): void
    {
        $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 5_000, 'restaurant_order', 'order-1', 'r-1');
        $debit = $this->wallet->settle($this->business->id, 'restaurant_order', 'order-1', 3_000, 's-1')['transaction'];

        $reversal = $this->wallet->reverse($this->business->id, $debit->id, 'Order refunded', 'rev-1', 'user', (string) $this->superadmin->id);

        $this->assertSame(10_000, $reversal['wallet']['balance_minor']);
        $this->assertSame('reversal', $reversal['transaction']->type);
        $this->assertSame($debit->id, $reversal['transaction']->reverses_transaction_id);
        $this->assertSame('Order refunded', $reversal['transaction']->reason);

        $this->assertRefused('WALLET_ALREADY_REVERSED', fn () => $this->wallet->reverse($this->business->id, $debit->id, 'Again', 'rev-2'));
        $this->assertSame(10_000, $this->wallet->summary($this->business->id)['balance_minor']);
        // The original row is still there, unchanged.
        $this->assertSame(3_000, WalletTransaction::withoutGlobalScopes()->find($debit->id)->amount_minor);
    }

    public function test_reversing_a_credit_always_posts_even_if_it_leaves_too_little_for_open_holds(): void
    {
        $credit = $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 8_000, 'restaurant_order', 'order-1', 'r-1');

        $result = $this->wallet->reverse($this->business->id, $credit->id, 'Payment bounced', 'rev-1');

        $this->assertSame(0, $result['wallet']['balance_minor']);
        $this->assertSame(8_000, $result['wallet']['reserved_minor']);
        $this->assertSame(-8_000, $result['wallet']['available_minor']);
        // No new hold can be granted until the wallet is topped up.
        $this->expectException(WalletInsufficientFundsException::class);
        $this->wallet->reserve($this->business->id, 1, 'restaurant_order', 'order-2', 'r-2');
    }

    public function test_only_credits_and_debits_are_reversible_and_a_reason_is_required(): void
    {
        $credit = $this->fund(10_000);
        $hold = $this->wallet->reserve($this->business->id, 1_000, 'restaurant_order', 'order-1', 'r-1')['transaction'];

        $this->assertRefused('WALLET_NOT_REVERSIBLE', fn () => $this->wallet->reverse($this->business->id, $hold->id, 'No', 'rev-1'));
        $this->assertRefused('WALLET_REASON_REQUIRED', fn () => $this->wallet->reverse($this->business->id, $credit->id, '  ', 'rev-2'));
        $this->assertRefused('WALLET_TRANSACTION_NOT_FOUND', fn () => $this->wallet->reverse($this->business->id, (string) Str::uuid(), 'No', 'rev-3'));
    }

    public function test_a_reversed_payment_undoes_its_wallet_credit_but_only_once_it_is_reversed(): void
    {
        $payment = $this->payment($this->business, 20_000);
        $this->wallet->creditVerifiedPayment($this->business->id, $payment);

        $this->assertRefused('WALLET_PAYMENT_NOT_REVERSED', fn () => $this->wallet->reversePaymentCredit($this->business->id, $payment));

        $payment->update(['status' => CommercialPayment::STATUS_REVERSED, 'reversed_at' => now(), 'reversed_by_type' => 'user', 'reversed_by_id' => (string) $this->superadmin->id, 'reversal_reason' => 'Bank recall']);
        $result = $this->wallet->reversePaymentCredit($this->business->id, $payment);
        $replay = $this->wallet->reversePaymentCredit($this->business->id, $payment);

        $this->assertSame(0, $result['wallet']['balance_minor']);
        $this->assertSame('Bank recall', $result['transaction']->reason);
        $this->assertTrue($replay['replayed']);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('type', 'reversal')->count());
    }

    // ---- history and audit --------------------------------------------------------------------------------------

    public function test_ledger_rows_and_hold_amounts_can_never_be_changed_or_deleted(): void
    {
        $credit = $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 1_000, 'restaurant_order', 'order-1', 'r-1');
        $reservation = WalletReservation::withoutGlobalScopes()->firstOrFail();

        $this->assertRefused('WALLET_LEDGER_IMMUTABLE', fn () => $credit->update(['amount_minor' => 1]));
        $this->assertRefused('WALLET_LEDGER_IMMUTABLE', fn () => $credit->delete());
        $this->assertRefused('WALLET_RESERVATION_IMMUTABLE', fn () => $reservation->update(['amount_minor' => 1]));
        $this->assertRefused('WALLET_RESERVATION_IMMUTABLE', fn () => $reservation->delete());
        $this->assertSame(10_000, WalletTransaction::withoutGlobalScopes()->find($credit->id)->amount_minor);
    }

    public function test_the_database_itself_refuses_a_second_credit_or_debit_for_one_source(): void
    {
        $this->fund(10_000);
        $row = WalletTransaction::withoutGlobalScopes()->firstOrFail()->getAttributes();
        $row['id'] = (string) Str::uuid();
        $row['idempotency_key'] = 'a-completely-different-key';

        $this->expectException(QueryException::class);
        DB::table('wallet_transactions')->insert($row);
    }

    public function test_the_wallet_can_be_re_derived_from_its_ledger_and_tampering_is_detected(): void
    {
        $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 5_000, 'restaurant_order', 'order-1', 'r-1');
        $this->wallet->settle($this->business->id, 'restaurant_order', 'order-1', 2_000, 's-1');
        $this->wallet->reserve($this->business->id, 1_000, 'restaurant_order', 'order-2', 'r-2');
        $this->assertSame(['ok' => true, 'issues' => []], $this->wallet->verifyIntegrity($this->business->id));

        DB::table('business_wallets')->where('business_id', $this->business->id)->update(['balance_minor' => 999_999]);

        $check = $this->wallet->verifyIntegrity($this->business->id);
        $this->assertFalse($check['ok']);
        $this->assertNotEmpty($check['issues']);
    }

    // ---- tenant isolation ---------------------------------------------------------------------------------------

    public function test_one_restaurant_cannot_touch_the_money_or_holds_of_another(): void
    {
        $other = $this->makeBusiness('other');
        $credit = $this->fund(10_000);
        $this->wallet->reserve($this->business->id, 4_000, 'restaurant_order', 'order-1', 'r-1');

        // The other restaurant has its own, empty wallet.
        $this->assertSame(0, $this->wallet->summary($other->id)['balance_minor']);
        $this->assertRefused('WALLET_RESERVATION_NOT_FOUND', fn () => $this->wallet->settle($other->id, 'restaurant_order', 'order-1', 1_000, 's-x'));
        $this->assertRefused('WALLET_RESERVATION_NOT_FOUND', fn () => $this->wallet->release($other->id, 'restaurant_order', 'order-1', 'rel-x'));
        $this->assertRefused('WALLET_TRANSACTION_NOT_FOUND', fn () => $this->wallet->reverse($other->id, $credit->id, 'Not yours', 'rev-x'));

        // A payment of one restaurant cannot fund another's wallet.
        $payment = $this->payment($this->business, 5_000);
        $this->assertRefused('WALLET_CROSS_TENANT_REFERENCE', fn () => $this->wallet->creditVerifiedPayment($other->id, $payment));

        // The same idempotency key and order id are independent per restaurant.
        $this->fundBusiness($other, 9_000, 'other-credit');
        $this->wallet->reserve($other->id, 500, 'restaurant_order', 'order-1', 'r-1');

        $this->assertSame(['balance_minor' => 10_000, 'reserved_minor' => 4_000], $this->pick($this->wallet->summary($this->business->id)));
        $this->assertSame(['balance_minor' => 9_000, 'reserved_minor' => 500], $this->pick($this->wallet->summary($other->id)));
        $this->assertSame(2, BusinessWallet::withoutGlobalScopes()->count());
    }

    // ---- order lifecycle (pricing version driven) ---------------------------------------------------------------

    public function test_a_hold_uses_the_pricing_version_percentage_and_cap_and_matches_what_billing_charges(): void
    {
        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(100_000);

        // PKR 1,000 order: 3% = PKR 30 (3,000 paisa), under the PKR 75 cap.
        $small = $this->order($this->business, 1_000, 'confirmed');
        $this->assertSame(3_000, $lifecycle->reservationAmountFor($small));
        // PKR 5,000 order: 3% = PKR 150, held at the PKR 75 cap.
        $big = $this->order($this->business, 5_000, 'confirmed');
        $this->assertSame(7_500, $lifecycle->reservationAmountFor($big));

        $held = $lifecycle->reserveForOrder($big);
        $this->assertSame(7_500, $held['wallet']['reserved_minor']);
        // Asking again is the same hold, not a second one.
        $this->assertTrue($lifecycle->reserveForOrder($big)['replayed']);

        // Completing the order: the billing entry charges the same figure, and the wallet debits exactly that.
        $big->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process($big->id);
        $this->assertSame(7_500, $entry->fee_amount_minor);
        $this->assertSame($entry->fee_amount_minor, $lifecycle->reservationAmountFor($big->fresh('items')));

        $settled = $lifecycle->settleForOrder($big->fresh(), $entry);
        $this->assertSame(92_500, $settled['wallet']['balance_minor']);
        $this->assertSame(0, $settled['wallet']['reserved_minor']);
        $this->assertTrue($this->wallet->orderSettledByWallet($this->business->id, (string) $big->id));
        $this->assertTrue($lifecycle->settleForOrder($big->fresh(), $entry)['replayed']);

        // A later refund undoes the debit, once.
        $lifecycle->reverseSettlement($big->fresh(), 'Customer refunded');
        $this->assertSame(100_000, $this->wallet->summary($this->business->id)['balance_minor']);
        $this->assertFalse($this->wallet->orderSettledByWallet($this->business->id, (string) $big->id));
    }

    public function test_a_cancelled_open_order_gives_its_hold_back_and_other_states_are_refused(): void
    {
        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(100_000);
        $order = $this->order($this->business, 2_000, 'confirmed');
        $lifecycle->reserveForOrder($order);

        $this->assertRefused('WALLET_ORDER_NOT_CANCELLED', fn () => $lifecycle->releaseForOrder($order));
        $this->assertRefused('WALLET_ORDER_NOT_COMPLETED', fn () => $lifecycle->settleForOrder($order, $this->fakeEntry($order)));

        $order->update(['status' => 'cancelled']);
        $result = $lifecycle->releaseForOrder($order->fresh());

        $this->assertSame(0, $result['wallet']['reserved_minor']);
        $this->assertSame(100_000, $result['wallet']['balance_minor']);
        $this->assertRefused('WALLET_ORDER_NOT_OPEN', fn () => $lifecycle->reserveForOrder($order->fresh()));
    }

    public function test_nothing_is_held_without_pricing_or_when_the_fee_is_zero_and_an_unfunded_order_is_refused(): void
    {
        $lifecycle = app(WalletOrderLifecycle::class);
        $noPricing = $this->order($this->business, 1_000, 'confirmed');
        $this->assertNull($lifecycle->reservationAmountFor($noPricing));
        $this->assertNull($lifecycle->reserveForOrder($noPricing));

        $trial = $this->makeBusiness('trial');
        $this->pricing($trial, rate: 0, maxFeeMinor: 7_500);
        $this->assertNull($lifecycle->reserveForOrder($this->order($trial, 1_000, 'confirmed')));

        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $this->expectException(WalletInsufficientFundsException::class);
        $lifecycle->reserveForOrder($this->order($this->business, 1_000, 'confirmed'));
    }

    public function test_an_order_belonging_to_another_restaurant_cannot_be_charged_with_a_foreign_entry(): void
    {
        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $order = $this->order($this->business, 1_000, 'completed');
        $entry = app(CommercialOrderBillingService::class)->process($order->id);

        $other = $this->makeBusiness('foreign');
        $this->pricing($other, rate: 300, maxFeeMinor: 7_500);
        $foreignOrder = $this->order($other, 1_000, 'completed');

        $this->assertRefused('WALLET_CROSS_TENANT_REFERENCE', fn () => $lifecycle->settleForOrder($foreignOrder, $entry));
    }

    public function test_an_order_already_on_a_weekly_statement_is_never_also_charged_to_the_wallet(): void
    {
        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(100_000);
        $order = $this->order($this->business, 1_000, 'confirmed');
        $lifecycle->reserveForOrder($order);
        $order->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process($order->id);

        DB::table('business_billing_statement_items')->insert([
            'id' => (string) Str::uuid(), 'business_billing_statement_id' => $this->statement($this->business),
            'order_billing_entry_id' => $entry->id, 'business_id' => $this->business->id, 'restaurant_order_id' => $order->id,
            'order_number_snapshot' => $order->order_number, 'eligible_value_minor' => 100_000, 'fee_amount_minor' => 3_000, 'currency' => 'PKR',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertRefused('WALLET_ORDER_ON_STATEMENT', fn () => $lifecycle->settleForOrder($order->fresh(), $entry));
        $this->assertSame(3_000, $this->wallet->summary($this->business->id)['reserved_minor']);
        $this->assertSame(100_000, $this->wallet->summary($this->business->id)['balance_minor']);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function statement(Business $business): string
    {
        $id = (string) Str::uuid();
        DB::table('business_billing_statements')->insert([
            'id' => $id, 'business_id' => $business->id, 'statement_number' => 'WAL-'.uniqid(), 'period_start' => now()->subWeek(),
            'period_end' => now(), 'currency' => 'PKR', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function assertRefused(string $code, callable $action): void
    {
        try {
            $action();
        } catch (CommercialAccountingException $exception) {
            $this->assertStringStartsWith($code, $exception->getMessage());

            return;
        }

        $this->fail("Expected {$code} to be refused.");
    }

    /** @return array{balance_minor: int, reserved_minor: int} */
    private function pick(array $summary): array
    {
        return ['balance_minor' => $summary['balance_minor'], 'reserved_minor' => $summary['reserved_minor']];
    }

    private function fund(int $amountMinor): WalletTransaction
    {
        return $this->fundBusiness($this->business, $amountMinor, 'credit-main');
    }

    private function fundBusiness(Business $business, int $amountMinor, string $reference): WalletTransaction
    {
        $payment = $this->payment($business, $amountMinor, ['external_reference' => $reference]);

        return $this->wallet->creditVerifiedPayment($business->id, $payment)['transaction'];
    }

    private function makeBusiness(string $suffix): Business
    {
        return Business::create([
            'name' => 'Wallet '.$suffix.' '.uniqid(), 'slug' => 'wallet-'.$suffix.'-'.uniqid(), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function payment(Business $business, int $amountMinor, array $overrides = []): CommercialPayment
    {
        return CommercialPayment::withoutGlobalScopes()->create(array_merge([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'external_reference' => 'ref-'.uniqid(), 'status' => CommercialPayment::STATUS_VERIFIED, 'submitted_at' => now()->subHour(),
            'submitted_by_type' => 'user', 'submitted_by_id' => (string) $this->superadmin->id, 'verified_at' => now(),
            'verified_by_type' => 'user', 'verified_by_id' => (string) $this->superadmin->id, 'idempotency_key' => 'pay-'.uniqid(),
        ], $overrides));
    }

    private function pricing(Business $business, int $rate, ?int $maxFeeMinor): void
    {
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => $rate, 'maximum_fee_minor' => $maxFeeMinor,
            'billable_sources' => ['web', 'table_qr', 'whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order',
            'currency' => 'PKR', 'effective_from' => now()->subDays(2),
        ]);
    }

    private function order(Business $business, int $itemsPkr, string $status): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Wallet Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $amount = number_format($itemsPkr, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'WAL-'.uniqid(), 'customer_id' => $customer->id,
            'status' => $status, 'fulfillment_type' => 'delivery', 'subtotal' => $amount, 'delivery_fee' => '0.00',
            'discount' => '0.00', 'total' => $amount, 'payment_method' => 'cod', 'payment_status' => 'pending',
            'source' => 'web', 'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => $status === 'completed' ? now() : null,
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => $amount, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $amount]);

        return $order->fresh('items');
    }

    private function fakeEntry(RestaurantOrder $order): OrderBillingEntry
    {
        return new OrderBillingEntry(['business_id' => $order->business_id, 'restaurant_order_id' => $order->id, 'billing_status' => 'charged', 'fee_amount_minor' => 1]);
    }
}
