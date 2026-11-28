<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpPolicy;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\PaygPricingSetting;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/**
 * The SuperAdmin's versioned PAYG terms (commission, per-order cap, minimum top-up) and how they reach restaurants:
 * new and existing prepaid restaurants follow them from the effective time, the free trial stays at 0%, hand-set prices
 * and orders already accepted are never touched, and weekly billing is unaffected.
 */
class PaygDynamicPricingTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use RefreshDatabase;

    private PaygPricingSettingsService $settings;

    private User $admin;

    private const ENDPOINT = '/api/v1/superadmin/commercial-billing/setup/payg-pricing';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        $this->settings = app(PaygPricingSettingsService::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- the settings ---------------------------------------------------------------------------------------------

    public function test_the_approved_defaults_apply_until_a_superadmin_saves_a_version(): void
    {
        $terms = $this->settings->effectiveAt();

        $this->assertNull($terms->id);
        $this->assertSame(500, $terms->commissionBasisPoints);
        $this->assertSame(10_000, $terms->maxFeeMinor);
        $this->assertSame(50_000, $terms->minimumTopupMinor);
        $this->assertSame(50_000, app(WalletTopUpPolicy::class)->minimumMinor('any-business'));

        $view = $this->actingAs($this->admin)->getJson(self::ENDPOINT)->assertOk()->json('data');
        $this->assertSame('built_in_default', $view['current']['source']);
        $this->assertSame('5', $view['current']['commission_percent']);
        $this->assertSame(['whatsapp_ai'], $view['fixed_rules']['billable_sources']);
        $this->assertSame(['whatsapp_ai'], $view['current']['billable_channels']);
        $this->assertSame('after_discount', $view['current']['discount_basis']);
        $this->assertTrue($view['prepaid_billing_enabled']);
        $this->assertNull($view['scheduled']);
    }

    public function test_only_a_superadmin_can_read_or_change_the_terms(): void
    {
        $owner = User::factory()->create();
        $business = $this->makeBusiness();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson(self::ENDPOINT)->assertForbidden();
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->patchJson(self::ENDPOINT, $this->payload())->assertForbidden();
        $this->assertThrowsAccounting('PAYG_PRICING_FORBIDDEN', fn () => $this->settings->update($this->values(), 'Owner tries', (string) $owner->id));
        $this->assertSame(0, PaygPricingSetting::query()->count());
    }

    public function test_invalid_values_reasons_and_dates_are_rejected_and_nothing_is_saved(): void
    {
        foreach ([
            ['commission_basis_points' => -1], ['commission_basis_points' => 10_001], ['commission_basis_points' => 'abc'],
            ['max_fee_minor' => 0], ['max_fee_minor' => 10_000_001], ['minimum_topup_minor' => 99], ['minimum_topup_minor' => 10_000_001],
            ['reason' => ''], ['reason' => 'ab'], ['reason' => str_repeat('x', 501)],
            ['effective_from' => now()->subHour()->toIso8601String()], ['effective_from' => now()->addDays(400)->toIso8601String()],
            ['effective_from' => 'not a date'], ['commission_basis_points' => null],
        ] as $bad) {
            $this->actingAs($this->admin)->patchJson(self::ENDPOINT, array_merge($this->payload(), $bad))->assertStatus(422);
        }
        // Fractions are not whole paisa or basis points.
        $this->assertThrowsInvalid('PAYG_PRICING_VALUE_INVALID', fn () => $this->settings->update($this->values(['commission_basis_points' => 3.5]), 'Fractions', (string) $this->admin->id));
        // Re-saving the terms already in force is not a change.
        $this->assertThrowsInvalid('PAYG_PRICING_UNCHANGED', fn () => $this->settings->update($this->values(['commission_basis_points' => 500, 'max_fee_minor' => 10_000, 'minimum_topup_minor' => 50_000]), 'Same again', (string) $this->admin->id));

        $this->assertSame(0, PaygPricingSetting::query()->count());
        $this->assertSame(0, DB::table('commercial_platform_policy_audits')->where('action', 'payg_pricing_changed')->count());
    }

    public function test_each_change_is_an_immutable_audited_version_that_never_alters_an_earlier_one(): void
    {
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 400, 'reason' => 'Raise to 4%']))->assertOk()
            ->assertJsonPath('data.current.version', 1)->assertJsonPath('data.current.commission_basis_points', 400);
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 250, 'max_fee_minor' => 5_000, 'reason' => 'Promotion']))->assertOk()
            ->assertJsonPath('data.current.version', 2);

        $rows = PaygPricingSetting::query()->orderBy('version')->get();
        $this->assertSame([400, 250], $rows->pluck('commission_basis_points')->all());
        $this->assertSame('Raise to 4%', $rows[0]->reason);
        $this->assertSame((string) $this->admin->id, $rows[0]->created_by_id);
        $this->assertThrowsAccounting('PAYG_PRICING_IMMUTABLE', fn () => $rows[0]->fresh()->update(['commission_basis_points' => 1]));
        $this->assertThrowsAccounting('PAYG_PRICING_IMMUTABLE', fn () => $rows[0]->fresh()->delete());

        $audits = DB::table('commercial_platform_policy_audits')->where('action', 'payg_pricing_changed')->orderBy('created_at')->get();
        $this->assertCount(2, $audits);
        $this->assertSame(500, json_decode($audits[0]->old_values, true)['commission_basis_points']);
        $this->assertSame(400, json_decode($audits[0]->new_values, true)['commission_basis_points']);
        $this->assertSame('Promotion', $audits[1]->reason);

        $history = $this->actingAs($this->admin)->getJson(self::ENDPOINT)->json('data.history');
        $this->assertSame([2, 1, 0], array_column($history, 'version'));
        $this->assertSame(['current', 'superseded', 'superseded'], array_column($history, 'status'));
    }

    public function test_a_change_takes_effect_at_its_own_time_and_a_scheduled_one_can_be_replaced_before_it_starts(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $later = Carbon::parse('2026-12-10 00:00:00');
        $this->settings->update($this->values(['commission_basis_points' => 600]), 'From the 10th', (string) $this->admin->id, $later);

        $this->assertSame(500, $this->settings->effectiveAt()->commissionBasisPoints);
        $this->assertSame(600, $this->settings->effectiveAt($later)->commissionBasisPoints);
        $view = $this->settings->view();
        $this->assertSame(1, $view['scheduled']['version']);
        $this->assertSame('scheduled', $view['history'][0]['status']);

        // A correction for the same moment replaces the scheduled version before it ever applies.
        $this->settings->update($this->values(['commission_basis_points' => 450]), 'Typo fixed', (string) $this->admin->id, $later);
        $this->assertSame(450, $this->settings->effectiveAt($later)->commissionBasisPoints);
        $this->assertSame(['scheduled', 'replaced', 'current'], array_column($this->settings->view()['history'], 'status'));

        Carbon::setTestNow('2026-12-10 00:00:01');
        $this->assertSame(450, $this->settings->effectiveAt()->commissionBasisPoints);
        $this->assertSame(['current', 'superseded', 'superseded'], array_column($this->settings->view()['history'], 'status'));

        // History cannot be rewritten: nothing can be dated in the past.
        $this->assertThrowsInvalid('PAYG_PRICING_EFFECTIVE_PAST', fn () => $this->settings->update($this->values(['commission_basis_points' => 100]), 'Too early', (string) $this->admin->id, Carbon::parse('2026-12-05 00:00:00')));
    }

    // ---- reaching restaurants -------------------------------------------------------------------------------------

    public function test_new_restaurants_get_a_free_trial_then_the_paygterms_and_qr_web_orders_are_free(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->settings->update($this->values(['commission_basis_points' => 600, 'max_fee_minor' => 12_000]), 'Higher terms', (string) $this->admin->id);
        $business = $this->makeBusiness();

        $result = app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, now(), now()->addDays(14), (string) $this->admin->id);

        $this->assertSame(CommercialPricingProvisioner::APPLIED, $result);
        [$trial, $paid] = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('version')->get()->all();
        $this->assertSame([0, 'payg_trial', null], [$trial->rate_basis_points, $trial->pricing_source, $trial->maximum_fee_minor]);
        $this->assertSame([600, 'payg_global', 12_000], [$paid->rate_basis_points, $paid->pricing_source, $paid->maximum_fee_minor]);
        $this->assertSame(['whatsapp_ai'], $paid->billable_sources);
        $this->assertTrue($paid->effective_from->equalTo(now()->addDays(14)));
        $this->assertSame(PaygPricingSetting::query()->value('id'), $paid->payg_settings_version_id);

        // No pricing template is needed: the PAYG terms always exist.
        $this->assertTrue(DB::table('business_billing_modes')->where('business_id', $business->id)->exists());

        // QR and web orders are not part of PAYG pricing: nothing is held for them.
        $this->fund($business, 100_000);
        $qr = $this->order($business, 1_000, 'confirmed', 'web');
        $this->assertNull(app(WalletOrderLifecycle::class)->reserveForOrder($qr));
    }

    public function test_an_existing_prepaid_restaurant_moves_to_new_terms_at_its_next_accepted_order_while_earlier_orders_keep_their_rate(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $business = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $this->fund($business, 200_000);
        $lifecycle = app(WalletOrderLifecycle::class);

        $first = $this->order($business, 5_000, 'confirmed');
        $firstHold = $lifecycle->reserveForOrder($first);
        $this->assertSame(10_000, $firstHold['reservation']->amount_minor); // 5% of 5,000 = 250, capped at 100
        $oldVersionId = (string) $firstHold['reservation']->pricing_version_id;

        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->settings->update($this->values(['commission_basis_points' => 500, 'max_fee_minor' => 20_000]), 'New launch terms', (string) $this->admin->id);

        // Order 1 completes AFTER the change but is still priced with the version it was accepted under.
        $first->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = app(CommercialOrderBillingService::class)->process($first->id);
        $this->assertSame($oldVersionId, (string) $entry->pricing_version_id);
        $this->assertSame(10_000, $entry->fee_amount_minor);
        $this->assertSame(10_000, $lifecycle->settleForOrder($first->fresh(), $entry)['transaction']->amount_minor);

        // Order 2 is accepted after the effective time: the restaurant's pricing is refreshed and used.
        $second = $this->order($business, 5_000, 'confirmed');
        $secondHold = $lifecycle->reserveForOrder($second);
        $this->assertSame(20_000, $secondHold['reservation']->amount_minor); // 5% of 5,000 = 250, capped at 200
        $newVersion = BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($secondHold['reservation']->pricing_version_id);
        $this->assertNotSame($oldVersionId, (string) $newVersion->id);
        $this->assertSame([500, 20_000, 'payg_global', PaygPricingSetting::query()->value('id')], [$newVersion->rate_basis_points, $newVersion->maximum_fee_minor, $newVersion->pricing_source, $newVersion->payg_settings_version_id]);

        // The old version is closed, not edited; the first order's record is untouched.
        $old = BusinessBillingPricingVersion::withoutGlobalScopes()->findOrFail($oldVersionId);
        $this->assertSame([500, 10_000], [$old->rate_basis_points, $old->maximum_fee_minor]);
        $this->assertNotNull($old->effective_until);
        $this->assertSame(10_000, $entry->fresh()->fee_amount_minor);

        // Asking again does not create another version: the launch version and the refreshed one, nothing more.
        $third = $this->order($business, 1_000, 'confirmed');
        $lifecycle->reserveForOrder($third);
        $this->assertSame(2, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->where('pricing_source', 'payg_global')->count());
    }

    public function test_the_free_trial_stays_free_when_the_terms_change_and_the_new_terms_start_after_it(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $business = $this->prepaidRestaurant(approvedDaysAgo: 0); // trial runs 14 days from now
        $this->fund($business, 100_000);
        $lifecycle = app(WalletOrderLifecycle::class);

        $this->settings->update($this->values(['commission_basis_points' => 900, 'max_fee_minor' => 30_000]), 'Higher terms', (string) $this->admin->id);

        $duringTrial = $this->order($business, 5_000, 'confirmed');
        $hold = $lifecycle->reserveForOrder($duringTrial);
        $this->assertSame(0, $hold['reservation']->amount_minor);
        $this->assertSame('payg_trial', BusinessBillingPricingVersion::withoutGlobalScopes()->find($hold['reservation']->pricing_version_id)->pricing_source);

        // Completed after the trial: still free, because it was accepted during it.
        Carbon::setTestNow('2026-12-16 09:00:00');
        $duringTrial->update(['status' => 'completed', 'completed_at' => now()]);
        $this->assertSame(0, app(CommercialOrderBillingService::class)->process($duringTrial->id)->fee_amount_minor);

        // Accepted after the trial: the latest terms.
        $afterTrial = $this->order($business, 5_000, 'confirmed');
        $this->assertSame(30_000, $lifecycle->reserveForOrder($afterTrial)['reservation']->amount_minor); // 9% of 5,000 = 450, capped at 300
    }

    public function test_a_price_set_by_hand_for_one_restaurant_is_never_overwritten(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $business = $this->makeBusiness();
        app(BillingModeService::class)->assignToNewBusiness($business);
        $exception = app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 100, 'maximum_fee_minor' => 2_500, 'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => now()->subDays(10),
        ]);
        $this->fund($business, 100_000);

        $this->settings->update($this->values(['commission_basis_points' => 800, 'max_fee_minor' => 40_000]), 'Everyone else goes up', (string) $this->admin->id);
        $hold = app(WalletOrderLifecycle::class)->reserveForOrder($this->order($business, 5_000, 'confirmed'));

        $this->assertSame(2_500, $hold['reservation']->amount_minor); // its own 1%, capped at 25
        $this->assertSame((string) $exception->id, (string) $hold['reservation']->pricing_version_id);
        $this->assertSame(1, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_a_change_for_one_restaurant_creates_nothing_for_another_and_weekly_restaurants_are_untouched(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $prepaidA = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $prepaidB = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $weekly = $this->makeBusiness();
        $service = app(CommercialPricingVersionService::class);
        $weeklyVersion = $service->create($weekly->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 1000, 'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR',
            'effective_from' => now()->subWeek(),
        ]);
        $this->fund($prepaidA, 100_000);

        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->settings->update($this->values(['commission_basis_points' => 700]), 'Change', (string) $this->admin->id);
        app(WalletOrderLifecycle::class)->reserveForOrder($this->order($prepaidA, 1_000, 'confirmed'));

        // Only the restaurant that took an order refreshed its own pricing; nobody else's rows were touched.
        $this->assertSame(1, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $prepaidB->id)->where('pricing_source', 'payg_global')->count());
        $this->assertSame(2, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $prepaidA->id)->where('pricing_source', 'payg_global')->count());

        // A weekly-billed restaurant keeps exactly its price and its completion-time pricing.
        $this->assertSame(1, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $weekly->id)->count());
        $order = $this->order($weekly, 1_000, 'completed', 'web');
        $entry = app(CommercialOrderBillingService::class)->process($order->id);
        $this->assertSame((string) $weeklyVersion->id, (string) $entry->pricing_version_id);
        $this->assertSame(10_000, $entry->fee_amount_minor);
        $this->assertNull(BusinessBillingPricingVersion::withoutGlobalScopes()->find($weeklyVersion->id)->pricing_source);
        $start = now()->startOfDay();
        $this->assertSame(10_000, app(CommercialStatementService::class)->generateDraft($weekly->id, $start, $start->copy()->addDay())->gross_fee_minor);
    }

    // ---- the minimum top-up ---------------------------------------------------------------------------------------

    public function test_a_new_minimum_applies_only_to_claims_submitted_after_it_and_never_changes_a_pending_one(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $business = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $owner = User::factory()->create();
        $this->configureWalletReceivingAccounts(['jazzcash']);
        $topUps = app(WalletTopUpService::class);

        $pending = $topUps->submit($business, $this->claim(50_000, 'OLD-MIN-1001'), $this->proof('a'), (string) $owner->id);
        $this->assertSame(50_000, $pending->minimum_applied_minor);

        $this->settings->update($this->values(['minimum_topup_minor' => 100_000]), 'Raise the minimum', (string) $this->admin->id);

        // The pending claim keeps its amount and its recorded minimum, and is verified for exactly that amount.
        $this->assertSame([50_000, 50_000], [$pending->fresh()->amount_minor, $pending->fresh()->minimum_applied_minor]);
        $this->assertThrowsInvalid('WALLET_TOPUP_BELOW_MINIMUM', fn () => $topUps->submit($business, $this->claim(50_000, 'NEW-MIN-2002'), $this->proof('b'), (string) $owner->id));
        $this->assertSame(100_000, app(WalletService::class)->summary($business->id)['balance_minor'] + 100_000);
        $topUps->verify((string) $pending->id, (string) $this->admin->id);
        $this->assertSame(50_000, app(WalletService::class)->summary($business->id)['balance_minor']);

        $accepted = $topUps->submit($business, $this->claim(100_000, 'NEW-MIN-3003'), $this->proof('c'), (string) $owner->id);
        $this->assertSame(100_000, $accepted->minimum_applied_minor);

        // The restaurant's own wallet screen shows the minimum in force.
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/wallet')->assertOk()->assertJsonPath('data.minimum_topup_minor', 100_000);
    }

    public function test_a_scheduled_minimum_starts_only_at_its_effective_time(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $business = $this->prepaidRestaurant(approvedDaysAgo: 40);
        $owner = User::factory()->create();
        $this->configureWalletReceivingAccounts(['jazzcash']);
        $this->settings->update($this->values(['minimum_topup_minor' => 200_000]), 'From the 5th', (string) $this->admin->id, Carbon::parse('2026-12-05 00:00:00'));

        app(WalletTopUpService::class)->submit($business, $this->claim(50_000, 'BEFORE-5TH-1'), $this->proof('d'), (string) $owner->id);
        Carbon::setTestNow('2026-12-05 00:00:01');
        $this->assertThrowsInvalid('WALLET_TOPUP_BELOW_MINIMUM', fn () => app(WalletTopUpService::class)->submit($business, $this->claim(50_000, 'AFTER-5TH-1'), $this->proof('e'), (string) $owner->id));
    }

    // ---- helpers --------------------------------------------------------------------------------------------------

    private function makeBusiness(): Business
    {
        return Business::create([
            'name' => 'Dynamic '.uniqid(), 'slug' => 'dynamic-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    /** A restaurant approved N days ago as a new prepaid account (14-day trial from approval, priced by the PAYG terms of that day). */
    private function prepaidRestaurant(int $approvedDaysAgo): Business
    {
        $business = $this->makeBusiness();
        $approved = now()->subDays($approvedDaysAgo);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));

        return $business;
    }

    /** @return array<string, mixed> */
    private function values(array $overrides = []): array
    {
        return array_merge(['commission_basis_points' => 500, 'max_fee_minor' => 10_000, 'minimum_topup_minor' => 50_000], $overrides);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge($this->values(['commission_basis_points' => 350]), ['reason' => 'Test change'], $overrides);
    }

    private function order(Business $business, int $itemsPkr, string $status, string $source = 'whatsapp_ai'): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Dynamic Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $amount = number_format($itemsPkr, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'DYN-'.uniqid(), 'customer_id' => $customer->id, 'status' => $status,
            'fulfillment_type' => 'delivery', 'subtotal' => $amount, 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => $amount,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => $source, 'is_test' => false,
            'placed_at' => now()->subMinutes(5), 'completed_at' => $status === 'completed' ? now() : null,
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

    /** @return array<string, mixed> */
    private function claim(int $amountMinor, string $reference): array
    {
        return ['amount_minor' => $amountMinor, 'payment_method' => 'jazzcash', 'reference' => $reference, 'idempotency_key' => 'k-'.Str::uuid()];
    }

    private function proof(string $salt): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==').$salt);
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

    private function assertThrowsInvalid(string $code, callable $action): void
    {
        try {
            $action();
        } catch (InvalidArgumentException|CommercialAccountingException $exception) {
            $this->assertStringStartsWith($code, $exception->getMessage());

            return;
        }

        $this->fail("Expected {$code}.");
    }
}
