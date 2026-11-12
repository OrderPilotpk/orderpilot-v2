<?php

namespace Tests\Feature\Phase1;

use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\EligibleOrderValueCalculator;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletInsufficientFundsException;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WalletTopUp;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use Tests\TestCase;

/**
 * Phase 1 characterization of the billing baseline at develop 2e81c9e (see PHASE_0_BASELINE.md, BILLING_POLICY_CONTRACT_V1.md).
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
        Carbon::setTestNow('2026-11-01 09:00:00');
        $business = $this->pendingBusiness();
        $this->assertNull($business->trial_ends_at);
        $this->assertSame('pending', $business->approval_status);
        $this->assertCount(0, $this->versions($business));

        Carbon::setTestNow('2026-11-05 09:00:00');
        $this->approve($business)->assertOk();
        $this->assertSame('2026-11-19 09:00:00', $business->fresh()->trial_ends_at->format('Y-m-d H:i:s'));
    }

    /** LEGACY (fixed by Phase 2, D3): approving an approved business again resets the trial but not the pricing. */
    public function test_legacy_repeat_approval_resets_the_trial_end_while_pricing_keeps_the_original_end(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk()->assertJsonPath('data.commercial_pricing', 'applied');
        $trialVersion = $this->versions($business)->firstWhere('pricing_source', PaygPricingResolver::SOURCE_TRIAL);
        $this->assertSame('2026-11-15 09:00:00', $trialVersion->effective_until->format('Y-m-d H:i:s'));

        // The prepaid business is no longer "new", so the provisioner takes the weekly-template branch, which checks the
        // template before ALREADY_PRICED: with no weekly template the SuperAdmin is told pricing is missing, which is false.
        Carbon::setTestNow('2026-11-10 09:00:00');
        $this->approve($business)->assertOk()->assertJsonPath('data.commercial_pricing', 'template_not_configured');

        $this->assertSame('2026-11-24 09:00:00', $business->fresh()->trial_ends_at->format('Y-m-d H:i:s'), 'access trial was extended');
        $this->assertSame('2026-11-15 09:00:00', $trialVersion->fresh()->effective_until->format('Y-m-d H:i:s'), 'pricing trial was not');
        Carbon::setTestNow('2026-11-20 09:00:00');
        $this->assertFalse($business->fresh()->isTrialExpired(), 'dashboard says trial while the paid version is in force');
    }

    /** LEGACY (fixed by Phase 2, D3/D4): trial_days=0 creates an active paid monthly subscription that disables trial expiry. */
    public function test_legacy_zero_trial_days_creates_a_paid_subscription_and_the_trial_never_expires(): void
    {
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business, ['plan_id' => 'business', 'trial_days' => 0])->assertOk();

        $sub = Subscription::where('business_id', $business->id)->firstOrFail();
        $this->assertSame('active', $sub->status);
        $this->assertSame('monthly', $sub->billing_cycle);
        $this->assertGreaterThan(0, (float) $sub->amount);

        Carbon::setTestNow('2027-02-01 09:00:00');
        $this->assertFalse($business->fresh()->isTrialExpired());
    }

    /** LEGACY (fixed by Phase 2, D3): trial_days is not validated; a negative value is accepted. */
    public function test_legacy_negative_trial_days_are_accepted(): void
    {
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-10 09:00:00');
        $this->approve($business, ['plan_id' => 'business', 'trial_days' => -5])->assertOk();
        $this->assertSame('2026-11-05 09:00:00', $business->fresh()->trial_ends_at->format('Y-m-d H:i:s'));
    }

    /** LEGACY (fixed by Phase 2, T03): approval commits even when no pricing could be provisioned. */
    public function test_legacy_approval_commits_without_any_pricing_when_the_template_is_missing(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $business = $this->pendingBusiness();

        $this->approve($business)->assertOk()->assertJsonPath('data.commercial_pricing', 'template_not_configured');

        $fresh = $business->fresh();
        $this->assertSame('approved', $fresh->approval_status);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertCount(0, $this->versions($business));
    }

    /** LEGACY (fixed by Phase 2, D4): any active paid Subscription disables trial expiry. */
    public function test_legacy_an_active_paid_subscription_bypasses_trial_expiry(): void
    {
        $business = $this->directPrepaidBusiness(-3);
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

    /** LEGACY (fixed by Phase 2/8): during the trial a funded wallet is reported as insufficient (trial version has no cap). */
    public function test_legacy_trial_wallet_state_is_insufficient_even_when_funded(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        $business = $this->pendingBusiness();
        $this->approve($business)->assertOk()->assertJsonPath('data.commercial_pricing', 'applied');
        $business = $business->fresh();
        $this->fund($business, 1_000_000);

        $this->assertSame(PHP_INT_MAX, $this->policy()->maximumExposureMinor($business));
        $status = $this->policy()->status($business);
        $this->assertSame('active', $status['trial_state']);
        $this->assertSame('insufficient', $status['wallet_state']);
        $this->assertSame('TRIAL_ACTIVE', $status['reason_code']);
    }

    /** INVARIANT (today): a normally priced, funded PAYG restaurant after its trial is admitted (cap 7500 ≤ funds). Contract T12 control. */
    public function test_a_capped_global_payg_restaurant_with_funds_is_admitted_after_the_trial(): void
    {
        $business = $this->directPrepaidBusiness(-1);
        $resolver = app(PaygPricingResolver::class);
        $terms = app(PaygPricingSettingsService::class)->effectiveAt(now()->subDays(20));
        app(CommercialPricingVersionService::class)->create((string) $business->id, $resolver->attributes($business, $terms, now()->subDays(20)));
        $this->fund($business, 10_000);

        $this->assertSame(7_500, $this->policy()->maximumExposureMinor($business));
        $this->assertTrue($this->policy()->hasFundsForAnOrder($business));
        $this->assertSame('PREPAID_FUNDED', $this->policy()->status($business)['reason_code']);
    }

    /** LEGACY (fixed by Phase 3, D2/T12): a capless override blocks a funded restaurant (PHP_INT_MAX exposure). */
    public function test_legacy_a_capless_override_blocks_a_funded_restaurant_after_the_trial(): void
    {
        $business = $this->directPrepaidBusiness(-1);
        app(CommercialPricingVersionService::class)->create((string) $business->id, [
            'rate_basis_points' => 200, 'minimum_fee_minor' => null, 'maximum_fee_minor' => null,
            'billable_sources' => ['whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount',
            'currency' => 'PKR', 'effective_from' => now()->subDays(20), 'effective_until' => null, 'pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE,
        ]);
        $this->fund($business, 10_000_000);

        $this->assertSame(PHP_INT_MAX, $this->policy()->maximumExposureMinor($business));
        $this->assertFalse($this->policy()->hasFundsForAnOrder($business));
        $this->assertFalse($this->policy()->expiredPrepaidMayTakeAiOrders($business));
        $this->assertSame('PREPAID_TOP_UP_REQUIRED', $this->policy()->status($business)['reason_code']);
    }

    /** LEGACY (fixed by Phase 7): an expired, unfunded prepaid restaurant keeps the public storefront (no grace lifecycle). */
    public function test_legacy_expired_unfunded_prepaid_storefront_stays_open(): void
    {
        $business = $this->directPrepaidBusiness(-30);
        $this->assertSame(0, app(WalletService::class)->summary((string) $business->id)['available_minor']);

        $this->assertTrue($this->policy()->canUseStorefront($business));
    }

    /** LEGACY (fixed by Phase 2/3, D5): a negative wallet refuses even a zero-amount (0% trial) hold. */
    public function test_legacy_a_negative_wallet_refuses_a_zero_amount_hold(): void
    {
        $business = $this->directPrepaidBusiness(10);
        $wallet = app(WalletService::class);
        $id = (string) $business->id;
        $topUp = $this->fund($business, 60_000);
        $wallet->reserve($id, 50_000, WalletService::SOURCE_ORDER, 'order-a', 'order:order-a:reserve');
        $wallet->settle($id, WalletService::SOURCE_ORDER, 'order-a', 50_000, 'order:order-a:settle');
        $wallet->reverseTopUpCredit($id, $topUp->fresh(), 'Phase 1 characterization: reversed transfer', (string) $this->superAdmin->id);
        $this->assertSame(-50_000, $wallet->summary($id)['available_minor']);

        $this->expectException(WalletInsufficientFundsException::class);
        $wallet->reserve($id, 0, WalletService::SOURCE_ORDER, 'order-trial', 'order:order-trial:reserve');
    }

    // ---- commission (contract §5, D2) --------------------------------------------------------------------------------

    /** LEGACY (changed by Phase 3, D2, forward-only): launch fallback terms are 3%, PKR 75 cap, PKR 500 minimum top-up. */
    public function test_legacy_launch_fallback_terms(): void
    {
        $terms = app(PaygPricingSettingsService::class)->defaults();
        $this->assertSame(300, $terms->commissionBasisPoints);
        $this->assertSame(7_500, $terms->maxFeeMinor);
        $this->assertSame(50_000, $terms->minimumTopupMinor);
        $this->assertSame(['whatsapp_ai'], PaygPricingSettingsService::BILLABLE_SOURCES);
        $this->assertSame(['items', 'delivery'], PaygPricingSettingsService::ELIGIBLE_COMPONENTS);
        $this->assertSame('after_discount', PaygPricingSettingsService::DISCOUNT_TREATMENT);
    }

    /** LEGACY (changed by Phase 3, D2): today's fee includes delivery and is capped at PKR 75. Old versions must keep doing this. */
    public function test_legacy_current_fee_includes_delivery_and_is_capped(): void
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

    /** LEGACY (fixed by Phase 3, D6): the commission reversal helper exists but nothing in app/ calls it. */
    public function test_legacy_reverse_settlement_has_no_caller_in_the_application(): void
    {
        $callers = collect(File::allFiles(app_path()))
            ->filter(fn ($file) => str_contains($file->getContents(), '->reverseSettlement('))
            ->map(fn ($file) => $file->getRelativePathname())->values()->all();

        $this->assertSame([], $callers);
    }

    // ---- AI cost (contract §6, invariant "no AI surcharge") ----------------------------------------------------------

    /** INVARIANT (P0, must stay green in every phase): the wallet has no AI source type, so no AI cost can debit it. */
    public function test_invariant_the_wallet_ledger_has_no_ai_source_type(): void
    {
        $sources = collect((new ReflectionClass(WalletService::class))->getConstants())
            ->filter(fn ($value, string $name) => str_starts_with($name, 'SOURCE_'))->values()->sort()->values()->all();

        $this->assertSame(['restaurant_order', 'wallet_topup'], $sources);
    }

    /** LEGACY (addressed by Phase 4/7): managed AI runtime is never spend-limited. */
    public function test_legacy_managed_ai_runtime_is_always_authorized(): void
    {
        $context = (new ReflectionClass(AiProviderCallContext::class))->newInstanceWithoutConstructor();
        $result = app(AiSpendAuthorizationService::class)->authorizeManagedRuntime($context, 'any-model', 10_000_000);

        $this->assertTrue($result->authorized);
    }
}
