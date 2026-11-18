<?php

namespace Tests\Feature\Phase1;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletInsufficientFundsException;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ConfiguresCommercialPricingTemplate;
use Tests\TestCase;

/**
 * TARGET specifications for BILLING_POLICY_CONTRACT_V1.md (decisions D1–D7, plan V1.1 §21).
 *
 * Phase 2 (trial, approval, subscription compatibility, D5, access status) and Phase 3 (D2, T12, D6) targets are EXECUTABLE
 * and must pass.
 * Targets of later phases stay SKIPPED with the phase that will enable them: a skipped test is NOT a passing test. The phase
 * that implements a rule removes its markTestSkipped() line (and retires the matching "legacy_" characterization) in the
 * same PR. Do not delete a target to make a phase "green"; change the contract first.
 *
 * Routes marked PROPOSED do not exist yet; their final shape is decided in the phase that builds them.
 * D1 (price pinned at creation, both sides of the trial-end second) is executable in
 * WalletOrderIntegrationTest::test_the_price_is_pinned_at_creation_on_both_sides_of_the_trial_end_second.
 */
#[Group('phase1-target')]
class BillingContractTargetSpecTest extends TestCase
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

    private function versionCount(Business $business): int
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count();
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

    // ---- D3: one approval, fixed 14-day trial (Phase 2: executable) -------------------------------------------------

    /** D3 / plan §21.2: a second approval is 409 and changes nothing. */
    public function test_target_d3_repeat_approval_is_a_conflict_and_changes_nothing(): void
    {
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk();
        $snapshot = fn () => [
            $business->fresh()->trial_started_at->toIso8601String(), $business->fresh()->trial_ends_at->toIso8601String(), $this->versionCount($business),
            collect(Subscription::where('business_id', $business->id)->sole()->only(['status', 'amount', 'trial_ends_at', 'current_period_ends_at']))->map(fn ($v) => (string) $v)->all(),
        ];
        $before = $snapshot();

        Carbon::setTestNow('2026-11-10 09:00:00');
        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_ALREADY_APPROVED');
        $this->approve($business, ['trial_days' => 14])->assertStatus(409);

        $this->assertSame($before, $snapshot());
    }

    /** D3: trial_days other than the fixed 14 is refused for new PAYG approvals; 14 itself (or nothing) is accepted. */
    public function test_target_d3_trial_days_override_is_unprocessable(): void
    {
        foreach ([0, -5, 7, 30, '13', 'abc', 14.5] as $days) {
            $business = $this->pendingBusiness();
            $this->approve($business, ['trial_days' => $days])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR')->assertJsonStructure(['error' => ['details' => ['trial_days']]]);
            $fresh = $business->fresh();
            $this->assertSame(['pending', null, null, 0], [$fresh->approval_status, $fresh->trial_ends_at, $fresh->trial_started_at, $this->versionCount($business)], 'trial_days='.json_encode($days));
        }

        $this->approve($this->pendingBusiness(), ['trial_days' => 14])->assertOk();
        $this->approve($this->pendingBusiness(), ['trial_days' => '14'])->assertOk();
    }

    /** D3 / T-7: the configurable trial length (platform setting) never changes a PAYG trial. */
    public function test_target_d3_platform_trial_setting_does_not_govern_payg(): void
    {
        $this->actingAs($this->superAdmin)->postJson('/api/v1/superadmin/settings', ['defaults' => ['trialDays' => 30]])->assertOk();
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');

        $this->approve($business)->assertOk();

        $this->assertSame('2026-11-15 09:00:00', $business->fresh()->trial_ends_at->format('Y-m-d H:i:s'));
    }

    /** D3 / T02 / T05: exactly 14 days from the single approval instant; end is exclusive; pricing trial matches. */
    public function test_target_d3_trial_is_exactly_fourteen_days_end_exclusive(): void
    {
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk()->assertJsonPath('data.trial_started_at', '2026-11-01T09:00:00+00:00');
        $business = $business->fresh();
        $this->assertSame('2026-11-01 09:00:00', $business->trial_started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-15 09:00:00', $business->trial_ends_at->format('Y-m-d H:i:s'));
        $trialPrice = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->where('pricing_source', PaygPricingResolver::SOURCE_TRIAL)->sole();
        $this->assertSame([0, '2026-11-15 09:00:00'], [$trialPrice->rate_basis_points, $trialPrice->effective_until->format('Y-m-d H:i:s')], 'access trial and pricing trial end together');

        Carbon::setTestNow('2026-11-15 08:59:59');
        $this->assertFalse($business->fresh()->isTrialExpired());
        Carbon::setTestNow('2026-11-15 09:00:00');
        $this->assertTrue($business->fresh()->isTrialExpired());
    }

    /** D3 / T-3: once approved, the trial dates cannot be changed by any write path. */
    public function test_target_d3_trial_dates_are_immutable_after_approval(): void
    {
        $business = $this->pendingBusiness();
        $this->approve($business)->assertOk();
        $business = $business->fresh();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('TRIAL_DATES_IMMUTABLE');
        $business->forceFill(['trial_ends_at' => now()->addDays(60)])->save();
    }

    /** D3: archive → restore → approve again keeps the original trial; it is never restarted. */
    public function test_target_d3_restored_business_keeps_its_original_trial(): void
    {
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk();
        $end = $business->fresh()->trial_ends_at->toIso8601String();

        Carbon::setTestNow('2026-11-10 09:00:00');
        $this->actingAs($this->superAdmin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}")->assertOk();
        $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/restore")->assertOk();
        $this->assertSame('pending', Business::find($business->id)->approval_status);

        $this->approve($business)->assertOk()->assertJsonPath('data.commercial_pricing', 'already_priced');
        $this->assertSame($end, $business->fresh()->trial_ends_at->toIso8601String());
    }

    /** Concurrent approvals of one business: exactly one succeeds (row lock). Real parallel processes: PostgresBusinessApprovalConcurrencyTest. */
    public function test_target_d3_a_rejected_or_archived_business_cannot_be_approved_directly(): void
    {
        $business = $this->pendingBusiness();
        $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/reject")->assertOk();

        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_NOT_PENDING');
        $this->assertSame('rejected', $business->fresh()->approval_status);
    }

    /** T03: if pricing cannot be provisioned the approval does not commit; the business stays pending with no partial state. */
    public function test_target_t03_failed_provisioning_leaves_no_half_approved_business(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]); // PAYG onboarding unavailable: a new restaurant is refused, never weekly
        $business = $this->pendingBusiness();

        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'PAYG_ONBOARDING_UNAVAILABLE');

        $fresh = $business->fresh();
        $this->assertSame(['pending', false, null, null], [$fresh->approval_status, (bool) $fresh->is_active, $fresh->trial_ends_at, $fresh->trial_started_at]);
        $this->assertSame(0, $this->versionCount($business));
        $this->assertFalse(Subscription::where('business_id', $business->id)->exists());
        $this->assertFalse(app(BillingModeService::class)->isPrepaid((string) $business->id));

        config(['commercial_billing.prepaid_enabled' => true]);
        $this->approve($business)->assertOk(); // once PAYG onboarding is available, the same business approves normally
        $this->assertTrue(app(BillingModeService::class)->isPrepaid((string) $business->id));
    }

    /** A new restaurant's trial is always exactly 14 days: any other trial_days is a validation error. */
    public function test_target_d3_payg_trial_days_are_validated(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        foreach ([-5, 366, 'abc', 2.5, 3, 0] as $days) {
            $business = $this->pendingBusiness();
            $this->approve($business, ['trial_days' => $days])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR')->assertJsonStructure(['error' => ['details' => ['trial_days']]]);
            $this->assertSame('pending', $business->fresh()->approval_status);
        }
        $this->approve($this->pendingBusiness(), ['trial_days' => 14])->assertOk();
    }

    // ---- D4: subscription compatibility (Phase 2: executable) ---------------------------------------------------------

    /** D4: a new PAYG approval keeps a compatibility Subscription at amount 0 that never bypasses trial expiry. */
    public function test_target_d4_payg_subscription_is_zero_amount_and_never_bypasses_trial(): void
    {
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk();
        $sub = Subscription::where('business_id', $business->id)->firstOrFail();
        $this->assertSame(['trialing', 0.0], [$sub->status, (float) $sub->amount]);

        $sub->forceFill(['status' => 'active', 'amount' => 24999.00])->save(); // an unrelated paid record must not matter
        Carbon::setTestNow('2026-11-15 09:00:00');
        $this->assertTrue($business->fresh()->isTrialExpired());
        $this->assertFalse($business->fresh()->isTrialActive());
    }

    /** D4 / S-5: the legacy expiry job never expires a PAYG compatibility record (it would switch off plan features). */
    public function test_target_d4_subscription_expiry_job_skips_payg(): void
    {
        $business = $this->pendingBusiness();
        $this->approve($business)->assertOk();

        Carbon::setTestNow(now()->addDays(30));
        $this->artisan('app:check-subscription-expirations')->assertSuccessful();

        $this->assertSame('trialing', Subscription::where('business_id', $business->id)->sole()->status);
    }

    // ---- D5: negative wallet vs 0% trial orders (Phase 2: executable) ------------------------------------------------

    /** D5: a zero-amount hold succeeds on a negative wallet; any positive hold is still refused. */
    public function test_target_d5_zero_hold_is_allowed_on_a_negative_wallet_but_positive_is_not(): void
    {
        $business = $this->pendingBusiness();
        $this->approve($business)->assertOk();
        $id = (string) $business->id;
        $wallet = app(WalletService::class);
        $topUp = $this->fund($business->fresh(), 60_000);
        $wallet->reserve($id, 50_000, WalletService::SOURCE_ORDER, 'order-a', 'order:order-a:reserve');
        $wallet->settle($id, WalletService::SOURCE_ORDER, 'order-a', 50_000, 'order:order-a:settle');
        $wallet->reverseTopUpCredit($id, $topUp->fresh(), 'Reversed bank transfer', (string) $this->superAdmin->id);
        $this->assertSame(-50_000, $wallet->summary($id)['available_minor']);

        $wallet->reserve($id, 0, WalletService::SOURCE_ORDER, 'trial-order', 'order:trial-order:reserve');
        $this->assertSame(['balance_minor' => -50_000, 'reserved_minor' => 0, 'available_minor' => -50_000], array_intersect_key($wallet->summary($id), array_flip(['balance_minor', 'reserved_minor', 'available_minor'])));
        $this->assertSame(['ok' => true, 'issues' => []], $wallet->verifyIntegrity($id));

        $this->expectException(WalletInsufficientFundsException::class);
        $wallet->reserve($id, 1, WalletService::SOURCE_ORDER, 'paid-order', 'order:paid-order:reserve');
    }

    // ---- access status (Phase 2: executable) --------------------------------------------------------------------------

    /** During the trial a funded wallet is not reported as insufficient; an empty one is (it could not pay the first paid order). */
    public function test_target_trial_wallet_state_reflects_verified_funds(): void
    {
        $business = $this->pendingBusiness();
        $this->approve($business)->assertOk();
        $business = $business->fresh();
        $policy = app(BusinessAccessPolicy::class);

        $this->assertSame(['active', 'insufficient', 'TRIAL_ACTIVE'], array_values(array_intersect_key($policy->status($business), array_flip(['trial_state', 'wallet_state', 'reason_code']))));

        $this->fund($business, 100_000);
        $status = $policy->status($business);
        $this->assertSame(['active', 'sufficient', 'TRIAL_ACTIVE'], [$status['trial_state'], $status['wallet_state'], $status['reason_code']]);
        $this->assertSame(1, $policy->admissionFloorMinor($business), 'the smallest fee of the first paid order after the trial (launch terms, no minimum)');
        $this->assertTrue($status['new_ai_orders_permitted'] === $business->isAiEnabled());
    }

    // ---- D2 / §5.3: commission (Phase 3: executable) ------------------------------------------------------------------

    /** D2 / T07 / T08: new versions charge 5% on discounted items only, no cap: PKR 2,000 + PKR 200 delivery = PKR 100. */
    public function test_target_d2_new_versions_charge_five_percent_on_items_only_without_cap(): void
    {
        config(['commercial_billing.payg_commission_v2' => true]); // implemented, activated only by this switch
        $terms = app(PaygPricingSettingsService::class)->defaults();
        $this->assertSame([500, null, ['items']], [$terms->commissionBasisPoints, $terms->maxFeeMinor, $terms->eligibleComponents]);

        $business = $this->pendingBusiness();
        $this->approve($business)->assertOk();
        $paid = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->where('pricing_source', PaygPricingResolver::SOURCE_GLOBAL)->sole();
        $this->assertSame([500, null, ['items']], [(int) $paid->rate_basis_points, $paid->maximum_fee_minor, $paid->eligible_value_components]);

        $fee = fn (string $items, string $delivery) => $this->feeWith($paid, $items, $delivery);
        $this->assertSame(10_000, $fee('2000.00', '200.00'), 'PKR 2,000 items + PKR 200 delivery → PKR 100');
        $this->assertSame(25_000, $fee('5000.00', '0.00'), 'PKR 5,000 → PKR 250, no PKR 75 cap');
        // End to end (hold, settlement, debit): Phase3\CommissionAdmissionRefundTest.
    }

    /** T12 / §5.3: an uncapped, funded restaurant is admitted; there is no PHP_INT_MAX fallback. */
    public function test_target_t12_uncapped_funded_restaurant_is_admitted_by_order_specific_check(): void
    {
        config(['commercial_billing.payg_commission_v2' => true]);
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk();
        Carbon::setTestNow('2026-11-20 09:00:00'); // trial over
        $business = $business->fresh();
        $policy = app(BusinessAccessPolicy::class);

        $this->assertSame(1, $policy->admissionFloorMinor($business), 'no cap: the bot is admitted from any positive balance');
        $this->assertFalse($policy->expiredPrepaidMayTakeAiOrders($business));
        $this->fund($business, 1);
        $this->assertTrue($policy->expiredPrepaidMayTakeAiOrders($business->fresh()));
        $this->assertSame('PREPAID_FUNDED', $policy->status($business->fresh())['reason_code']);
        // The exact fee of each order is then held atomically at creation; an order the wallet cannot cover is refused alone
        // (Phase3\CommissionAdmissionRefundTest::test_an_order_the_wallet_cannot_cover_is_refused_alone_and_the_restaurant_stays_open).
    }

    // ---- D6: SuperAdmin full commission refund (Phase 3: executable) -------------------------------------------------

    /** D6: SuperAdmin-only full reversal of a settled commission, exactly once; owner forbidden; order status unchanged. */
    public function test_target_d6_superadmin_full_commission_refund_exactly_once(): void
    {
        $business = $this->pendingBusiness();
        $this->approve($business)->assertOk();
        $this->fund($business->fresh(), 50_000);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Refund Customer', 'phone' => '+923009998877']);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'D6-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'completed',
            'fulfillment_type' => 'pickup', 'subtotal' => '2000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '2000.00',
            'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => now(),
        ]);
        $wallet = app(WalletService::class);
        $wallet->reserve((string) $business->id, 10_000, WalletService::SOURCE_ORDER, (string) $order->id, 'order:'.$order->id.':reserve');
        $wallet->settle((string) $business->id, WalletService::SOURCE_ORDER, (string) $order->id, 10_000, 'order:'.$order->id.':settle');

        $route = "/api/v1/superadmin/commercial-billing/businesses/{$business->id}/orders/{$order->id}/commission-refund";
        $body = ['reason_code' => 'incorrect_charge', 'reason' => 'Charged twice by mistake', 'idempotency_key' => 'refund-1-target'];

        $this->actingAs($this->superAdmin)->postJson($route, $body)->assertOk()->assertJsonPath('data.replayed', false);
        $this->actingAs($this->superAdmin)->postJson($route, $body)->assertOk()->assertJsonPath('data.replayed', true); // replay: no second credit
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->count());
        $this->assertSame(50_000, $wallet->summary((string) $business->id)['balance_minor']);
        $this->assertSame('completed', $order->fresh()->status);

        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->actingAs($owner)->postJson($route, $body)->assertStatus(403);
    }

    private function feeWith(BusinessBillingPricingVersion $version, string $items, string $delivery): int
    {
        $order = (new RestaurantOrder)->setRawAttributes(['delivery_fee' => $delivery, 'discount' => '0.00', 'total' => number_format((float) $items + (float) $delivery, 2, '.', ''), 'source' => 'whatsapp_ai'], true)
            ->setRelation('items', collect([(new RestaurantOrderItem)->setRawAttributes(['line_total' => $items], true)]));
        $method = (new \ReflectionClass(WalletOrderLifecycle::class))->getMethod('feeFor');

        return (int) $method->invoke(app(WalletOrderLifecycle::class), $order, $version);
    }

    // ---- §4 / Phase 7: grace -------------------------------------------------------------------------------------------

    /**
     * T15 (executable since Phase 7): once an unfunded grace elapses, new web order intake is paused with a friendly message,
     * not a 500, and an accepted order is safe. The lifecycle is default-off; the test switches enforcement on and uses the
     * PROPOSED 72 hours (contract §15.3) as a test value only. Full coverage: Phase7\CommercialAccessLifecycleTest.
     */
    public function test_target_t15_storefront_pauses_after_grace(): void
    {
        config(['commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => 72]);
        // The real path: signup, SuperAdmin approval (14-day trial), and the trial ending with an empty wallet.
        $business = $this->pendingBusiness();
        Carbon::setTestNow('2026-11-01 09:00:00');
        $this->approve($business)->assertOk();
        Carbon::setTestNow('2026-11-15 09:00:00');
        $business = $business->fresh();
        $this->assertTrue($business->isTrialExpired());
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], [
            'opening_time' => '00:00', 'closing_time' => '00:00', 'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
        ])])->save();
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Mains', 'sort_order' => 1]);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Karahi', 'price' => 1500, 'is_available' => true]);
        $order = fn (string $key) => $this->postJson("/api/v1/storefront/{$business->slug}/web-orders", [
            'fulfillment_type' => 'pickup', 'customer_name' => 'Guest', 'customer_phone' => '+923001234567', 'payment_method' => 'cod',
            'idempotency_key' => $key, 'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
        ]);
        $this->artisan('commercial:reconcile-access-lifecycle')->assertSuccessful(); // grace starts now

        $accepted = $order('during-grace')->assertCreated();
        Carbon::setTestNow(now()->addHours(72));
        $order('after-grace')->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED')
            ->assertJsonPath('error.message', 'This restaurant is not taking online orders right now. Please contact the restaurant directly.');
        $order('during-grace')->assertOk()->assertJsonPath('data.id', $accepted->json('data.id')); // the accepted order is safe
        $this->getJson("/api/v1/storefront/{$business->slug}/menu")->assertOk()->assertJsonPath('data.restaurant.onlineOrdering.web', false);
    }
}
