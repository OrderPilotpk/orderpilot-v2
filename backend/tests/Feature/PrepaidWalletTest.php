<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\CommercialBilling\Wallet\WalletFeeExceedsReservationException;
use App\Domain\CommercialBilling\Wallet\WalletInsufficientFundsException;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessWallet;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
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

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->wallet = app(WalletService::class);
        $this->business = $this->makeBusiness('main');
        $this->superadmin = User::factory()->create(['is_superadmin' => true]);
        $this->owner = User::factory()->create(['is_superadmin' => false]);
    }

    // ---- credits ------------------------------------------------------------------------------------------------

    public function test_a_verified_top_up_credits_the_wallet_with_a_complete_ledger_row(): void
    {
        $topUp = $this->topUp($this->business, 50_000);

        $result = $this->wallet->creditVerifiedTopUp($this->business->id, $topUp);

        $this->assertSame(50_000, $result['wallet']['balance_minor']);
        $this->assertSame(50_000, $result['wallet']['available_minor']);
        $tx = $result['transaction'];
        $this->assertSame('credit', $tx->type);
        $this->assertSame(50_000, $tx->amount_minor);
        $this->assertSame($this->business->id, $tx->business_id);
        $this->assertSame('wallet_topup', $tx->source_type);
        $this->assertSame((string) $topUp->id, $tx->source_id);
        $this->assertSame(50_000, $tx->balance_after_minor);
        $this->assertNotNull($tx->created_at);
        $this->assertSame((string) $this->superadmin->id, $tx->actor_id);
    }

    public function test_a_claim_that_no_independent_superadmin_verified_never_credits_the_wallet(): void
    {
        $pending = $this->topUp($this->business, 50_000, ['status' => WalletTopUp::STATUS_PENDING, 'verified_at' => null, 'verified_by_type' => null, 'verified_by_id' => null]);
        $this->assertRefused('WALLET_TOPUP_NOT_VERIFIED', fn () => $this->wallet->creditVerifiedTopUp($this->business->id, $pending));

        $rejected = $this->topUp($this->business, 50_000, ['status' => WalletTopUp::STATUS_REJECTED, 'reference_key' => null, 'proof_key' => null]);
        $this->assertRefused('WALLET_TOPUP_NOT_VERIFIED', fn () => $this->wallet->creditVerifiedTopUp($this->business->id, $rejected));

        $notAdmin = User::factory()->create(['is_superadmin' => false]);
        $verifiedByOwner = $this->topUp($this->business, 50_000, ['verified_by_id' => (string) $notAdmin->id]);
        $this->assertRefused('WALLET_TOPUP_NOT_VERIFIED', fn () => $this->wallet->creditVerifiedTopUp($this->business->id, $verifiedByOwner));

        $selfVerified = $this->topUp($this->business, 50_000, ['submitted_by_id' => (string) $this->superadmin->id]);
        $this->assertRefused('WALLET_TOPUP_SELF_VERIFIED', fn () => $this->wallet->creditVerifiedTopUp($this->business->id, $selfVerified));

        $this->assertSame(0, $this->wallet->summary($this->business->id)['balance_minor']);
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->count());
    }

    public function test_crediting_the_same_top_up_twice_records_one_credit(): void
    {
        $topUp = $this->topUp($this->business, 50_000);

        $first = $this->wallet->creditVerifiedTopUp($this->business->id, $topUp);
        $second = $this->wallet->creditVerifiedTopUp($this->business->id, $topUp);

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

    public function test_a_fee_larger_than_the_hold_is_refused_and_never_touches_funds_held_for_other_orders(): void
    {
        $this->fund(1_000);
        $this->wallet->reserve($this->business->id, 600, 'restaurant_order', 'order-a', 'r-a');
        $this->wallet->reserve($this->business->id, 300, 'restaurant_order', 'order-b', 'r-b');

        try {
            $this->wallet->settle($this->business->id, 'restaurant_order', 'order-a', 700, 's-a');
            $this->fail('A fee above the hold must be refused.');
        } catch (WalletFeeExceedsReservationException $exception) {
            $this->assertSame(700, $exception->feeMinor);
            $this->assertSame(600, $exception->heldMinor);
        }

        // Nothing moved: order B's 300 is still held, the balance is whole, and A can still be settled correctly.
        $summary = $this->wallet->summary($this->business->id);
        $this->assertSame(1_000, $summary['balance_minor']);
        $this->assertSame(900, $summary['reserved_minor']);
        $this->assertSame(100, $summary['available_minor']);
        $this->assertSame('active', WalletReservation::withoutGlobalScopes()->where('source_id', 'order-a')->value('status'));
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('type', 'debit')->count());

        $this->assertSame(400, $this->wallet->settle($this->business->id, 'restaurant_order', 'order-a', 600, 's-a-ok')['wallet']['balance_minor']);
    }

    public function test_a_hold_can_grow_only_into_available_funds_and_is_recorded_as_an_adjustment(): void
    {
        $this->fund(1_000);
        $this->wallet->reserve($this->business->id, 600, 'restaurant_order', 'order-a', 'r-a');
        $this->wallet->reserve($this->business->id, 300, 'restaurant_order', 'order-b', 'r-b');

        // Only 100 is free: growing A by 100 works, by 101 does not.
        $this->assertRefusedWith(WalletInsufficientFundsException::class, fn () => $this->wallet->resize($this->business->id, 'restaurant_order', 'order-a', 701, 'grow-a-1'));
        $grown = $this->wallet->resize($this->business->id, 'restaurant_order', 'order-a', 700, 'grow-a-2');

        $this->assertSame(1_000, $grown['wallet']['reserved_minor']);
        $this->assertSame(0, $grown['wallet']['available_minor']);
        $this->assertSame('reservation_adjustment', $grown['transaction']->type);
        $this->assertSame(1, $grown['transaction']->revision);
        $this->assertSame(100, $grown['transaction']->reserved_delta_minor);
        $this->assertSame(600, $grown['transaction']->metadata['previous_amount_minor']);
        $this->assertTrue($this->wallet->resize($this->business->id, 'restaurant_order', 'order-a', 700, 'grow-a-2')['replayed']);
        $this->assertRefused('WALLET_RESIZE_UNCHANGED', fn () => $this->wallet->resize($this->business->id, 'restaurant_order', 'order-a', 700, 'grow-a-3'));

        // Shrinking frees funds, and the settlement is then bounded by the new hold.
        $this->wallet->resize($this->business->id, 'restaurant_order', 'order-a', 200, 'shrink-a');
        $this->assertSame(500, $this->wallet->summary($this->business->id)['reserved_minor']);
        $this->assertRefusedWith(WalletFeeExceedsReservationException::class, fn () => $this->wallet->settle($this->business->id, 'restaurant_order', 'order-a', 201, 's-a'));
        $this->assertTrue($this->wallet->verifyIntegrity($this->business->id)['ok']);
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
        $this->assertRefused('WALLET_AMOUNT_INVALID', fn () => $this->wallet->reserve($this->business->id, -5, 'restaurant_order', 'o', 'k'));
        $this->assertRefused('WALLET_AMOUNT_INVALID', fn () => $this->wallet->resize($this->business->id, 'restaurant_order', 'o', -1, 'k'));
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

    public function test_a_reversed_top_up_undoes_its_wallet_credit_once(): void
    {
        $topUp = $this->topUp($this->business, 20_000);
        $this->wallet->creditVerifiedTopUp($this->business->id, $topUp);

        $result = $this->wallet->reverseTopUpCredit($this->business->id, $topUp, 'Bank recall', (string) $this->superadmin->id);
        $replay = $this->wallet->reverseTopUpCredit($this->business->id, $topUp, 'Bank recall', (string) $this->superadmin->id);

        $this->assertSame(0, $result['wallet']['balance_minor']);
        $this->assertSame('Bank recall', $result['transaction']->reason);
        $this->assertTrue($replay['replayed']);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('type', 'reversal')->count());

        $never = $this->topUp($this->business, 9_000);
        $this->assertRefused('WALLET_TRANSACTION_NOT_FOUND', fn () => $this->wallet->reverseTopUpCredit($this->business->id, $never, 'Never credited', null));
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

        // A top-up of one restaurant cannot fund another's wallet.
        $topUp = $this->topUp($this->business, 5_000);
        $this->assertRefused('WALLET_CROSS_TENANT_REFERENCE', fn () => $this->wallet->creditVerifiedTopUp($other->id, $topUp));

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
        $this->assertTrue($this->wallet->orderIsChargedToWallet($this->business->id, (string) $big->id));
        $this->assertTrue($lifecycle->settleForOrder($big->fresh(), $entry)['replayed']);

        // A later refund undoes the debit, once.
        $lifecycle->reverseSettlement($big->fresh(), 'Customer refunded');
        $this->assertSame(100_000, $this->wallet->summary($this->business->id)['balance_minor']);
        // No longer charged to the wallet, but still on the wallet path: a statement must never pick it up.
        $this->assertFalse($this->wallet->orderIsChargedToWallet($this->business->id, (string) $big->id));
        $this->assertTrue($this->wallet->orderIsOnWalletPath($this->business->id, (string) $big->id));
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
        // The released order keeps its record (asking again returns it); a cancelled order that never held funds is refused.
        $this->assertTrue($lifecycle->reserveForOrder($order->fresh())['replayed']);
        $neverHeld = $this->order($this->business, 1_000, 'cancelled');
        $this->assertRefused('WALLET_ORDER_NOT_OPEN', fn () => $lifecycle->reserveForOrder($neverHeld));
    }

    public function test_nothing_is_held_without_pricing_or_when_the_fee_is_zero_and_an_unfunded_order_is_refused(): void
    {
        $lifecycle = app(WalletOrderLifecycle::class);
        // A prepaid restaurant is never unpriced (the PAYG terms apply on demand), but a QR or web order is not billed by them.
        $qrOrder = $this->order($this->business, 1_000, 'confirmed', 'web');
        $this->assertNull($lifecycle->reservationAmountFor($qrOrder));
        $this->assertNull($lifecycle->reserveForOrder($qrOrder));

        // A zero fee holds no money but still pins the pricing version, so a trial order stays free.
        $trial = $this->makeBusiness('trial');
        $this->pricing($trial, rate: 0, maxFeeMinor: 7_500);
        $pinned = $lifecycle->reserveForOrder($this->order($trial, 1_000, 'confirmed'));
        $this->assertSame(0, $pinned['reservation']->amount_minor);
        $this->assertNotNull($pinned['reservation']->pricing_version_id);
        $this->assertSame(0, $this->wallet->summary($trial->id)['reserved_minor']);

        $unfunded = $this->makeBusiness('unfunded');
        $this->pricing($unfunded, rate: 300, maxFeeMinor: 7_500);
        $this->expectException(WalletInsufficientFundsException::class);
        $lifecycle->reserveForOrder($this->order($unfunded, 1_000, 'confirmed'));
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
        // A fee record that is charged but not yet taken from the wallet (built directly: billing normally takes it in the same step).
        $entry = OrderBillingEntry::withoutGlobalScopes()->create([
            'business_id' => $this->business->id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'whatsapp_ai',
            'pricing_version_id' => WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('pricing_version_id'),
            'order_value_minor' => 100_000, 'eligible_value_minor' => 100_000, 'billing_model_snapshot' => 'percentage', 'rate_snapshot_basis_points' => 300,
            'fee_amount_minor' => 3_000, 'currency' => 'PKR', 'billing_status' => 'charged', 'calculation_breakdown' => [], 'calculated_at' => now(), 'finalized_at' => now(),
        ]);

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

    // ---- pricing is fixed at acceptance ---------------------------------------------------------------------------

    public function test_a_pricing_change_while_an_order_is_open_does_not_change_that_orders_fee(): void
    {
        $v1 = $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(100_000);
        $accepted = $this->order($this->business, 1_000, 'confirmed');
        $hold = $lifecycle->reserveForOrder($accepted);
        $this->assertSame(3_000, $hold['reservation']->amount_minor);
        $this->assertSame((string) $v1->id, (string) $hold['reservation']->pricing_version_id);

        // The SuperAdmin raises the rate to 5% while the order is open.
        $v2 = app(CommercialPricingVersionService::class)->supersede($this->business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 500, 'maximum_fee_minor' => 7_500,
            'billable_sources' => ['web', 'table_qr', 'whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order',
            'currency' => 'PKR', 'effective_from' => now()->subMinute(),
        ], 'Rate change');

        $accepted->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process($accepted->id);

        // The accepted order is still priced at 3% by its own version, and the wallet debits exactly that.
        $this->assertSame(3_000, $entry->fee_amount_minor);
        $this->assertSame((string) $v1->id, (string) $entry->pricing_version_id);
        $this->assertSame(3_000, $lifecycle->settleForOrder($accepted->fresh(), $entry)['transaction']->amount_minor);

        // A weekly restaurant's order (no hold) completed now is priced exactly as before: at completion, with its own 5% version.
        $weekly = $this->makeBusiness('weekly-pricing', prepaid: false);
        $weeklyVersion = app(CommercialPricingVersionService::class)->create($weekly->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 500, 'maximum_fee_minor' => 7_500,
            'billable_sources' => ['web', 'table_qr', 'whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR',
            'effective_from' => now()->subDay(),
        ]);
        $legacyEntry = app(CommercialOrderBillingService::class)->process($this->order($weekly, 1_000, 'completed')->id);
        $this->assertSame(5_000, $legacyEntry->fee_amount_minor);
        $this->assertSame((string) $weeklyVersion->id, (string) $legacyEntry->pricing_version_id);

        // An order accepted after the change is pinned to the new version.
        $later = $this->order($this->business, 1_000, 'confirmed');
        $this->assertSame((string) $v2->id, (string) $lifecycle->reserveForOrder($later)['reservation']->pricing_version_id);
        $this->assertSame(5_000, $lifecycle->reservationAmountFor($later));
    }

    public function test_the_trial_to_paid_boundary_follows_the_version_in_force_at_acceptance(): void
    {
        $service = app(CommercialPricingVersionService::class);
        $shape = [
            'billing_model' => 'percentage', 'maximum_fee_minor' => 7_500, 'billable_sources' => ['web', 'table_qr', 'whatsapp_ai'],
            'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR',
        ];
        $trialEnds = now()->addDay();
        $trial = $service->create($this->business->id, $shape + ['rate_basis_points' => 0, 'effective_from' => now()->subDays(10), 'effective_until' => $trialEnds]);
        $paid = $service->create($this->business->id, $shape + ['rate_basis_points' => 300, 'effective_from' => $trialEnds]);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(100_000);

        // Accepted during the trial, completed after it ended: still free, because its version was fixed at acceptance.
        $trialOrder = $this->order($this->business, 1_000, 'confirmed');
        $hold = $lifecycle->reserveForOrder($trialOrder);
        $this->assertSame(0, $hold['reservation']->amount_minor);
        $this->assertSame((string) $trial->id, (string) $hold['reservation']->pricing_version_id);

        $this->travel(2)->days();
        $trialOrder->update(['status' => 'completed', 'completed_at' => now()]);
        $trialEntry = app(CommercialOrderBillingService::class)->process($trialOrder->id);
        $this->assertSame(0, $trialEntry->fee_amount_minor);
        $this->assertSame((string) $trial->id, (string) $trialEntry->pricing_version_id);
        $this->assertSame(0, $lifecycle->settleForOrder($trialOrder->fresh(), $trialEntry)['transaction']->amount_minor);
        $this->assertSame(100_000, $this->wallet->summary($this->business->id)['balance_minor']);

        // Accepted after the trial: priced at the paid rate, held and charged at 3%.
        $paidOrder = $this->order($this->business, 1_000, 'confirmed');
        $paidHold = $lifecycle->reserveForOrder($paidOrder);
        $this->assertSame(3_000, $paidHold['reservation']->amount_minor);
        $this->assertSame((string) $paid->id, (string) $paidHold['reservation']->pricing_version_id);

        // A weekly restaurant's order completed after the boundary is still priced at completion, as before.
        $weekly = $this->makeBusiness('weekly-boundary', prepaid: false);
        $this->pricing($weekly, rate: 300, maxFeeMinor: 7_500);
        $this->assertSame(3_000, app(CommercialOrderBillingService::class)->process($this->order($weekly, 1_000, 'completed')->id)->fee_amount_minor);
    }

    public function test_an_order_whose_value_changes_after_the_hold_is_re_priced_with_the_same_version(): void
    {
        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(10_000);
        $order = $this->order($this->business, 1_000, 'confirmed');
        $this->assertSame(3_000, $lifecycle->reserveForOrder($order)['reservation']->amount_minor);
        $this->assertNull($lifecycle->syncReservationForOrder($order));

        // The customer adds items: PKR 1,000 becomes PKR 2,000, so the fee becomes 6,000 and the hold grows with it.
        $this->changeOrderValue($order, 2_000);
        $grown = $lifecycle->syncReservationForOrder($order->fresh());
        $this->assertSame(6_000, $grown['reservation']->amount_minor);
        $this->assertSame(6_000, $grown['wallet']['reserved_minor']);
        $this->assertNull($lifecycle->syncReservationForOrder($order->fresh()));

        // Back down to PKR 500: the hold shrinks and the difference is free again.
        $this->changeOrderValue($order, 500);
        $this->assertSame(1_500, $lifecycle->syncReservationForOrder($order->fresh())['reservation']->amount_minor);
        $this->assertSame(8_500, $this->wallet->summary($this->business->id)['available_minor']);

        // Another order now holds 6,000, so only 2,500 is free. A growth the wallet cannot cover is refused and the
        // hold stays as it was (the fee is capped at 7,500, so the hold would have to grow by 6,000).
        $lifecycle->reserveForOrder($this->order($this->business, 2_000, 'confirmed'));
        $this->changeOrderValue($order, 20_000);
        $this->assertRefusedWith(WalletInsufficientFundsException::class, fn () => $lifecycle->syncReservationForOrder($order->fresh()));
        $this->assertSame(7_500, $this->wallet->summary($this->business->id)['reserved_minor']);
        $this->assertSame(1_500, WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('amount_minor'));
        $this->assertTrue($this->wallet->verifyIntegrity($this->business->id)['ok']);
    }

    public function test_completing_an_order_that_grew_brings_its_hold_up_first_and_is_refused_whole_if_the_wallet_cannot_cover_it(): void
    {
        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(10_000);
        $order = $this->order($this->business, 1_000, 'confirmed');
        $lifecycle->reserveForOrder($order);
        $other = $this->order($this->business, 1_000, 'confirmed');
        $lifecycle->reserveForOrder($other);

        // The order grows to PKR 20,000 (fee capped at 7,500) without anyone resizing the hold. Only 4,000 is free, so the extra
        // 4,500 cannot be held: billing is refused WHOLE (no fee record, no debit, the other order's hold untouched).
        $this->changeOrderValue($order, 20_000);
        $order->update(['status' => 'completed', 'completed_at' => now()]);
        $this->assertRefusedWith(WalletInsufficientFundsException::class, fn () => app(CommercialOrderBillingService::class)->process($order->id));

        $summary = $this->wallet->summary($this->business->id);
        $this->assertSame([10_000, 6_000], [$summary['balance_minor'], $summary['reserved_minor']]);
        $this->assertSame(0, OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->count());
        $this->assertTrue($this->wallet->verifyIntegrity($this->business->id)['ok']);

        // Once the wallet is topped up, the same order is billed in one step: hold grown, fee recorded, debit made.
        $this->fund(10_000);
        $entry = app(CommercialOrderBillingService::class)->process($order->id);
        $this->assertSame(7_500, $entry->fee_amount_minor);
        $this->assertSame(12_500, $this->wallet->summary($this->business->id)['balance_minor']);
        $this->assertSame(3_000, $this->wallet->summary($this->business->id)['reserved_minor']); // only the other order's hold remains
    }

    public function test_a_refunded_wallet_order_is_never_on_a_statement_and_a_prepaid_restaurant_gets_no_statements_at_all(): void
    {
        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(100_000);

        $prepaid = $this->order($this->business, 1_000, 'confirmed');
        $lifecycle->reserveForOrder($prepaid);
        $prepaid->update(['status' => 'completed', 'completed_at' => now()]);
        $prepaidEntry = app(CommercialOrderBillingService::class)->process($prepaid->id);
        $lifecycle->settleForOrder($prepaid->fresh(), $prepaidEntry);
        $lifecycle->reverseSettlement($prepaid->fresh(), 'Customer refunded');
        $this->assertFalse($this->wallet->orderIsChargedToWallet($this->business->id, (string) $prepaid->id));

        $start = now()->startOfDay();
        $statements = app(CommercialStatementService::class);
        // The restaurant is prepaid: no statement is generated for it, so the refunded order cannot be owed again.
        $this->assertRefused('COMMERCIAL_PAYG_NO_STATEMENTS', fn () => $statements->generateDraft($this->business->id, $start, $start->copy()->addDay()));
        $this->assertSame(0, DB::table('business_billing_statements')->where('business_id', $this->business->id)->count());

        // A weekly-billed restaurant is unaffected: its order is on its statement exactly as before.
        $legacy = $this->makeBusiness('legacy-statement', prepaid: false);
        $this->pricing($legacy, rate: 300, maxFeeMinor: 7_500);
        $legacyOrder = $this->order($legacy, 1_000, 'completed');
        app(CommercialOrderBillingService::class)->process($legacyOrder->id);
        $draft = $statements->generateDraft($legacy->id, $start, $start->copy()->addDay());
        $this->assertSame(1, $draft->billable_orders);
        $this->assertSame(3_000, $draft->gross_fee_minor);
    }

    public function test_a_cancelled_order_releases_once_and_repeated_calls_stay_idempotent(): void
    {
        $this->pricing($this->business, rate: 300, maxFeeMinor: 7_500);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->fund(10_000);
        $order = $this->order($this->business, 1_000, 'confirmed');
        $first = $lifecycle->reserveForOrder($order);
        $again = $lifecycle->reserveForOrder($order);
        $this->assertTrue($again['replayed']);
        $this->assertSame($first['transaction']->id, $again['transaction']->id);

        $order->update(['status' => 'cancelled']);
        $lifecycle->releaseForOrder($order->fresh());
        $this->assertTrue($lifecycle->releaseForOrder($order->fresh())['replayed']);

        $summary = $this->wallet->summary($this->business->id);
        $this->assertSame(10_000, $summary['balance_minor']);
        $this->assertSame(0, $summary['reserved_minor']);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('type', 'release')->count());
        // After a release the order still counts as wallet-path, and re-pricing it is not possible.
        $this->assertTrue($this->wallet->orderIsOnWalletPath($this->business->id, (string) $order->id));
        $this->assertRefused('WALLET_RESERVATION_NOT_FOUND', fn () => $lifecycle->syncReservationForOrder($order->fresh()));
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

    /** @param class-string<\Throwable> $class */
    private function assertRefusedWith(string $class, callable $action): void
    {
        try {
            $action();
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($class, $exception);

            return;
        }

        $this->fail("Expected {$class}.");
    }

    private function changeOrderValue(RestaurantOrder $order, int $itemsPkr): void
    {
        $amount = number_format($itemsPkr, 2, '.', '');
        RestaurantOrderItem::where('restaurant_order_id', $order->id)->update(['unit_price' => $amount, 'line_total' => $amount]);
        RestaurantOrder::withoutGlobalScopes()->whereKey($order->id)->update(['subtotal' => $amount, 'total' => $amount]);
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
        $topUp = $this->topUp($business, $amountMinor, ['reference' => $reference]);

        return $this->wallet->creditVerifiedTopUp($business->id, $topUp)['transaction'];
    }

    private function makeBusiness(string $suffix, bool $prepaid = true): Business
    {
        $business = Business::create([
            'name' => 'Wallet '.$suffix.' '.uniqid(), 'slug' => 'wallet-'.$suffix.'-'.uniqid(), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        if ($prepaid) {
            app(BillingModeService::class)->assignToNewBusiness($business);
        }

        return $business;
    }

    /** A top-up that a SuperAdmin verified (built directly, so these tests exercise the wallet only). @param array<string, mixed> $overrides */
    private function topUp(Business $business, int $amountMinor, array $overrides = []): WalletTopUp
    {
        $unique = uniqid();

        return WalletTopUp::withoutGlobalScopes()->create(array_merge([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED,
            'idempotency_key' => 'topup-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
            'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
            'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $this->owner->id,
            'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->superadmin->id,
        ], $overrides));
    }

    private function pricing(Business $business, int $rate, ?int $maxFeeMinor): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => $rate, 'maximum_fee_minor' => $maxFeeMinor,
            'billable_sources' => ['web', 'table_qr', 'whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order',
            'currency' => 'PKR', 'effective_from' => now()->subDays(2),
        ]);
    }

    private function order(Business $business, int $itemsPkr, string $status, string $source = 'whatsapp_ai'): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Wallet Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $amount = number_format($itemsPkr, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'WAL-'.uniqid(), 'customer_id' => $customer->id,
            'status' => $status, 'fulfillment_type' => 'delivery', 'subtotal' => $amount, 'delivery_fee' => '0.00',
            'discount' => '0.00', 'total' => $amount, 'payment_method' => 'cod', 'payment_status' => 'pending',
            'source' => $source, 'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => $status === 'completed' ? now() : null,
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => $amount, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $amount]);

        return $order->fresh('items');
    }

    private function fakeEntry(RestaurantOrder $order): OrderBillingEntry
    {
        return new OrderBillingEntry(['business_id' => $order->business_id, 'restaurant_order_id' => $order->id, 'billing_status' => 'charged', 'fee_amount_minor' => 1]);
    }
}
