<?php

namespace Tests\Feature\Phase1;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletInsufficientFundsException;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 1 TARGET specifications for BILLING_POLICY_CONTRACT_V1.md (decisions D1–D7, plan V1.1 §21).
 *
 * Every test is SKIPPED on purpose: it describes behaviour that later phases build, and would fail against develop 2e81c9e.
 * A skipped test is NOT a passing test. The phase that implements a rule removes the markTestSkipped() line (and deletes or
 * inverts the matching "legacy_" test in BillingBaselineCharacterizationTest) in the same PR. Do not delete a target to make
 * a phase "green"; change the contract first.
 *
 * Routes marked PROPOSED do not exist yet; their final shape is decided in the phase that builds them.
 */
#[Group('phase1-target')]
class BillingContractTargetSpecTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        $this->superAdmin = User::factory()->create(['is_superadmin' => true]);
        config(['commercial_billing.prepaid_enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pendingBusiness(): Business
    {
        $n = ++$this->seq.uniqid();
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Owner '.$n, 'email' => 'target'.$n.'@example.com', 'password' => 'Password123!',
            'business_name' => 'Target '.$n, 'business_type' => 'restaurant', 'address' => 'Plot 22, Saddar, Hyderabad',
            'phone' => '+9230011'.random_int(10000, 99999),
        ])->assertStatus(201);

        return Business::where('name', 'Target '.$n)->firstOrFail();
    }

    private function approve(Business $business, array $payload = [])
    {
        return $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $payload);
    }

    // ---- D3: one approval, fixed 14-day trial ----------------------------------------------------------------------

    /** D3 / plan §21.2: a second approval is 409 and changes nothing. */
    public function test_target_d3_repeat_approval_is_a_conflict_and_changes_nothing(): void
    {
        $this->markTestSkipped('PENDING Phase 2 (D3): approveBusiness has no state guard; see legacy_repeat_approval test.');

        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk();
        $before = [$business->fresh()->trial_ends_at->toIso8601String(), BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count()];

        Carbon::setTestNow('2026-11-10 09:00:00');
        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_ALREADY_APPROVED');

        $this->assertSame($before, [$business->fresh()->trial_ends_at->toIso8601String(), BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count()]);
    }

    /** D3: trial_days other than the fixed 14 is refused for new PAYG approvals. */
    public function test_target_d3_trial_days_override_is_unprocessable(): void
    {
        $this->markTestSkipped('PENDING Phase 2 (D3): trial_days is read unvalidated; see legacy_zero/negative_trial_days tests.');

        foreach ([0, -5, 7, 30] as $days) {
            $business = $this->pendingBusiness();
            $this->approve($business, ['trial_days' => $days])->assertStatus(422)->assertJsonValidationErrors('trial_days');
            $this->assertSame('pending', $business->fresh()->approval_status);
        }
    }

    /** D3 / T02 / T05: exactly 14 days from the single approval instant; end is exclusive. */
    public function test_target_d3_trial_is_exactly_fourteen_days_end_exclusive(): void
    {
        $this->markTestSkipped('PENDING Phase 2 (D3): trial length is a mutable platform setting today (0..365).');

        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk();
        $business = $business->fresh();
        $this->assertSame('2026-11-15 09:00:00', $business->trial_ends_at->format('Y-m-d H:i:s'));

        Carbon::setTestNow('2026-11-15 08:59:59');
        $this->assertFalse($business->fresh()->isTrialExpired());
        Carbon::setTestNow('2026-11-15 09:00:00');
        $this->assertTrue($business->fresh()->isTrialExpired());
    }

    /** T03: if pricing cannot be provisioned the approval does not commit (or lands in an explicit recoverable state). */
    public function test_target_t03_failed_provisioning_leaves_no_half_approved_business(): void
    {
        $this->markTestSkipped('PENDING Phase 2 (T03): approval is saved before provisioning, outside a transaction; see legacy_approval_commits test.');

        config(['commercial_billing.prepaid_enabled' => false]);
        $business = $this->pendingBusiness();
        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');
        $this->assertSame('pending', $business->fresh()->approval_status);
    }

    // ---- D4: subscription compatibility -----------------------------------------------------------------------------

    /** D4: a new PAYG approval keeps a compatibility Subscription at amount 0 that never bypasses trial expiry. */
    public function test_target_d4_payg_subscription_is_zero_amount_and_never_bypasses_trial(): void
    {
        $this->markTestSkipped('PENDING Phase 2 (D4): Business::isTrialExpired honours any active paid Subscription.');

        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk();
        $sub = Subscription::where('business_id', $business->id)->firstOrFail();
        $this->assertSame(0.0, (float) $sub->amount);

        $sub->forceFill(['status' => 'active', 'amount' => 24999.00])->save(); // an unrelated paid record must not matter
        Carbon::setTestNow('2026-11-15 09:00:00');
        $this->assertTrue($business->fresh()->isTrialExpired());
    }

    // ---- D5: negative wallet vs 0% trial orders ---------------------------------------------------------------------

    /** D5: a zero-amount hold succeeds on a negative wallet; any positive hold is still refused. */
    public function test_target_d5_zero_hold_is_allowed_on_a_negative_wallet_but_positive_is_not(): void
    {
        $this->markTestSkipped('PENDING Phase 2/3 (D5): WalletService::reserve refuses 0 when available < 0; see legacy_negative_wallet test.');

        $wallet = app(WalletService::class);
        $businessId = 'set-up-a-negative-wallet-as-in-the-legacy-test';
        $hold = $wallet->reserve($businessId, 0, WalletService::SOURCE_ORDER, 'trial-order', 'order:trial-order:reserve');
        $this->assertSame(0, $hold['amount_minor'] ?? 0);

        $this->expectException(WalletInsufficientFundsException::class);
        $wallet->reserve($businessId, 1, WalletService::SOURCE_ORDER, 'paid-order', 'order:paid-order:reserve');
    }

    // ---- D2 / §5.3: commission ---------------------------------------------------------------------------------------

    /** D2 / T07 / T08: new versions charge 5% on discounted items only, no cap: PKR 2,000 + PKR 200 delivery = PKR 100. */
    public function test_target_d2_new_versions_charge_five_percent_on_items_only_without_cap(): void
    {
        $this->markTestSkipped('PENDING Phase 3 (D2): eligible components are fixed at items+delivery and new versions carry the PKR 75 cap.');

        $terms = app(PaygPricingSettingsService::class)->defaults();
        $this->assertSame(500, $terms->commissionBasisPoints);
        $this->assertSame(['items'], PaygPricingSettingsService::ELIGIBLE_COMPONENTS);
        // Then: an order of PKR 2,000 items + PKR 200 delivery settles a debit of exactly 10_000 paisa; PKR 5,000 settles 25_000.
    }

    /** T12 / §5.3: admission compares the exact fee of this order to available funds; there is no PHP_INT_MAX fallback. */
    public function test_target_t12_uncapped_funded_restaurant_is_admitted_by_order_specific_check(): void
    {
        $this->markTestSkipped('PENDING Phase 3 (§5.3): maximumExposureMinor returns PHP_INT_MAX without a cap; see legacy_capless_override test.');

        $business = Business::firstOrFail();
        app(CommercialPricingVersionService::class);
        $this->assertTrue(app(BusinessAccessPolicy::class)->expiredPrepaidMayTakeAiOrders($business));
        $this->assertNotSame(PHP_INT_MAX, app(BusinessAccessPolicy::class)->maximumExposureMinor($business));
    }

    /** D1 / T06: an order created 1 second before trial end keeps 0% even when accepted and completed after the trial. */
    public function test_target_d1_order_created_before_trial_end_keeps_zero_percent(): void
    {
        $this->markTestSkipped('CHARACTERIZED, PENDING explicit end-to-end test in Phase 2: today the version is pinned at createFromCart (RestaurantOrderService.php:358). Phase 2 adds the boundary-second test through CheckoutService.');
    }

    // ---- D6: SuperAdmin full commission refund ---------------------------------------------------------------------

    /** D6: SuperAdmin-only full reversal of a settled commission, exactly once; owner forbidden; order status unchanged. */
    public function test_target_d6_superadmin_full_commission_refund_exactly_once(): void
    {
        $this->markTestSkipped('PENDING Phase 3 (D6): no refund endpoint exists; reverseSettlement has no caller. Route below is PROPOSED.');

        $businessId = 'business-with-a-completed-settled-whatsapp-ai-order';
        $orderId = 'its-order-id';
        $route = "/api/v1/superadmin/commercial-billing/businesses/{$businessId}/orders/{$orderId}/commission-refund";
        $body = ['reason_code' => 'incorrect_charge', 'reason' => 'Charged twice by mistake', 'idempotency_key' => 'refund-1'];

        $this->actingAs($this->superAdmin)->postJson($route, $body)->assertOk();
        $this->actingAs($this->superAdmin)->postJson($route, $body)->assertOk(); // replay: same result, no second credit
        // Then: exactly one wallet reversal row referencing the original debit; order status still 'completed'; audit row with actor+reason.
        // And: the restaurant owner gets 403 on the same route.
    }

    // ---- §4 / Phase 7: grace --------------------------------------------------------------------------------------

    /** T15: after 72h unfunded grace, new QR/web order intake is paused with a friendly message, not a 500. */
    public function test_target_t15_storefront_pauses_after_grace(): void
    {
        $this->markTestSkipped('PENDING Phase 7: no grace lifecycle; see legacy_expired_unfunded_prepaid_storefront test.');
    }

    /** Phase 2/8: during the trial a funded wallet must not be reported as insufficient. */
    public function test_target_trial_wallet_state_reflects_verified_funds(): void
    {
        $this->markTestSkipped('PENDING Phase 2 (access summary): see legacy_trial_wallet_state test.');

        $business = $this->pendingBusiness();
        $this->approve($business)->assertOk();
        $this->assertNotSame('insufficient', app(BusinessAccessPolicy::class)->status($business->fresh())['wallet_state']);
        $this->assertTrue(app(BillingModeService::class)->isPrepaid((string) $business->id));
        $this->assertNotNull(PaygPricingResolver::SOURCE_TRIAL);
    }
}
