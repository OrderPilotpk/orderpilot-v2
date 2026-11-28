<?php

namespace Tests\Feature\Phase3;

use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Payg\PaygChannels;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\CommissionRefundService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessMember;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialPlatformPolicyAudit;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OrderBillingEntry;
use App\Models\PaygPricingSetting;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 3 (billing contract §7–§9, decisions D1/D2/D6, plan §5.3): the commission engine with the Phase 3 terms switched on
 * (COMMERCIAL_PAYG_COMMISSION_V2), order-specific admission, the SuperAdmin commission refund, and that nothing priced
 * before — capped launch prices, trial pins, legacy cohorts — is repriced.
 */
class CommissionAdmissionRefundTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private WalletService $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->wallet = app(WalletService::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- D2: the Phase 3 terms ---------------------------------------------------------------------------------------

    public function test_new_payg_prices_are_five_percent_of_the_discounted_items_with_no_cap(): void
    {
        $terms = app(PaygPricingSettingsService::class)->defaults();
        $this->assertSame([500, null, ['items']], [$terms->commissionBasisPoints, $terms->maxFeeMinor, $terms->eligibleComponents]);

        $paid = $this->paidVersion($this->prepaidRestaurant());
        $this->assertSame([500, null, ['items'], 'after_discount', ['whatsapp_ai'], PaygPricingResolver::SOURCE_GLOBAL], [
            (int) $paid->rate_basis_points, $paid->maximum_fee_minor, $paid->eligible_value_components, $paid->discount_treatment, $paid->billable_sources, $paid->pricing_source,
        ]);
    }

    public function test_pkr_2000_of_items_plus_pkr_200_delivery_is_charged_exactly_pkr_100(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->rawOrder($business, items: '2000.00', delivery: '200.00');

        app(WalletOrderLifecycle::class)->reserveForOrder($order);
        $this->assertSame(10_000, $this->holdOf($order), 'the hold is the exact fee: 5% of PKR 2,000, delivery not charged');
        $this->complete($order);

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
        $this->assertSame(['charged', 10_000, 200_000, 500], [$entry->billing_status, (int) $entry->fee_amount_minor, (int) $entry->eligible_value_minor, (int) $entry->rate_snapshot_basis_points]);
        $this->assertSame(10_000, (int) WalletTransaction::withoutGlobalScopes()->where('source_id', (string) $order->id)->where('type', 'debit')->value('amount_minor'));
        $this->assertSame(['balance_minor' => 40_000, 'reserved_minor' => 0], $this->pick($business));
    }

    public function test_a_large_order_is_charged_its_full_percentage_with_no_pkr_75_cap(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 300_000);
        $order = $this->rawOrder($business, items: '50000.00');

        app(WalletOrderLifecycle::class)->reserveForOrder($order);
        $this->complete($order);

        $this->assertSame(250_000, (int) OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->value('fee_amount_minor'), 'PKR 2,500, not PKR 75');
    }

    public function test_the_discount_is_applied_before_the_rate_and_the_fee_rounds_half_up(): void
    {
        $business = $this->prepaidRestaurant();
        $lifecycle = app(WalletOrderLifecycle::class);

        // PKR 1,999.99 items − PKR 100 discount = 189,999 paisa × 5% = 9,499.95 → 9,500. Delivery and taxes are not part of it.
        $this->assertSame(9_500, $lifecycle->reservationAmountFor($this->rawOrder($business, items: '1999.99', delivery: '150.00', discount: '100.00')));
        // 5% of 10 paisa = 0.5 → 1 (half up); 5% of 9 paisa = 0.45 → 0.
        $this->assertSame(1, $lifecycle->reservationAmountFor($this->rawOrder($business, items: '0.10')));
        $this->assertSame(0, $lifecycle->reservationAmountFor($this->rawOrder($business, items: '0.09')));
    }

    // ---- §5.3: order-specific admission --------------------------------------------------------------------------------

    public function test_an_order_the_wallet_cannot_cover_is_refused_alone_and_the_restaurant_stays_open(): void
    {
        $business = $this->prepaidRestaurant();
        $business->forceFill(['trial_ends_at' => now()->subDays(26), 'ai_enabled' => true, 'metadata' => array_merge((array) $business->metadata, ['ai_active' => true])])->save();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->fund($business, 5_000); // PKR 50

        $policy = app(BusinessAccessPolicy::class);
        $this->assertSame(1, $policy->admissionFloorMinor($business->fresh()), 'uncapped: any positive balance admits the bot; each order is checked exactly');
        $this->assertSame('PREPAID_FUNDED', $policy->status($business->fresh())['reason_code']);

        try {
            $this->placeOrder($business, 'Big Order', 2_000); // fee PKR 100 > PKR 50 available
            $this->fail('An order whose exact commission exceeds the available funds must be refused.');
        } catch (CommercialOrderRestrictedException $e) {
            $this->assertSame(CommercialOrderRestrictedException::SAFE_MESSAGE, $e->getMessage(), 'the customer is told nothing financial');
        }
        $this->assertSame(0, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'no order without its hold');
        $this->assertSame(['balance_minor' => 5_000, 'reserved_minor' => 0], $this->pick($business));

        $small = $this->orderFrom($this->placeOrder($business, 'Small Order', 500)); // fee PKR 25 fits
        $this->assertSame(2_500, $this->holdOf($small));

        // Only that order was refused: the restaurant's dashboard, billing and AI are untouched.
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/wallet')->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.businesses.0.access.reason_code', 'PREPAID_FUNDED');
        $this->assertTrue($business->fresh()->isAiEnabled());
    }

    /** The admission floor (contract C-6) for every kind of price; never a synthetic PHP_INT_MAX. */
    public function test_the_admission_floor_of_each_kind_of_price(): void
    {
        $policy = app(BusinessAccessPolicy::class);
        $cases = [
            'uncapped, no minimum (new terms)' => [null, null, 500, 1],
            'uncapped, PKR 5 minimum' => [null, 500, 500, 500],
            'capped at PKR 75, no minimum (launch terms): not the cap' => [7_500, null, 300, 1],
            'capped at PKR 75 with a PKR 5 minimum' => [7_500, 500, 300, 500],
            'a cap of 0 (cannot charge anything)' => [0, null, 300, 0],
            '0% with no minimum' => [null, null, 0, 0],
        ];
        foreach ($cases as $label => [$cap, $minimum, $rate, $floor]) {
            $business = $this->business();
            app(BillingModeService::class)->assignToNewBusiness($business);
            app(CommercialPricingVersionService::class)->create($business->id, [
                'rate_basis_points' => $rate, 'minimum_fee_minor' => $minimum, 'maximum_fee_minor' => $cap, 'billable_sources' => ['whatsapp_ai'],
                'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR',
                'effective_from' => now()->subDays(30), 'pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE,
            ]);
            $this->assertSame($floor, $policy->admissionFloorMinor($business->fresh()), $label);
        }
    }

    // ---- no silent repricing ---------------------------------------------------------------------------------------

    public function test_switching_the_new_terms_on_never_reprices_a_restaurant_that_already_has_a_price(): void
    {
        config(['commercial_billing.payg_commission_v2' => false]);
        $legacy = $this->prepaidRestaurant();
        $legacyPaid = $this->paidVersion($legacy);
        $this->assertSame([500, 10_000, ['items', 'delivery']], [(int) $legacyPaid->rate_basis_points, (int) $legacyPaid->maximum_fee_minor, $legacyPaid->eligible_value_components]);
        $versionsBefore = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $legacy->id)->count();

        config(['commercial_billing.payg_commission_v2' => true]); // activation
        $this->fund($legacy, 100_000);
        $order = $this->rawOrder($legacy, items: '5000.00', delivery: '200.00');
        app(WalletOrderLifecycle::class)->reserveForOrder($order);
        $this->complete($order);

        $this->assertSame(10_000, (int) OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->value('fee_amount_minor'), 'still 5% of items + delivery (PKR 260), capped at PKR 100; the new terms would be PKR 250 on items only');
        $this->assertSame($versionsBefore, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $legacy->id)->count(), 'no new version was written');
        $this->assertSame((string) $legacyPaid->id, (string) app(PaygPricingResolver::class)->versionForNewOrder($legacy->fresh(), now())->id);

        $new = $this->prepaidRestaurant();
        $this->assertSame([500, null], [(int) $this->paidVersion($new)->rate_basis_points, $this->paidVersion($new)->maximum_fee_minor], 'only restaurants priced from now on get the new terms');
    }

    public function test_saved_terms_record_their_basis_and_the_cap_can_be_removed_explicitly(): void
    {
        config(['commercial_billing.payg_commission_v2' => false]);
        $this->savePayg(['commission_basis_points' => 400, 'max_fee_minor' => 9_000, 'minimum_topup_minor' => 50_000])->assertOk();
        $this->assertSame([9_000, ['items', 'delivery']], [PaygPricingSetting::query()->where('version', 1)->value('max_fee_minor'), PaygPricingSetting::query()->where('version', 1)->first()->eligible_value_components]);

        config(['commercial_billing.payg_commission_v2' => true]);
        Carbon::setTestNow(now()->addMinute());
        $this->savePayg(['commission_basis_points' => 500, 'max_fee_minor' => null, 'minimum_topup_minor' => 50_000])->assertOk()
            ->assertJsonPath('data.current.max_fee_minor', null)->assertJsonPath('data.current.eligible_value_components', ['items'])->assertJsonPath('data.commission_v2_enabled', true);
        $this->savePayg(['commission_basis_points' => 500, 'minimum_topup_minor' => 50_000])->assertStatus(422); // the cap must be sent (null = none)
    }

    public function test_an_order_created_in_the_trial_keeps_zero_percent_when_completed_after_it(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 0);
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business, 'Trial Order', 2_000));
        $this->assertSame(0, $this->holdOf($order));

        Carbon::setTestNow('2026-12-20 12:00:00'); // after the 14-day trial
        $this->complete($order);

        $this->assertSame(0, (int) OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->value('fee_amount_minor'));
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 0], $this->pick($business));
    }

    public function test_qr_and_web_orders_stay_commission_free(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        foreach (['qr_menu', 'web'] as $source) {
            $order = $this->rawOrder($business, items: '5000.00', source: $source);
            $this->complete($order);
            $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('source_id', (string) $order->id)->whereIn('type', ['reservation', 'debit'])->sum('amount_minor'), $source);
            $this->assertSame(0, (int) OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->value('fee_amount_minor'), $source);
        }
        $this->assertSame(['balance_minor' => 50_000, 'reserved_minor' => 0], $this->pick($business));
        $this->assertSame(['whatsapp_ai'], PaygChannels::DEFAULT_BILLABLE);
    }

    // ---- D6: SuperAdmin full commission refund -------------------------------------------------------------------

    public function test_a_superadmin_refunds_the_full_commission_exactly_once_and_the_order_is_unchanged(): void
    {
        [$business, $order, $debit] = $this->chargedOrder();
        $body = ['reason_code' => 'incorrect_charge', 'reason' => 'Charged for a cancelled delivery', 'idempotency_key' => 'refund-key-0001'];

        $this->refund($business, $order, $body)->assertOk()
            ->assertJsonPath('data.refunded_minor', 10_000)->assertJsonPath('data.replayed', false)->assertJsonPath('data.wallet.balance_minor', 50_000);

        $reversal = WalletTransaction::withoutGlobalScopes()->where('reverses_transaction_id', $debit->id)->sole();
        $this->assertSame(['reversal', 10_000, (string) $this->admin->id], [$reversal->type, (int) $reversal->amount_minor, (string) $reversal->actor_id]);
        $this->assertStringContainsString('incorrect_charge', (string) $reversal->reason);
        $this->assertSame('completed', $order->fresh()->status, 'the order itself is not changed');
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', CommissionRefundService::AUDIT_ACTION)->sole();
        $this->assertSame([(string) $order->id, (string) $this->admin->id, 'Charged for a cancelled delivery', (string) $debit->id], [(string) $audit->auditable_id, (string) $audit->actor_id, $audit->reason, $audit->reference]);
        $this->assertSame(['debit_transaction_id' => (string) $debit->id, 'commission_minor' => 10_000, 'order_status' => 'completed'], $audit->old_values);
        $this->assertSame('incorrect_charge', $audit->new_values['reason_code']);

        $this->refund($business, $order, $body)->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.refunded_minor', 10_000);
        $this->refund($business, $order, ['idempotency_key' => 'refund-key-0002'] + $body)->assertStatus(409)->assertJsonPath('error.code', 'COMMISSION_ALREADY_REFUNDED');
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->count());
        $this->assertSame(['ok' => true, 'issues' => []], $this->wallet->verifyIntegrity($business->id));
    }

    public function test_only_a_superadmin_can_refund_and_only_a_real_charged_commission_of_that_restaurant(): void
    {
        [$business, $order] = $this->chargedOrder();
        $body = ['reason_code' => 'dispute_upheld', 'reason' => 'Customer dispute upheld', 'idempotency_key' => 'refund-key-1000'];

        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->actingAs($owner)->postJson($this->refundUrl($business, $order), $body)->assertStatus(403);

        $other = $this->prepaidRestaurant();
        $this->refund($other, $order, $body)->assertStatus(404)->assertJsonPath('error.code', 'COMMISSION_REFUND_ORDER_NOT_FOUND');
        $this->refund($business, $order, ['reason_code' => 'goodwill'] + $body)->assertStatus(422);
        $this->refund($business, $order, ['reason' => 'x'] + $body)->assertStatus(422);

        $open = $this->rawOrder($business, items: '1000.00');
        app(WalletOrderLifecycle::class)->reserveForOrder($open); // held, not charged
        $this->refund($business, $open, ['idempotency_key' => 'refund-key-1001'] + $body)->assertStatus(422)->assertJsonPath('error.code', 'COMMISSION_REFUND_NOT_ELIGIBLE');

        $this->refund($business, $order, $body)->assertOk();
        $this->refund($business, $open, $body)->assertStatus(409)->assertJsonPath('error.code', 'COMMISSION_REFUND_KEY_REUSED');
        $this->assertSame('confirmed', $open->fresh()->status);
    }

    public function test_a_zero_fee_trial_order_has_nothing_to_refund(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 0);
        $this->fund($business, 50_000);
        $order = $this->orderFrom($this->placeOrder($business, 'Free Trial Order', 2_000));
        $this->complete($order);

        $this->refund($business, $order, ['reason_code' => 'incorrect_charge', 'reason' => 'Nothing was charged', 'idempotency_key' => 'refund-key-2000'])
            ->assertStatus(422)->assertJsonPath('error.code', 'COMMISSION_REFUND_NOT_ELIGIBLE');
    }

    public function test_the_refund_audit_record_cannot_be_changed(): void
    {
        [$business, $order] = $this->chargedOrder();
        $this->refund($business, $order, ['reason_code' => 'duplicate_charge', 'reason' => 'Charged twice', 'idempotency_key' => 'refund-key-3000'])->assertOk();
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', CommissionRefundService::AUDIT_ACTION)->sole();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('COMMERCIAL_AUDIT_IMMUTABLE');
        $audit->update(['reason' => 'rewritten']);
    }

    public function test_finance_reporting_shows_the_refund_and_never_counts_it_as_earned(): void
    {
        [$business, $order] = $this->chargedOrder();
        $period = ['period_start' => '2026-12-01', 'period_end' => '2027-01-01'];
        $before = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/overview?'.http_build_query($period))->assertOk()->json('data');
        $this->assertSame([10_000, 0, 10_000], [$before['accrued_gross_fee']['minor'], $before['refunded_fee']['minor'], $before['accrued_net_fee']['minor']]);

        $this->refund($business, $order, ['reason_code' => 'administrative_correction', 'reason' => 'Wrong rate applied', 'idempotency_key' => 'refund-key-4000'])->assertOk();

        $after = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/overview?'.http_build_query($period))->assertOk()->json('data');
        $this->assertSame([10_000, 10_000, 0], [$after['accrued_gross_fee']['minor'], $after['refunded_fee']['minor'], $after['accrued_net_fee']['minor']]);
        $this->assertSame([0, 10_000], [$after['prepaid_wallet']['net_commissions_collected']['minor'], $after['prepaid_wallet']['commissions_refunded']['minor']]);
        $this->assertSame(50_000, $after['prepaid_wallet']['net_topups_received']['minor'], 'a refund is not a top-up');
    }

    // ---- Phase 3 review fixes ------------------------------------------------------------------------------------------

    /** Review P0: one idempotency key can refund at most one order per restaurant, whatever the order. */
    public function test_the_same_refund_key_can_never_refund_a_second_order_of_the_restaurant(): void
    {
        [$business, $first] = $this->chargedOrder();
        $this->fund($business, 50_000);
        $second = $this->chargeOrderIn($business, '1000.00'); // PKR 50 commission
        $body = ['reason_code' => 'incorrect_charge', 'reason' => 'Wrong order charged', 'idempotency_key' => 'shared-refund-key'];

        $this->refund($business, $first, $body)->assertOk()->assertJsonPath('data.replayed', false);
        $this->refund($business, $second, $body)->assertStatus(409)->assertJsonPath('error.code', 'COMMISSION_REFUND_KEY_REUSED');
        $this->refund($business, $first, $body)->assertOk()->assertJsonPath('data.replayed', true); // same-order retry still replays

        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->count());
        $this->assertFalse(WalletTransaction::withoutGlobalScopes()->where('type', 'reversal')->where('source_id', (string) $second->id)->exists());
    }

    /** Review P0 backstop: the database refuses a second refund audit row with the same key; no other audit row is constrained. */
    public function test_the_database_refuses_a_duplicate_refund_key_but_leaves_other_audit_records_alone(): void
    {
        $a = $this->business();
        $b = $this->business();
        $row = fn (Business $business, string $action, string $key) => CommercialAuditRecord::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'action' => $action, 'auditable_type' => 'test', 'auditable_id' => (string) Str::uuid(),
            'actor_type' => 'user', 'actor_id' => (string) $this->admin->id, 'idempotency_key' => $key,
        ]);

        $row($a, CommissionRefundService::AUDIT_ACTION, 'k-1');
        $row($b, CommissionRefundService::AUDIT_ACTION, 'k-1');          // another restaurant may use the same key
        $row($a, 'payg_pricing_changed', 'k-1');                          // other actions are not constrained
        $row($a, 'payg_pricing_changed', 'k-1');
        $row($a, CommissionRefundService::AUDIT_ACTION, 'k-2');

        $this->expectException(QueryException::class);
        $row($a, CommissionRefundService::AUDIT_ACTION, 'k-1');
    }

    /** Review P1: a restaurant on the capped launch terms with PKR 30 takes an order whose exact commission is PKR 16.65. */
    public function test_a_capped_restaurant_with_pkr_30_takes_an_order_whose_exact_fee_fits(): void
    {
        config(['commercial_billing.payg_commission_v2' => false]);
        $business = $this->prepaidRestaurant();
        $business->forceFill(['trial_ends_at' => now()->subDays(26), 'ai_enabled' => true, 'metadata' => array_merge((array) $business->metadata, ['ai_active' => true])])->save();
        $this->fund($business, 3_000);
        $policy = app(BusinessAccessPolicy::class);

        $this->assertSame(1, $policy->admissionFloorMinor($business->fresh()), 'the floor is the smallest fee, not the PKR 100 cap');
        $this->assertTrue($business->fresh()->isAiEnabled());
        $this->assertSame('PREPAID_FUNDED', $policy->status($business->fresh())['reason_code']);

        $fits = $this->orderFrom($this->placeOrder($business, 'Fits', 333)); // 5% of PKR 333 = PKR 16.65 = 1,665 paisa
        $this->assertSame(1_665, $this->holdOf($fits));
        try {
            $this->placeOrder($business, 'Too Big', 2_000); // 5% of PKR 2,000 = PKR 100 (the cap) > PKR 13.35 left
            $this->fail('An order whose exact fee exceeds what is left must be refused.');
        } catch (CommercialOrderRestrictedException) {
        }
        $this->assertSame(['balance_minor' => 3_000, 'reserved_minor' => 1_665], $this->pick($business));
        $this->assertSame(10_000, (int) $this->paidVersion($business)->maximum_fee_minor, 'the cap itself is the PKR 100 launch cap');
    }

    /** Review P1: a refund never edits the immutable billing entry; finance reads derive and show it next to the gross. */
    public function test_a_refunded_order_keeps_its_gross_entry_and_finance_reads_show_the_refund(): void
    {
        [$business, $order] = $this->chargedOrder();
        $kept = $this->chargeOrderIn($business, '1000.00');
        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
        $before = $entry->getAttributes();

        $this->refund($business, $order, ['reason_code' => 'dispute_upheld', 'reason' => 'Customer dispute upheld', 'idempotency_key' => 'refund-key-5000'])->assertOk();

        $this->assertSame($before, $entry->fresh()->getAttributes(), 'the billing entry is not changed by a refund');
        $period = http_build_query(['period_start' => '2026-11-01', 'period_end' => '2027-01-01']);
        $rows = collect($this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/orders?{$period}")->assertOk()->json('data'))->keyBy('order_number');

        $refunded = $rows[$order->order_number];
        $this->assertSame(['charged', 10_000, 10_000, 0], [$refunded['billing_status'], $refunded['fee']['minor'], $refunded['commission_refund']['refunded']['minor'], $refunded['net_fee']['minor']]);
        $this->assertNotNull($refunded['commission_refund']['refunded_at']);
        $notRefunded = $rows[$kept->order_number];
        $this->assertSame([null, 5_000, 5_000], [$notRefunded['commission_refund'], $notRefunded['fee']['minor'], $notRefunded['net_fee']['minor']]);

        $detail = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/orders/{$entry->id}")->assertOk()->json('data');
        $this->assertSame([10_000, 0], [$detail['commission_refund']['refunded']['minor'], $detail['net_fee']['minor']]);

        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $ownerRow = collect($this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson("/api/v1/billing/orders?{$period}")->assertOk()->json('data'))
            ->firstWhere('order_number', $order->order_number);
        $this->assertSame([10_000, 0], [$ownerRow['commission_refund']['refunded']['minor'], $ownerRow['net_fee']['minor']], 'the restaurant sees its own refund');
    }

    /** Review P1 (activation): switching the new terms on changes no saved terms and no restaurant priced from them. */
    public function test_switching_the_new_terms_on_does_not_change_saved_terms_or_their_restaurants(): void
    {
        config(['commercial_billing.payg_commission_v2' => false]);
        $business = $this->prepaidRestaurant();
        $this->savePayg(['commission_basis_points' => 400, 'max_fee_minor' => 9_000, 'minimum_topup_minor' => 50_000])->assertOk();
        $priced = app(PaygPricingResolver::class)->versionForNewOrder($business->fresh(), now()); // adopts the saved terms
        $this->assertSame([400, 9_000, ['items', 'delivery']], [(int) $priced->rate_basis_points, (int) $priced->maximum_fee_minor, $priced->eligible_value_components]);
        $versions = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count();

        config(['commercial_billing.payg_commission_v2' => true]);

        $terms = app(PaygPricingSettingsService::class)->effectiveAt(now());
        $this->assertSame([400, 9_000, ['items', 'delivery']], [$terms->commissionBasisPoints, $terms->maxFeeMinor, $terms->eligibleComponents], 'the saved row is read exactly as saved');
        $this->assertSame((string) $priced->id, (string) app(PaygPricingResolver::class)->versionForNewOrder($business->fresh(), now())->id);
        $this->assertSame($versions, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    /** Review P1 (activation): a global change that would move restaurants to the new basis or remove their cap needs exact confirmation. */
    public function test_a_global_change_moving_restaurants_to_the_new_basis_or_no_cap_needs_exact_confirmation(): void
    {
        config(['commercial_billing.payg_commission_v2' => false]);
        $onGlobal = $this->prepaidRestaurant();                    // launch terms: 5%, PKR 100, items + delivery
        $inTrial = $this->prepaidRestaurant(approvedDaysAgo: 2);    // its paid global price starts after the trial: counted too
        $override = $this->business();
        app(BillingModeService::class)->assignToNewBusiness($override);
        app(CommercialPricingVersionService::class)->create($override->id, [
            'rate_basis_points' => 250, 'maximum_fee_minor' => 5_000, 'billable_sources' => ['whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => now()->subDays(30), 'pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE,
        ]);
        config(['commercial_billing.payg_commission_v2' => true]);
        // 4.5%: with the switch on the built-in terms already are 5% / no cap / items, so saving those would be "unchanged".
        $values = ['commission_basis_points' => 450, 'max_fee_minor' => null, 'minimum_topup_minor' => 50_000];
        $rows = PaygPricingSetting::query()->count();

        $refused = $this->savePayg($values)->assertStatus(409)->assertJsonPath('error.code', 'PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED');
        $impact = $refused->json('error.details.impact');
        $this->assertSame([2, 2, 2, 2, true], [$impact['restaurants_on_global_terms'], $impact['affected_restaurants'], $impact['basis_change'], $impact['cap_removed'], $impact['requires_confirmation']], 'the override is never counted');
        $this->assertSame($rows, PaygPricingSetting::query()->count(), 'nothing saved');
        $this->actingAs($this->admin)->postJson('/api/v1/superadmin/commercial-billing/setup/payg-pricing/impact', ['max_fee_minor' => null])->assertOk()->assertJsonPath('data.affected_restaurants', 2);

        $this->savePayg($values + ['confirmed_affected_restaurants' => 1])->assertStatus(409); // a stale or wrong number never passes
        $this->savePayg($values + ['confirmed_affected_restaurants' => 2])->assertOk();

        $moved = app(PaygPricingResolver::class)->versionForNewOrder($onGlobal->fresh(), now());
        $this->assertSame([450, null, ['items']], [(int) $moved->rate_basis_points, $moved->maximum_fee_minor, $moved->eligible_value_components], 'confirmed: it moves at its next order');
        $this->assertSame(250, (int) app(CommercialPricingVersionService::class)->resolve($override->id, now())->rate_basis_points, 'an override never moves');
        $audit = CommercialPlatformPolicyAudit::query()->where('action', 'payg_pricing_changed')->latest('created_at')->firstOrFail();
        $this->assertSame(2, data_get($audit->new_values, 'impact.affected_restaurants'), 'the confirmed impact is audited with the change');
        $this->assertNotNull($inTrial);
    }

    /** Review P1 (activation): removing a cap needs confirmation even with the switch off; a rate-only change does not. */
    public function test_removing_a_cap_needs_confirmation_but_a_rate_change_on_the_same_basis_does_not(): void
    {
        config(['commercial_billing.payg_commission_v2' => false]);
        $this->prepaidRestaurant();

        $this->savePayg(['commission_basis_points' => 300, 'max_fee_minor' => null, 'minimum_topup_minor' => 50_000])
            ->assertStatus(409)->assertJsonPath('error.details.impact.cap_removed', 1)->assertJsonPath('error.details.impact.basis_change', 0);
        $this->savePayg(['commission_basis_points' => 350, 'max_fee_minor' => 7_500, 'minimum_topup_minor' => 50_000])->assertOk();
    }

    /** With no restaurant on the global terms there is nothing to confirm. */
    public function test_no_confirmation_is_needed_when_no_restaurant_would_move(): void
    {
        $this->savePayg(['commission_basis_points' => 450, 'max_fee_minor' => null, 'minimum_topup_minor' => 50_000])->assertOk();
        // Saving exactly the built-in terms again is refused as unchanged (422), never silently re-saved.
        $unchanged = $this->savePayg(['commission_basis_points' => 450, 'max_fee_minor' => null, 'minimum_topup_minor' => 50_000])->assertStatus(422);
        $this->assertSame('PAYG_PRICING_UNCHANGED', $unchanged->json('error.code'));
        $this->assertStringNotContainsString('PAYG_PRICING_UNCHANGED', (string) $unchanged->json('error.message'));
    }

    private function chargeOrderIn(Business $business, string $items): RestaurantOrder
    {
        $order = $this->rawOrder($business, items: $items);
        app(WalletOrderLifecycle::class)->reserveForOrder($order);
        $this->complete($order);

        return $order->fresh();
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    private function business(): Business
    {
        return Business::create([
            'name' => 'Phase3 '.uniqid(), 'slug' => 'phase3-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => [
                'delivery_fee' => 0.0, 'accept_orders_when_closed' => true,
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'delivery_pricing' => ['zones' => [['name' => 'Default Zone', 'fee' => 0, 'min_order' => 0]]],
            ],
        ]);
    }

    /** Priced the way an approval prices it (trial of 14 days from $approvedDaysAgo, then the terms in force). */
    private function prepaidRestaurant(int $approvedDaysAgo = 40): Business
    {
        $business = $this->business();
        $approved = now()->subDays($approvedDaysAgo);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    private function paidVersion(Business $business): BusinessBillingPricingVersion
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->where('pricing_source', PaygPricingResolver::SOURCE_GLOBAL)->orderByDesc('version')->firstOrFail();
    }

    private function rawOrder(Business $business, string $items = '5000.00', string $delivery = '0.00', string $discount = '0.00', string $source = 'whatsapp_ai'): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Raw Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $total = number_format((float) $items + (float) $delivery - (float) $discount, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'P3-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'confirmed',
            'fulfillment_type' => 'delivery', 'subtotal' => $items, 'delivery_fee' => $delivery, 'discount' => $discount, 'total' => $total,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => $source, 'is_test' => false, 'placed_at' => now()->subMinutes(10),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Feast', 'unit_price' => $items, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $items]);

        return $order->fresh('items');
    }

    /** @return array<string, mixed> */
    private function placeOrder(Business $business, string $name, int $pricePkr): array
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => $name, 'phone' => '+92300'.random_int(1000000, 9999999), 'delivery_address' => 'Test Address 123']);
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

    /** @param  array<string, mixed>  $created */
    private function orderFrom(array $created): RestaurantOrder
    {
        return RestaurantOrder::where('order_number', $created['order_number'])->firstOrFail();
    }

    private function complete(RestaurantOrder $order): void
    {
        $actions = app(RestaurantOrderActionService::class);
        $order = $order->fresh();
        if ($order->status === 'new') {
            $actions->confirm($order);
        }
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
        $actions->complete($order->fresh());
    }

    /** @return array{0: Business, 1: RestaurantOrder, 2: WalletTransaction} a completed order charged PKR 100 on a PKR 600 wallet */
    private function chargedOrder(): array
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->rawOrder($business, items: '2000.00');
        app(WalletOrderLifecycle::class)->reserveForOrder($order);
        $this->complete($order);
        $debit = WalletTransaction::withoutGlobalScopes()->where('source_id', (string) $order->id)->where('type', 'debit')->sole();
        $this->assertSame(10_000, (int) $debit->amount_minor);

        return [$business, $order->fresh(), $debit];
    }

    private function refundUrl(Business $business, RestaurantOrder $order): string
    {
        return "/api/v1/superadmin/commercial-billing/businesses/{$business->id}/orders/{$order->id}/commission-refund";
    }

    private function refund(Business $business, RestaurantOrder $order, array $body)
    {
        return $this->actingAs($this->admin)->postJson($this->refundUrl($business, $order), $body);
    }

    private function savePayg(array $values)
    {
        return $this->actingAs($this->admin)->patchJson('/api/v1/superadmin/commercial-billing/setup/payg-pricing', $values + ['reason' => 'Phase 3 terms test']);
    }

    private function holdOf(RestaurantOrder $order): int
    {
        return (int) WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('amount_minor');
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $u = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);
        $this->wallet->creditVerifiedTopUp((string) $business->id, $topUp);
    }

    /** @return array{balance_minor: int, reserved_minor: int} */
    private function pick(Business $business): array
    {
        $s = $this->wallet->summary((string) $business->id);

        return ['balance_minor' => $s['balance_minor'], 'reserved_minor' => $s['reserved_minor']];
    }
}
