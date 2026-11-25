<?php

namespace Tests\Feature\Phase1;

use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\EligibleOrderValueCalculator;
use App\Domain\CommercialBilling\Payg\PaygChannels;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingPricingVersion;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WalletTopUp;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use Tests\Support\ConfiguresCommercialPricingTemplate;
use Tests\TestCase;

/**
 * Characterization of the billing baseline at develop 2e81c9e (see PHASE_0_BASELINE.md, BILLING_POLICY_CONTRACT_V1.md).
 *
 * Phase 2 retired the legacy tests for repeat approval, unvalidated trial_days, approval without pricing, trial wallet_state
 * and the negative-wallet zero hold; Phase 3 retired the capless-override PHP_INT_MAX block and "reverseSettlement has no
 * caller". Their executable targets are in BillingContractTargetSpecTest.
 *
 * Every test here PASSES against today's code and records what the code does now. Two kinds:
 *  - INVARIANT: behaviour the contract keeps. A later phase must keep it green.
 *  - LEGACY (name starts with "legacy_"): behaviour the contract changes. The phase that fixes it (named in the docblock)
 *    must delete or invert the test in the same PR and enable the matching target in BillingContractTargetSpecTest.
 *    A legacy test failing in any other PR is a regression signal, not something to "fix" by editing the assertion.
 */
#[Group('phase1-characterization')]
class BillingBaselineCharacterizationTest extends TestCase
{
    use ConfiguresCommercialPricingTemplate;
    use RefreshDatabase;

    private User $superAdmin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        $this->superAdmin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function pendingBusiness(): Business
    {
        $n = ++$this->seq.uniqid();
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Owner '.$n, 'email' => 'owner'.$n.'@example.com', 'password' => 'Password123!',
            'business_name' => 'Phase One '.$n, 'business_type' => 'restaurant', 'address' => 'Plot 22, Saddar, Hyderabad',
            'phone' => '+9230011'.random_int(10000, 99999),
        ])->assertStatus(201);

        return Business::where('name', 'Phase One '.$n)->firstOrFail();
    }

    private function approve(Business $business, array $payload = ['plan_id' => 'business'])
    {
        return $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $payload);
    }

    private function directPrepaidBusiness(int $trialDays): Business
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        $business = Business::create([
            'name' => 'Direct '.++$this->seq, 'slug' => 'direct-'.$this->seq.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved', 'metadata' => ['ai_active' => true],
        ]);
        $business->forceFill(['trial_ends_at' => now()->addDays($trialDays), 'ai_enabled' => true])->save();
        app(BillingModeService::class)->assignToNewBusiness($business);
        $this->assertTrue(app(BillingModeService::class)->isPrepaid((string) $business->id));

        return $business->fresh();
    }

    private function fund(Business $business, int $amountMinor): WalletTopUp
    {
        $u = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->superAdmin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp((string) $business->id, $topUp);

        return $topUp;
    }

    private function policy(): BusinessAccessPolicy
    {
        return app(BusinessAccessPolicy::class);
    }

    private function versions(Business $business)
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('version')->get();
    }

    /** An in-memory order with raw decimal columns, as the calculator reads them. */
    private function order(array $lineTotals, string $delivery = '0.00', string $discount = '0.00'): RestaurantOrder
    {
        $items = collect($lineTotals)->map(fn (string $line) => (new RestaurantOrderItem)->setRawAttributes(['line_total' => $line], true));
        $total = number_format(array_sum(array_map('floatval', $lineTotals)) + (float) $delivery - (float) $discount, 2, '.', '');
        $order = (new RestaurantOrder)->setRawAttributes(['delivery_fee' => $delivery, 'discount' => $discount, 'total' => $total, 'source' => 'whatsapp_ai'], true);

        return $order->setRelation('items', $items);
    }

    private function currentFee(RestaurantOrder $order, BusinessBillingPricingVersion $version): int
    {
        $method = (new ReflectionClass(WalletOrderLifecycle::class))->getMethod('feeFor');

        return (int) $method->invoke(app(WalletOrderLifecycle::class), $order, $version);
    }

    // ---- approval & trial (contract §2, D3, D4) ----------------------------------------------------------------------

    /** INVARIANT: trial starts at approval, not signup; signup leaves no trial and no pricing. Contract T01/T05. */
    public function test_signup_starts_no_trial_and_approval_starts_it(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        Carbon::setTestNow('2026-11-01 09:00:00');
        $business = $this->pendingBusiness();
        $this->assertNull($business->trial_ends_at);
        $this->assertSame('pending', $business->approval_status);
        $this->assertCount(0, $this->versions($business));

        Carbon::setTestNow('2026-11-05 09:00:00');
        $this->approve($business)->assertOk();
        $this->assertSame('2026-11-19 09:00:00', $business->fresh()->trial_ends_at->format('Y-m-d H:i:s'));
    }

    /**
     * A NEW restaurant can no longer be approved onto weekly billing: with PAYG onboarding unavailable the approval is refused
     * (the former 0-day weekly approval that created a paid plan subscription is gone). Existing weekly restaurants keep theirs.
     */
    public function test_a_new_restaurant_cannot_be_approved_onto_weekly_billing(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $this->configureWeeklyPricingTemplate();
        $business = $this->pendingBusiness();
        $this->approve($business, ['plan_id' => 'business', 'trial_days' => 0])->assertStatus(409)->assertJsonPath('error.code', 'PAYG_ONBOARDING_UNAVAILABLE');

        $this->assertSame('pending', $business->fresh()->approval_status);
        $this->assertFalse(Subscription::where('business_id', $business->id)->exists());
    }

    /**
     * LEGACY, WEEKLY COHORT ONLY (kept by contract S-4): an active paid Subscription disables trial expiry of a weekly business.
     * For PAYG it no longer does (D4 target).
     */
    public function test_legacy_weekly_an_active_paid_subscription_bypasses_trial_expiry(): void
    {
        $business = $this->directPrepaidBusiness(-3);
        BusinessBillingMode::query()->where('business_id', $business->id)->delete(); // make it a weekly business
        $business = $business->fresh();
        $this->assertTrue($business->isTrialExpired());

        Subscription::create([
            'business_id' => $business->id, 'plan_id' => 'plan-business', 'status' => 'active', 'billing_cycle' => 'monthly',
            'amount' => 24999.00, 'currency' => 'PKR', 'starts_at' => now()->subMonth(), 'current_period_ends_at' => now()->addMonth(),
        ]);

        $this->assertFalse($business->fresh()->isTrialExpired());
    }

    // ---- wallet & access (contract §4, D5) ---------------------------------------------------------------------------

    /** INVARIANT: a verified top-up during the trial is credited at once and does not move the trial end. Contract T04. */
    public function test_a_top_up_verified_during_the_trial_is_credited_and_the_trial_end_is_unchanged(): void
    {
        $business = $this->directPrepaidBusiness(10);
        $trialEnd = $business->trial_ends_at->toIso8601String();

        $this->fund($business, 500_000);

        $this->assertSame(500_000, app(WalletService::class)->summary((string) $business->id)['available_minor']);
        $this->assertSame($trialEnd, $business->fresh()->trial_ends_at->toIso8601String());
        $this->assertFalse($business->fresh()->isTrialExpired());
    }

    /**
     * INVARIANT: a funded restaurant on the capped launch terms is admitted after its trial. Since the Phase 3 review the bot's
     * floor is the smallest fee an order can cost (1 paisa here), not the PKR 100 cap; the cap still bounds each fee.
     */
    public function test_a_capped_global_payg_restaurant_with_funds_is_admitted_after_the_trial(): void
    {
        $business = $this->directPrepaidBusiness(-1);
        $resolver = app(PaygPricingResolver::class);
        $terms = app(PaygPricingSettingsService::class)->effectiveAt(now()->subDays(20));
        app(CommercialPricingVersionService::class)->create((string) $business->id, $resolver->attributes($business, $terms, now()->subDays(20)));
        $this->fund($business, 10_000);

        $this->assertSame(1, $this->policy()->admissionFloorMinor($business));
        $this->assertTrue($this->policy()->hasFundsForAnOrder($business));
        $this->assertSame('PREPAID_FUNDED', $this->policy()->status($business)['reason_code']);
    }

    /**
     * INVARIANT (Phase 7, default-off activation): while COMMERCIAL_ACCESS_LIFECYCLE_MODE is off — the default — an expired,
     * unfunded prepaid restaurant keeps the public storefront exactly as before Phase 7. The grace / pause behaviour is the
     * T15 target (BillingContractTargetSpecTest), which runs with enforcement switched on explicitly.
     */
    public function test_while_the_access_lifecycle_is_off_an_expired_unfunded_prepaid_storefront_stays_open(): void
    {
        $this->assertSame('off', config('commercial_billing.access_lifecycle.mode'));
        $business = $this->directPrepaidBusiness(-30);
        $this->assertSame(0, app(WalletService::class)->summary((string) $business->id)['available_minor']);

        $this->assertTrue($this->policy()->canUseStorefront($business));
        $this->assertTrue(app(CommercialAccessLifecycle::class)->decide($business)->channelOpen('web'));
        $this->assertTrue(app(CommercialAccessLifecycle::class)->decide($business)->channelOpen('table_qr'));
    }

    // ---- commission (contract §5, D2) --------------------------------------------------------------------------------

    /**
     * INVARIANT (until the Phase 3 terms are activated): while COMMERCIAL_PAYG_COMMISSION_V2 is off, the built-in terms are still
     * the launch terms — 5%, PKR 100 cap (owner decision, 24 Nov 2026; they were 3% and PKR 75), items + delivery, PKR 500 minimum top-up. Deploying Phase 3 activates nothing.
     */
    public function test_while_the_commission_v2_switch_is_off_the_built_in_terms_are_the_launch_terms(): void
    {
        config(['commercial_billing.payg_commission_v2' => false]);
        $terms = app(PaygPricingSettingsService::class)->defaults();
        $this->assertSame(500, $terms->commissionBasisPoints);
        $this->assertSame(10_000, $terms->maxFeeMinor);
        $this->assertSame(50_000, $terms->minimumTopupMinor);
        $this->assertSame(['whatsapp_ai'], PaygChannels::DEFAULT_BILLABLE);
        $this->assertSame(['whatsapp_ai'], $terms->billableChannels);
        $this->assertSame(['items', 'delivery'], $terms->eligibleComponents);
        $this->assertSame(PaygPricingSettingsService::LAUNCH_ELIGIBLE_COMPONENTS, $terms->eligibleComponents);
        $this->assertSame('after_discount', PaygChannels::DEFAULT_DISCOUNT_BASIS);
        $this->assertSame('after_discount', $terms->discountBasis);
    }

    /** INVARIANT (D2 is forward-only): a price built from the launch terms keeps charging items + delivery, capped at PKR 75, forever. */
    public function test_a_launch_terms_price_keeps_charging_items_plus_delivery_capped(): void
    {
        $version = new BusinessBillingPricingVersion([
            'rate_basis_points' => 300, 'minimum_fee_minor' => null, 'maximum_fee_minor' => 7_500,
            'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'billable_sources' => ['whatsapp_ai'],
        ]);

        $this->assertSame(6_600, $this->currentFee($this->order(['2000.00'], '200.00'), $version), 'PKR 2,200 × 3% = PKR 66');
        $this->assertSame(6_000, $this->currentFee($this->order(['2000.00'], '200.00', '200.00'), $version), 'discount applied before the rate');
        $this->assertSame(7_500, $this->currentFee($this->order(['5000.00']), $version), 'PKR 150 capped at PKR 75');
    }

    /** INVARIANT: the calculator reads only items, delivery and discount; there is no tax or tip component. */
    public function test_the_eligible_value_has_no_tax_or_tip_component(): void
    {
        $result = app(EligibleOrderValueCalculator::class)->calculate($this->order(['1000.00', '500.00'], '150.00'), [
            'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount',
        ]);
        $this->assertSame(150_000, $result['eligible_value_minor']);
        $this->assertSame(['components', 'discount_treatment', 'items_minor', 'item_lines', 'delivery_minor', 'discount_minor', 'order_total_minor', 'eligible_value_minor'], array_keys($result['breakdown']));
    }

    // ---- AI cost (contract §6, invariant "no AI surcharge") ----------------------------------------------------------

    /** INVARIANT (P0, must stay green in every phase): the wallet has no AI source type, so no AI cost can debit it. */
    public function test_invariant_the_wallet_ledger_has_no_ai_source_type(): void
    {
        $sources = collect((new ReflectionClass(WalletService::class))->getConstants())
            ->filter(fn ($value, string $name) => str_starts_with($name, 'SOURCE_'))->values()->sort()->values()->all();

        // Phase 6 adds exactly one source: a paid add-on period (AddonPurchaseService, refused while add-on purchases are off).
        // Still an exact allow-list, so an AI (or Meta) source can never appear silently.
        $this->assertSame(['addon_purchase', 'restaurant_order', 'wallet_topup'], $sources);
        $this->assertEmpty(array_filter($sources, fn (string $s) => str_contains($s, 'ai') || str_contains($s, 'meta') || str_contains($s, 'whatsapp')));
    }

    /** LEGACY (addressed by Phase 4/7): managed AI runtime is never spend-limited. */
    public function test_legacy_managed_ai_runtime_is_always_authorized(): void
    {
        $context = (new ReflectionClass(AiProviderCallContext::class))->newInstanceWithoutConstructor();
        $result = app(AiSpendAuthorizationService::class)->authorizeManagedRuntime($context, 'any-model', 10_000_000);

        $this->assertTrue($result->authorized);
    }
}
