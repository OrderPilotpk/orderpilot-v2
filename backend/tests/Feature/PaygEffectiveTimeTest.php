<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\CommercialBilling\Payg\PaygPricingRefreshException;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An order is always priced with a version that is legally in force at the moment it is accepted: a scheduled price or the end of
 * a free trial is never applied early, and a pricing refresh that cannot start by then refuses the order instead.
 */
class PaygEffectiveTimeTest extends TestCase
{
    use RefreshDatabase;

    private PaygPricingSettingsService $settings;

    private User $admin;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->start = Carbon::parse('2026-12-01 12:00:00');
        Carbon::setTestNow($this->start);
        $this->settings = app(PaygPricingSettingsService::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- the end of the free trial --------------------------------------------------------------------------------

    public function test_the_trial_stays_free_until_its_exact_expiry_and_the_paid_terms_start_at_that_second(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 500_000);
        $trialEnd = $this->start->copy()->addDays(14);

        foreach ([
            ['-5 seconds', -5, 0, 'payg_trial'],
            ['-1 second', -1, 0, 'payg_trial'],
            ['the exact expiry', 0, 10_000, 'payg_global'],
            ['+1 second', 1, 10_000, 'payg_global'],
        ] as [$label, $offset, $expectedHold, $expectedSource]) {
            Carbon::setTestNow($trialEnd->copy()->addSeconds($offset));
            $hold = app(WalletOrderLifecycle::class)->reserveForOrder($this->order($business, 5_000, 'confirmed'));

            $this->assertSame($expectedHold, $hold['reservation']->amount_minor, $label);
            $version = BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($hold['reservation']->pricing_version_id);
            $this->assertSame($expectedSource, $version->pricing_source, $label);
            $this->assertTrue($version->effective_from->lessThanOrEqualTo(now()), "{$label}: the pinned price must already be in force");
        }
    }

    public function test_changed_terms_never_reach_a_trial_order_and_a_refresh_that_cannot_start_in_time_refuses_the_order(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 500_000);
        $trialEnd = $this->start->copy()->addDays(14);
        $this->settings->update(['commission_basis_points' => 600, 'max_fee_minor' => 12_000, 'minimum_topup_minor' => 50_000], 'Raise before the trial ends', (string) $this->admin->id);
        $lifecycle = app(WalletOrderLifecycle::class);

        // Still in the trial one second before it ends: free, with no pricing work done.
        Carbon::setTestNow($trialEnd->copy()->subSecond());
        $this->assertSame(0, $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed'))['reservation']->amount_minor);
        $this->assertSame(2, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());

        // At the very second the trial ends the paid version is out of date, and a replacement cannot start before the second after
        // it began: refused (never priced at the old rate, never a version from the future).
        Carbon::setTestNow($trialEnd);
        $this->assertRefreshRefused(fn () => $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed')));
        $this->assertSame(2, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());

        // One second later it is refreshed, effective at once.
        Carbon::setTestNow($trialEnd->copy()->addSecond());
        $hold = $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed'));
        $this->assertSame(12_000, $hold['reservation']->amount_minor); // 6% of 5,000 = 300, capped at 120
        $this->assertTrue(BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($hold['reservation']->pricing_version_id)->effective_from->lessThanOrEqualTo(now()));
    }

    // ---- a scheduled override -------------------------------------------------------------------------------------

    public function test_a_scheduled_override_is_never_applied_before_its_exact_start(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $this->fund($business, 500_000);
        $overrideStart = $this->start->copy()->addDays(2);
        app(CommercialPricingVersionService::class)->supersede($business->id, $this->versionAttributes(rate: 100, from: $overrideStart, cap: 2_000) + ['pricing_source' => 'payg_override'], 'Special deal', (string) $this->admin->id);
        $lifecycle = app(WalletOrderLifecycle::class);

        foreach ([
            ['5 seconds before', -5, 10_000, 'payg_global'],
            ['1 second before', -1, 10_000, 'payg_global'],
            ['the exact start', 0, 2_000, 'payg_override'],
            ['1 second after', 1, 2_000, 'payg_override'],
        ] as [$label, $offset, $expectedHold, $expectedSource]) {
            Carbon::setTestNow($overrideStart->copy()->addSeconds($offset));
            $hold = $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed'));

            $this->assertSame($expectedHold, $hold['reservation']->amount_minor, $label);
            $version = BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($hold['reservation']->pricing_version_id);
            $this->assertSame($expectedSource, $version->pricing_source, $label);
            $this->assertTrue($version->effective_from->lessThanOrEqualTo(now()), "{$label}: the pinned price must already be in force");
        }
    }

    // ---- the one-second boundary ----------------------------------------------------------------------------------

    public function test_a_pricing_refresh_right_after_a_completed_pinned_order_starts_at_once(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $this->fund($business, 500_000);
        $lifecycle = app(WalletOrderLifecycle::class);
        $first = $this->order($business, 5_000, 'confirmed');
        $firstHold = $lifecycle->reserveForOrder($first);
        $oldVersionId = (string) $firstHold['reservation']->pricing_version_id;

        // The order completes this very second, then the terms change, then the next order arrives in the same second.
        $first->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process($first->id);
        $lifecycle->settleForOrder($first->fresh(), $entry);
        $this->settings->update(['commission_basis_points' => 600, 'max_fee_minor' => 12_000, 'minimum_topup_minor' => 50_000], 'Raise now', (string) $this->admin->id);

        $second = $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed'));

        $new = BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($second['reservation']->pricing_version_id);
        $this->assertSame([600, 12_000], [$new->rate_basis_points, $second['reservation']->amount_minor === 12_000 ? 12_000 : 0]);
        $this->assertTrue($new->effective_from->lessThanOrEqualTo(now()));
        // The first order keeps its version and its charge; the old version simply ended when the new one began.
        $this->assertSame($oldVersionId, (string) $entry->fresh()->pricing_version_id);
        $this->assertSame(10_000, $entry->fresh()->fee_amount_minor);
        $old = BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($oldVersionId);
        $this->assertTrue($old->effective_until->equalTo($new->effective_from));
    }

    public function test_an_order_pinned_before_a_pricing_change_is_charged_its_pinned_rate_even_if_it_completes_after_the_old_version_ended(): void
    {
        $business = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $this->fund($business, 500_000);
        $lifecycle = app(WalletOrderLifecycle::class);
        $accepted = $this->order($business, 5_000, 'confirmed');
        $hold = $lifecycle->reserveForOrder($accepted);
        $oldVersionId = (string) $hold['reservation']->pricing_version_id;

        $this->settings->update(['commission_basis_points' => 900, 'max_fee_minor' => 30_000, 'minimum_topup_minor' => 50_000], 'Higher', (string) $this->admin->id);
        $lifecycle->reserveForOrder($this->order($business, 1_000, 'confirmed')); // refreshes the restaurant: the old version ends now

        Carbon::setTestNow($this->start->copy()->addHours(3));
        $accepted->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process($accepted->id);

        $old = BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($oldVersionId);
        $this->assertTrue($old->effective_until->lessThan($accepted->fresh()->completed_at));
        $this->assertSame([$oldVersionId, 10_000], [(string) $entry->pricing_version_id, $entry->fee_amount_minor]);
        $this->assertSame(10_000, $lifecycle->settleForOrder($accepted->fresh(), $entry)['transaction']->amount_minor);
    }

    // ---- converting a weekly restaurant ---------------------------------------------------------------------------

    public function test_a_weekly_restaurant_whose_order_just_completed_is_asked_to_try_again_instead_of_getting_a_price_from_the_future(): void
    {
        $modes = app(BillingModeService::class);
        $business = $this->makeBusiness();
        $weekly = app(CommercialPricingVersionService::class)->create($business->id, $this->versionAttributes(rate: 1000, from: now()->subWeek(), sources: ['whatsapp_ai']));
        $justNow = $this->order($business, 100, 'completed', 'whatsapp_ai');
        $justNow->update(['completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process($justNow->id);
        // Settle the fee so only the timing is in question.
        $statements = app(CommercialStatementService::class);
        $day = now()->startOfDay();
        $statement = $statements->finalize($statements->generateDraft($business->id, $day, $day->copy()->addDay()), 'admin', 'close');
        app(CommercialCollectionService::class)->record($business->id, $statement->id, (int) $statement->final_payable_minor, ['idempotency_key' => 'paid-'.uniqid()]);

        $this->assertThrowsAccounting('COMMERCIAL_BILLING_MODE_ORDER_JUST_COMPLETED', fn () => $modes->switchToPrepaid($business->id, (string) $this->admin->id, 'Too soon', BillingModeService::PRICING_PAYG_TERMS));
        $this->assertSame(0, BusinessBillingMode::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertNull($weekly->fresh()->effective_until);

        // A second later the old price can end, and the new PAYG price is in force immediately.
        Carbon::setTestNow($this->start->copy()->addSecond());
        $modes->switchToPrepaid($business->id, (string) $this->admin->id, 'Now', BillingModeService::PRICING_PAYG_TERMS);
        $this->fund($business, 100_000);
        $hold = app(WalletOrderLifecycle::class)->reserveForOrder($this->order($business, 5_000, 'confirmed', 'whatsapp_ai'));
        $this->assertSame(10_000, $hold['reservation']->amount_minor); // 5% of 5,000 = 250 capped at PKR 100, not the old 10%
        $version = BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($hold['reservation']->pricing_version_id);
        $this->assertSame('payg_global', $version->pricing_source);
        $this->assertTrue($version->effective_from->lessThanOrEqualTo(now()));
        $this->assertSame(1_000, $entry->fresh()->fee_amount_minor); // the old order keeps its old fee
    }

    public function test_a_weekly_restaurant_whose_last_order_finished_a_second_ago_can_move_at_once(): void
    {
        $modes = app(BillingModeService::class);
        $business = $this->makeBusiness();
        app(CommercialPricingVersionService::class)->create($business->id, $this->versionAttributes(rate: 1000, from: now()->subWeek(), sources: ['whatsapp_ai']));
        $order = $this->order($business, 100, 'completed', 'whatsapp_ai');
        $order->update(['completed_at' => now()->subSecond()]);
        app(CommercialOrderBillingService::class)->process($order->id);
        $statements = app(CommercialStatementService::class);
        $day = now()->startOfDay();
        $statement = $statements->finalize($statements->generateDraft($business->id, $day, $day->copy()->addDay()), 'admin', 'close');
        app(CommercialCollectionService::class)->record($business->id, $statement->id, (int) $statement->final_payable_minor, ['idempotency_key' => 'paid-'.uniqid()]);

        $modes->switchToPrepaid($business->id, (string) $this->admin->id, 'Ready', BillingModeService::PRICING_PAYG_TERMS);

        $new = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderByDesc('version')->first();
        $this->assertSame('payg_global', $new->pricing_source);
        $this->assertTrue($new->effective_from->lessThanOrEqualTo(now()));
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function makeBusiness(): Business
    {
        return Business::create([
            'name' => 'Effective '.uniqid(), 'slug' => 'effective-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    private function prepaidRestaurant(int $approvedDaysAgo = 0): Business
    {
        $business = $this->makeBusiness();
        $approved = now()->subDays($approvedDaysAgo);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));

        return $business;
    }

    /** @param array<int, string> $sources @return array<string, mixed> */
    private function versionAttributes(int $rate, Carbon $from, ?int $cap = null, array $sources = ['whatsapp_ai']): array
    {
        return [
            'billing_model' => 'percentage', 'rate_basis_points' => $rate, 'maximum_fee_minor' => $cap, 'billable_sources' => $sources,
            'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => $from,
        ];
    }

    private function order(Business $business, int $itemsPkr, string $status, string $source = 'whatsapp_ai'): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Effective Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $amount = number_format($itemsPkr, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'EFF-'.uniqid(), 'customer_id' => $customer->id, 'status' => $status,
            'fulfillment_type' => 'delivery', 'subtotal' => $amount, 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => $amount,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => $source, 'is_test' => false,
            'placed_at' => now()->subHours(2), 'completed_at' => $status === 'completed' ? now()->subHour() : null,
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => $amount, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $amount]);

        return $order->fresh('items');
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

    private function assertRefreshRefused(callable $action): void
    {
        try {
            $action();
        } catch (PaygPricingRefreshException $exception) {
            $this->assertStringStartsWith('PAYG_PRICING_REFRESH_FAILED', $exception->getMessage());

            return;
        }

        $this->fail('Expected the pricing refresh to be refused.');
    }

    private function assertThrowsAccounting(string $code, callable $action): void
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
