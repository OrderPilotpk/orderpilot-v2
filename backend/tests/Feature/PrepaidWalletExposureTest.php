<?php

namespace Tests\Feature;

use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountExposureService;
use App\Domain\CommercialBilling\CommercialAccountLimitService;
use App\Domain\CommercialBilling\CommercialAccountRestrictionService;
use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialAdminReadService;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Account exposure is weekly-billing debt: finalized unpaid statements plus charged fees (and their adjustments) that a
 * future weekly statement can still bill. An order on the prepaid wallet path is charged to the wallet only, so it is never
 * exposure, whatever became of its hold, while accrual reporting still counts it as a fee earned.
 */
class PrepaidWalletExposureTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['commercial_billing.prepaid_enabled' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_wallet_settled_order_is_not_weekly_exposure_and_cannot_trigger_a_restriction(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);
        $order = $this->completedWalletOrder($business);

        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
        $this->assertSame(['charged', 10_000], [$entry->billing_status, (int) $entry->fee_amount_minor]);
        $this->assertNull($entry->statementItem); // never on a statement, and never will be
        $this->assertSame('settled', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));

        $this->assertExposure($business, finalized: 0, unbilledFee: 0, adjustments: 0, total: 0);

        // A limit below the collected fee stays within the limit, so the account cannot be restricted for it.
        $limit = app(CommercialAccountLimitService::class)->update($business->id, ['account_limit_minor' => 1, 'reason' => 'Tight limit'], (string) $this->admin->id);
        $this->assertSame('within_limit', $limit['state']);
        $this->assertThrowsCode('COMMERCIAL_ACCOUNT_RESTRICTION_REQUIRES_LIMIT_EXCEEDED', fn () => app(CommercialAccountRestrictionService::class)
            ->update($business->id, ['restricted' => true, 'reason' => 'Over limit?'], (string) $this->admin->id));
    }

    public function test_released_and_refunded_wallet_orders_are_never_weekly_exposure(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 50_000);

        $cancelled = $this->orderFrom($business, $this->placeOrder($business, 'Cancels'));
        app(RestaurantOrderActionService::class)->cancel($cancelled->fresh(), 'Customer changed their mind');
        $this->assertSame('released', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $cancelled->id)->value('status'));

        $refunded = $this->completedWalletOrder($business, 'Refunded');
        app(WalletOrderLifecycle::class)->reverseSettlement($refunded->fresh(), 'Refunded to the restaurant');
        // The fee record stays charged (history is append-only) but a refunded wallet order is not owed again through a statement.
        $this->assertSame('charged', OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $refunded->id)->value('billing_status'));

        $this->assertExposure($business, finalized: 0, unbilledFee: 0, adjustments: 0, total: 0);
    }

    public function test_adjustments_follow_their_entry_wallet_path_ones_are_excluded_weekly_ones_still_count(): void
    {
        $prepaid = $this->prepaidRestaurant();
        $this->fund($prepaid, 50_000);
        $walletEntry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $this->completedWalletOrder($prepaid)->id)->sole();
        app(CommercialAdjustmentService::class)->add($prepaid->id, ['amount_minor' => 2_000, 'reason' => 'Manual correction', 'order_billing_entry_id' => $walletEntry->id]);
        $this->assertExposure($prepaid, finalized: 0, unbilledFee: 0, adjustments: 0, total: 0);

        $weekly = $this->weeklyRestaurant();
        $weeklyEntry = $this->completedWeeklyOrder($weekly);
        app(CommercialAdjustmentService::class)->add($weekly->id, ['amount_minor' => -10_000, 'reason' => 'Goodwill', 'order_billing_entry_id' => $weeklyEntry->id]);
        $this->assertExposure($weekly, finalized: 0, unbilledFee: 50_000, adjustments: -10_000, total: 40_000);
    }

    public function test_a_weekly_restaurants_unbilled_and_unpaid_fees_are_still_exposure_and_can_exceed_the_limit(): void
    {
        $business = $this->weeklyRestaurant();
        $this->completedWeeklyOrder($business);
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->count());
        $this->assertExposure($business, finalized: 0, unbilledFee: 50_000, adjustments: 0, total: 50_000);

        $statements = app(CommercialStatementService::class);
        $start = now()->startOfDay();
        $statements->finalize($statements->generateDraft($business->id, $start, $start->copy()->addDay()), 'admin', 'close');
        $this->assertExposure($business, finalized: 50_000, unbilledFee: 0, adjustments: 0, total: 50_000);

        $limit = app(CommercialAccountLimitService::class)->update($business->id, ['account_limit_minor' => 10_000, 'reason' => 'Limit'], (string) $this->admin->id);
        $this->assertSame(['limit_exceeded', 40_000], [$limit['state'], $limit['over_limit_minor']]);
    }

    public function test_after_a_switch_to_prepaid_reopened_weekly_debt_counts_and_new_wallet_fees_do_not(): void
    {
        $business = $this->weeklyRestaurant();
        $this->completedWeeklyOrder($business);
        $statements = app(CommercialStatementService::class);
        $start = now()->startOfDay();
        $statement = $statements->finalize($statements->generateDraft($business->id, $start, $start->copy()->addDay()), 'admin', 'close');
        $collection = app(CommercialCollectionService::class)->record($business->id, $statement->id, 50_000, ['idempotency_key' => 'paid']);

        Carbon::setTestNow(now()->addMinutes(5)); // the old price ends after its last priced completion
        app(BillingModeService::class)->switchToPrepaid($business->id, (string) $this->admin->id, 'Weekly bills settled', 'payg_terms');
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        $this->fund($business, 50_000);
        $this->completedWalletOrder($business);
        // The historical weekly payment is reversed after the switch: that statement is owed again.
        app(CommercialCollectionService::class)->reverse($business->id, $collection->id, 'Bank returned the transfer');

        // Only the reopened weekly statement is exposure. The weekly-era fee is on that statement (not double counted), and
        // the wallet fee is never weekly debt even though the restaurant is prepaid now.
        $this->assertExposure($business, finalized: 50_000, unbilledFee: 0, adjustments: 0, total: 50_000);
    }

    public function test_accrual_reporting_keeps_prepaid_fees_and_wallet_commissions_are_reported_net_and_separately(): void
    {
        $prepaid = $this->prepaidRestaurant();
        $this->fund($prepaid, 50_000);
        $this->completedWalletOrder($prepaid, 'Kept');
        $refunded = $this->completedWalletOrder($prepaid, 'Refunded');
        app(WalletOrderLifecycle::class)->reverseSettlement($refunded->fresh(), 'Refunded');
        $weekly = $this->weeklyRestaurant();
        $this->completedWeeklyOrder($weekly);

        $overview = app(CommercialAdminReadService::class)->overview([
            'period_start' => now()->startOfDay()->toIso8601String(), 'period_end' => now()->startOfDay()->addDay()->toIso8601String(),
        ]);

        // Accrual counts every charged fee earned in the period (weekly and prepaid alike); it is not cash received.
        $this->assertSame(3, $overview['billable_orders']);
        $this->assertSame(50_000 + 10_000 + 10_000, $overview['accrued_gross_fee']['minor']);
        // Wallet commissions are debits minus reversals; top-ups are customer funds; weekly collections stay separate.
        $this->assertSame(10_000, $overview['prepaid_wallet']['net_commissions_collected']['minor']);
        $this->assertSame(50_000, $overview['prepaid_wallet']['net_topups_received']['minor']);
        $this->assertSame(0, $overview['collected']['minor']);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function assertExposure(Business $business, int $finalized, int $unbilledFee, int $adjustments, int $total): void
    {
        $exposure = app(CommercialAccountExposureService::class)->calculateExposure($business, 'PKR');
        $this->assertSame(
            ['finalized_outstanding_minor' => $finalized, 'unbilled_fee_minor' => $unbilledFee, 'unbilled_adjustments_minor' => $adjustments, 'exposure_minor' => $total],
            array_intersect_key($exposure, array_flip(['finalized_outstanding_minor', 'unbilled_fee_minor', 'unbilled_adjustments_minor', 'exposure_minor'])),
        );
        $payload = app(CommercialAccountExposureService::class)->getAccountLimitPayload($business);
        $this->assertSame($total, $payload['exposure']['amount_minor']);
    }

    private function assertThrowsCode(string $code, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected {$code}.");
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith($code, $exception->getMessage());
        }
    }

    private function makeBusiness(): Business
    {
        return Business::create([
            'name' => 'Exposure '.uniqid(), 'slug' => 'exposure-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => [
                'delivery_fee' => 0.0, 'accept_orders_when_closed' => true,
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'delivery_pricing' => ['zones' => [['name' => 'Default Zone', 'fee' => 0, 'min_order' => 0]]],
            ],
        ]);
    }

    private function prepaidRestaurant(): Business
    {
        $business = $this->makeBusiness();
        $approved = now()->subDays(40);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business;
    }

    /** A legacy weekly restaurant charging 10% on WhatsApp AI orders. */
    private function weeklyRestaurant(): Business
    {
        $business = $this->makeBusiness();
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 1000, 'billable_sources' => ['whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->subWeek(),
        ]);
        $this->assertFalse(app(BillingModeService::class)->isPrepaid($business->id));

        return $business;
    }

    /** A PKR 5,000 WhatsApp AI order on a prepaid restaurant: held at creation, settled to the wallet (PKR 100 cap) at completion. */
    private function completedWalletOrder(Business $business, string $name = 'Customer'): RestaurantOrder
    {
        $order = $this->orderFrom($business, $this->placeOrder($business, $name));
        $this->advanceToReady($order);
        app(RestaurantOrderActionService::class)->complete($order->fresh());

        return $order->fresh();
    }

    /** A PKR 5,000 WhatsApp AI order on a weekly restaurant, billed at 10% (PKR 500) by the billing job as before. */
    private function completedWeeklyOrder(Business $business): OrderBillingEntry
    {
        $order = $this->orderFrom($business, $this->placeOrder($business));
        $this->advanceToReady($order);
        app(RestaurantOrderActionService::class)->complete($order->fresh());
        $entry = app(CommercialOrderBillingService::class)->process((string) $order->id);
        $this->assertSame(['charged', 50_000], [$entry->billing_status, (int) $entry->fee_amount_minor]);

        return $entry;
    }

    /** @return array<string, mixed> */
    private function placeOrder(Business $business, string $name = 'Customer'): array
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => $name, 'phone' => '+92300'.random_int(1000000, 9999999), 'delivery_address' => 'Test Address 123']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp']);
        $category = MenuCategory::firstOrCreate(['business_id' => $business->id, 'name' => 'Mains'], ['sort_order' => 1, 'is_active' => true]);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Feast '.uniqid(), 'price' => 5_000, 'is_available' => true]);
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

    /** @param array<string, mixed> $created */
    private function orderFrom(Business $business, array $created): RestaurantOrder
    {
        return RestaurantOrder::where('business_id', $business->id)->where('order_number', $created['order_number'])->firstOrFail();
    }

    private function advanceToReady(RestaurantOrder $order): void
    {
        $actions = app(RestaurantOrderActionService::class);
        $actions->confirm($order->fresh());
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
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
        app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp);
    }
}
