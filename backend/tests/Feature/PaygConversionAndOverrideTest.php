<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialReadService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\CommercialBilling\Payg\PaygPricingRefreshException;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pricing review fixes: converting a weekly restaurant puts it on PAYG pricing (or keeps its price on purpose, by explicit
 * choice), a price scheduled for later never leaves an old global rate active before it, and a pricing refresh that cannot be
 * done refuses the order instead of pricing it at a stale rate.
 */
class PaygConversionAndOverrideTest extends TestCase
{
    use RefreshDatabase;

    private BillingModeService $modes;

    private PaygPricingSettingsService $settings;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->modes = app(BillingModeService::class);
        $this->settings = app(PaygPricingSettingsService::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- converting a weekly restaurant ---------------------------------------------------------------------------

    public function test_a_weekly_restaurant_with_its_own_percentage_moves_onto_the_payg_terms_and_its_history_is_untouched(): void
    {
        $business = $this->makeBusiness();
        $old = $this->manualPricing($business, rate: 1000, sources: ['web', 'table_qr', 'whatsapp_ai']);
        $entry = $this->chargedOrder($business, 'web');
        $this->assertSame(1_000, $entry->fee_amount_minor); // 10% of PKR 100
        $statement = $this->settledStatement($business);
        $statementBefore = json_encode(app(CommercialReadService::class)->statement($business, $statement->id));
        $this->assertTrue($this->modes->readiness($business->id)['eligible']);

        $mode = $this->modes->switchToPrepaid($business->id, (string) $this->admin->id, 'All weekly bills settled', BillingModeService::PRICING_PAYG_TERMS);

        // Future orders: the PAYG terms, WhatsApp AI only. The old weekly version is closed, not edited.
        [$was, $now] = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('version')->get()->all();
        $this->assertSame((string) $old->id, (string) $was->id);
        $this->assertSame([1000, ['web', 'table_qr', 'whatsapp_ai'], null], [$was->rate_basis_points, $was->billable_sources, $was->pricing_source]);
        $this->assertTrue($was->effective_until->equalTo($now->effective_from));
        $this->assertSame([500, 10_000, ['whatsapp_ai'], 'payg_global'], [$now->rate_basis_points, $now->maximum_fee_minor, $now->billable_sources, $now->pricing_source]);
        $this->assertSame('payg_terms', $mode->readiness_snapshot['pricing_choice']);
        $this->assertSame((string) $now->id, $mode->readiness_snapshot['pricing_version_id']);

        // History is exactly as it was: the fee record, its version, the statement and the collection.
        $this->assertSame([1_000, (string) $old->id], [$entry->fresh()->fee_amount_minor, (string) $entry->fresh()->pricing_version_id]);
        $this->assertSame($statementBefore, json_encode(app(CommercialReadService::class)->statement($business, $statement->id)));
        $this->assertSame(1, DB::table('commercial_billing_collections')->where('business_id', $business->id)->count());

        // New orders: QR and web stay free; a WhatsApp AI order is held at 5%, capped at PKR 100.
        $this->fund($business, 100_000);
        $lifecycle = app(WalletOrderLifecycle::class);
        $this->assertNull($lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed', 'web')));
        $this->assertNull($lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed', 'table_qr')));
        $hold = $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed', 'whatsapp_ai'));
        $this->assertSame(10_000, $hold['reservation']->amount_minor); // 5% of PKR 5,000 = 250, capped at 100
        $this->assertSame((string) $now->id, (string) $hold['reservation']->pricing_version_id);
    }

    public function test_the_pricing_choice_is_required_and_never_guessed(): void
    {
        $business = $this->makeBusiness();
        $this->manualPricing($business, rate: 1000, sources: ['web']);

        foreach ([null, '', 'whatever'] as $choice) {
            $this->assertRefusesWith('COMMERCIAL_BILLING_MODE_PRICING_CHOICE_REQUIRED', fn () => $this->modes->switchToPrepaid($business->id, (string) $this->admin->id, 'Try', $choice));
        }
        $this->assertSame(1, Artisan::call('commercial:payg-switch', ['business' => $business->id, '--actor' => (string) $this->admin->id, '--reason' => 'No choice']));
        $this->assertStringContainsString('PRICING_CHOICE_REQUIRED', Artisan::output());

        $this->assertFalse($this->modes->isPrepaid($business->id));
        $this->assertSame(1, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_a_special_agreement_can_be_kept_as_an_explicit_override_that_global_changes_never_touch(): void
    {
        $business = $this->makeBusiness();
        $this->manualPricing($business, rate: 150, sources: ['web', 'whatsapp_ai'], maxFee: 4_000);

        $this->modes->switchToPrepaid($business->id, (string) $this->admin->id, 'Keep the special rate', BillingModeService::PRICING_KEEP_CURRENT);

        $kept = app(CommercialPricingVersionService::class)->resolve($business->id, now());
        $this->assertSame([150, 4_000, ['whatsapp_ai'], 'payg_override'], [$kept->rate_basis_points, $kept->maximum_fee_minor, $kept->billable_sources, $kept->pricing_source]);

        $this->settings->update(['commission_basis_points' => 800, 'max_fee_minor' => 40_000, 'minimum_topup_minor' => 50_000], 'Everyone else goes up', (string) $this->admin->id);
        $this->fund($business, 100_000);
        $lifecycle = app(WalletOrderLifecycle::class);
        $hold = $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed', 'whatsapp_ai'));

        $this->assertSame(4_000, $hold['reservation']->amount_minor); // its own 1.5% of PKR 5,000 = 75, capped at 40
        $this->assertSame((string) $kept->id, (string) $hold['reservation']->pricing_version_id);
        $this->assertNull($lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed', 'web')));
        $this->assertSame(2, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_a_restaurant_with_no_pricing_cannot_keep_it_but_can_take_the_payg_terms(): void
    {
        $unpriced = $this->makeBusiness();
        $this->assertRefusesWith('COMMERCIAL_BILLING_MODE_NO_PRICING_TO_KEEP', fn () => $this->modes->switchToPrepaid($unpriced->id, (string) $this->admin->id, 'Keep nothing', BillingModeService::PRICING_KEEP_CURRENT));
        $this->assertFalse($this->modes->isPrepaid($unpriced->id));
        $this->assertSame(0, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $unpriced->id)->count());

        $this->modes->switchToPrepaid($unpriced->id, (string) $this->admin->id, 'Take the terms', BillingModeService::PRICING_PAYG_TERMS);
        $created = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $unpriced->id)->sole();
        $this->assertSame(['payg_global', 500, 10_000], [$created->pricing_source, $created->rate_basis_points, $created->maximum_fee_minor]);
    }

    public function test_a_price_scheduled_for_later_must_be_settled_before_a_restaurant_can_move(): void
    {
        $business = $this->makeBusiness();
        $this->manualPricing($business, rate: 1000, sources: ['web']);
        app(CommercialPricingVersionService::class)->supersede($business->id, $this->versionAttributes(rate: 500, from: now()->addDays(5)), 'Planned change', (string) $this->admin->id);

        $readiness = $this->modes->readiness($business->id);
        $this->assertFalse($readiness['eligible']);
        $this->assertSame(1, $readiness['blockers']['future_dated_pricing']);
        $this->assertRefusesWith('COMMERCIAL_BILLING_MODE_NOT_READY', fn () => $this->modes->switchToPrepaid($business->id, (string) $this->admin->id, 'Try', BillingModeService::PRICING_PAYG_TERMS));
    }

    public function test_a_price_a_superadmin_sets_for_a_prepaid_restaurant_is_recorded_as_an_override_and_a_weekly_one_is_not(): void
    {
        $prepaid = $this->prepaidRestaurant();
        $payload = $this->versionAttributes(rate: 120, from: now()->addDays(1)) + ['reason' => 'Special deal', 'effective_from' => now()->addDays(1)->toIso8601String()];
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$prepaid->id}/pricing-versions/supersede", $payload)->assertCreated();
        $this->assertSame('payg_override', BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $prepaid->id)->orderByDesc('version')->first()->pricing_source);

        $weekly = $this->makeBusiness();
        $create = $this->versionAttributes(rate: 700, from: now()->subDay());
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$weekly->id}/pricing-versions", array_merge($create, ['effective_from' => now()->subDay()->toIso8601String()]))->assertCreated();
        $this->assertNull(BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $weekly->id)->sole()->pricing_source);
    }

    // ---- a price scheduled after a global change ---------------------------------------------------------------------

    public function test_a_global_change_before_a_scheduled_override_applies_until_it_starts_and_never_after(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 300_000);
        $lifecycle = app(WalletOrderLifecycle::class);
        $before = $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed'));
        $this->assertSame(10_000, $before['reservation']->amount_minor); // 5% of 5,000 = 250, capped at 100

        $start = now()->addDays(2);
        app(CommercialPricingVersionService::class)->supersede($business->id, $this->versionAttributes(rate: 100, from: $start, cap: 2_000) + ['pricing_source' => 'payg_override'], 'Special deal', (string) $this->admin->id);
        $this->settings->update(['commission_basis_points' => 700, 'max_fee_minor' => 15_000, 'minimum_topup_minor' => 50_000], 'Raise now', (string) $this->admin->id);

        // Before the override starts, the new global terms apply (the old global rate does not linger).
        $between = $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed'));
        $this->assertSame(15_000, $between['reservation']->amount_minor); // 7% of 5,000 = 350, capped at 150
        $versions = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('effective_from')->get();
        $this->assertSame(['payg_trial', 'payg_global', 'payg_global', 'payg_override'], $versions->pluck('pricing_source')->all());
        $this->assertSame([500, 700, 100], $versions->slice(1)->pluck('rate_basis_points')->all());
        $this->assertTrue($versions[1]->effective_until->equalTo($versions[2]->effective_from));   // no gap
        $this->assertTrue($versions[2]->effective_until->equalTo($versions[3]->effective_from));   // no overlap
        $this->assertNull($versions[3]->effective_until);                                          // the override is exactly as scheduled
        $this->assertSame((string) $versions[1]->id, (string) WalletReservation::withoutGlobalScopes()->find($before['reservation']->id)->pricing_version_id); // the accepted order keeps its pin

        // From the override's start, its own price applies, whatever the global terms say.
        Carbon::setTestNow($start->copy()->addHour());
        $after = $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed'));
        $this->assertSame(2_000, $after['reservation']->amount_minor); // 1% of 5,000 = 50, capped at 20
        $this->assertSame((string) $versions[3]->id, (string) $after['reservation']->pricing_version_id);
        $this->assertSame(4, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_when_the_pricing_cannot_be_refreshed_the_order_is_refused_not_priced_at_a_stale_rate(): void
    {
        $business = $this->prepaidRestaurant();
        $this->fund($business, 300_000);
        $lifecycle = app(WalletOrderLifecycle::class);

        // An override is scheduled, and an order that was NOT pinned (so it was priced by its completion date) finished a day from
        // now, still inside the current version's period. The current version cannot end before that, so the new terms cannot start
        // by the time of the next order.
        $start = now()->addDays(2);
        app(CommercialPricingVersionService::class)->supersede($business->id, $this->versionAttributes(rate: 100, from: $start, cap: 2_000) + ['pricing_source' => 'payg_override'], 'Special deal', (string) $this->admin->id);
        $datePriced = $this->order($business, 5_000, 'completed', 'whatsapp_ai');
        $datePriced->update(['completed_at' => now()->addDay()]);
        app(CommercialOrderBillingService::class)->process($datePriced->id);
        $this->settings->update(['commission_basis_points' => 700, 'max_fee_minor' => 15_000, 'minimum_topup_minor' => 50_000], 'Raise now', (string) $this->admin->id);

        $versionsBefore = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->get(['id', 'effective_until'])->map(fn ($v) => [$v->id, $v->effective_until?->toIso8601String()])->all();
        $holdsBefore = WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count();

        try {
            $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed'));
            $this->fail('The order must not be priced when the pricing cannot be refreshed.');
        } catch (PaygPricingRefreshException $exception) {
            $this->assertStringStartsWith('PAYG_PRICING_REFRESH_FAILED', $exception->getMessage());
            $this->assertSame((string) $business->id, $exception->businessId);
        }

        // Nothing was priced, held, charged or changed.
        $this->assertSame($holdsBefore, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame($versionsBefore, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->get(['id', 'effective_until'])->map(fn ($v) => [$v->id, $v->effective_until?->toIso8601String()])->all());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);
    }

    public function test_qr_and_web_orders_are_never_charged_to_the_wallet_even_if_a_hand_set_price_lists_them(): void
    {
        $business = $this->makeBusiness();
        $this->modes->assignToNewBusiness($business);
        $this->manualPricing($business, rate: 500, sources: ['web', 'table_qr', 'whatsapp_ai']);
        $this->fund($business, 100_000);
        $lifecycle = app(WalletOrderLifecycle::class);

        $this->assertNull($lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed', 'web')));
        $this->assertNull($lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed', 'table_qr')));
        $this->assertNull($lifecycle->reservationAmountFor($this->order($business, 5_000, 'confirmed', 'web')));
        $this->assertSame(25_000, $lifecycle->reserveForOrder($this->order($business, 5_000, 'confirmed', 'whatsapp_ai'))['reservation']->amount_minor);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function makeBusiness(): Business
    {
        return Business::create([
            'name' => 'Conversion '.uniqid(), 'slug' => 'conversion-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    private function prepaidRestaurant(): Business
    {
        $business = $this->makeBusiness();
        $approved = now()->subDays(40);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));

        return $business;
    }

    /** @param array<int, string> $sources */
    private function manualPricing(Business $business, int $rate, array $sources, ?int $maxFee = null): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, $this->versionAttributes($rate, now()->subWeek(), $maxFee, $sources));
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
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Conversion Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $amount = number_format($itemsPkr, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'CNV-'.uniqid(), 'customer_id' => $customer->id, 'status' => $status,
            'fulfillment_type' => 'delivery', 'subtotal' => $amount, 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => $amount,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => $source, 'is_test' => false,
            'placed_at' => now()->subHours(2), 'completed_at' => $status === 'completed' ? now()->subHour() : null,
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => $amount, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $amount]);

        return $order->fresh('items');
    }

    private function chargedOrder(Business $business, string $source): OrderBillingEntry
    {
        return app(CommercialOrderBillingService::class)->process($this->order($business, 100, 'completed', $source)->id);
    }

    private function settledStatement(Business $business): BusinessBillingStatement
    {
        $statements = app(CommercialStatementService::class);
        $start = now()->startOfDay();
        $statement = $statements->finalize($statements->generateDraft($business->id, $start, $start->copy()->addDay()), 'admin', 'close');
        app(CommercialCollectionService::class)->record($business->id, $statement->id, (int) $statement->final_payable_minor, ['idempotency_key' => 'paid-'.uniqid()]);

        return $statement->fresh();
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

    private function assertRefusesWith(string $code, callable $action): void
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
