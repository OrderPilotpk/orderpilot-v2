<?php

namespace Tests\Feature\Phase8;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 8: GET /billing/summary and the restaurant's ledger are read-only reports of decisions made elsewhere, for owners and
 * managers of the restaurant only — the immutable trial, the exact wallet, the EFFECTIVE AI state (a top-up is offered only when
 * insufficient funds are the sole blocker), the commission terms a new order would pin, this month's settled commissions in the
 * restaurant's time zone, the commercial access decision (Phase 7, off by default) and the entitlements/add-on periods (Phase 6).
 */
class BillingSummaryApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- trial and wallet -------------------------------------------------------------------------------------------

    public function test_a_trial_restaurant_sees_its_exact_trial_end_its_trial_terms_and_a_trial_top_up_as_wallet_money(): void
    {
        [$owner, $business] = $this->restaurant(now()->addDays(3)->addHours(2));
        $this->fund($business, 150_000);
        $ledger = WalletTransaction::withoutGlobalScopes()->count();

        $data = $this->summary($owner, $business);

        $this->assertSame('2026-12-01T12:00:00+00:00', $data['server_time']);
        $this->assertSame(['state' => 'active', 'started_at' => '2026-11-20T14:00:00+00:00', 'ends_at' => '2026-12-04T14:00:00+00:00'], $data['trial']);
        $this->assertSame(['currency' => 'PKR', 'balance_minor' => 150_000, 'reserved_minor' => 0, 'available_minor' => 150_000, 'pending_topups' => 0], $data['wallet']);
        $this->assertSame(['new_orders_permitted' => true, 'reason_code' => 'AI_ON', 'top_up_resolves' => false], $data['ai_orders']);
        // During the trial a new order pins the trial's own 0% version; from its end, the paid terms (Phase 3: 5%, items only, no cap).
        $this->assertSame([0, 'payg_trial'], [$data['commission']['current']['rate_basis_points'], $data['commission']['current']['source']]);
        $this->assertSame([500, null, ['items'], ['whatsapp_ai']], [
            $data['commission']['after_trial']['rate_basis_points'], $data['commission']['after_trial']['maximum_fee_minor'],
            $data['commission']['after_trial']['eligible_value_components'], $data['commission']['after_trial']['billable_sources'],
        ]);
        $this->assertSame(['state' => 'not_applicable', 'reason_code' => 'LIFECYCLE_OFF', 'enforced' => false], array_intersect_key($data['commercial_access'], array_flip(['state', 'reason_code', 'enforced'])));
        $this->assertSame([false, []], [$data['addon_purchases_enabled'], $data['addon_periods']]);
        $this->assertSame('core', collect($data['entitlements'])->firstWhere('feature', 'ai_bot')['state']);
        $this->assertSame($ledger, WalletTransaction::withoutGlobalScopes()->count(), 'read-only');
    }

    public function test_the_trial_end_is_end_exclusive_to_the_second(): void
    {
        [$owner, $business] = $this->restaurant(now()->addSecond());
        $this->assertSame('active', $this->summary($owner, $business)['trial']['state']);
        Carbon::setTestNow(now()->addSecond());
        $data = $this->summary($owner, $business);
        $this->assertSame(['ended', null], [$data['trial']['state'], $data['commission']['after_trial']]);
        $this->assertSame(500, $data['commission']['current']['rate_basis_points'], 'from the trial end second, the paid terms');
    }

    // ---- P1: the effective AI state, and a top-up offered only when funds are the sole blocker ---------------------------

    public function test_ai_on_and_wallet_insufficient_is_the_only_case_where_a_top_up_resolves_it(): void
    {
        [$owner, $business] = $this->restaurant(now()->subDay());
        $this->fund($business, 10_000);
        app(WalletService::class)->reserve($business->id, 10_000, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'summary-hold');

        $data = $this->summary($owner, $business);
        $this->assertSame([10_000, 10_000, 0], [$data['wallet']['balance_minor'], $data['wallet']['reserved_minor'], $data['wallet']['available_minor']]);
        $this->assertSame(['new_orders_permitted' => false, 'reason_code' => 'PREPAID_TOP_UP_REQUIRED', 'top_up_resolves' => true], $data['ai_orders']);
        $this->assertSame('PREPAID_TOP_UP_REQUIRED', $this->workspace($owner, $business)['ai_disabled_reason']);
    }

    public function test_ai_switched_off_by_the_owner_is_never_explained_as_a_wallet_problem(): void
    {
        [$owner, $business] = $this->restaurant(now()->subDay(), aiOn: false);
        $data = $this->summary($owner, $business);
        $this->assertSame(0, $data['wallet']['available_minor'], 'the wallet is also empty');
        $this->assertSame(['new_orders_permitted' => false, 'reason_code' => 'AI_REQUESTED_DISABLED', 'top_up_resolves' => false], $data['ai_orders']);
        $this->assertSame('AI_REQUESTED_DISABLED', $this->workspace($owner, $business)['ai_disabled_reason']);
    }

    public function test_ai_switched_off_by_orderpilot_is_never_explained_as_a_wallet_problem(): void
    {
        [$owner, $business] = $this->restaurant(now()->subDay());
        $business->setFeatureOverride('ai_bot', false, 'Abuse review');
        $data = $this->summary($owner, $business->fresh());
        $this->assertSame(['new_orders_permitted' => false, 'reason_code' => 'ADMIN_OVERRIDE_DISABLED', 'top_up_resolves' => false], $data['ai_orders']);
        $this->assertSame('ADMIN_OVERRIDE_DISABLED', $this->workspace($owner, $business)['ai_disabled_reason']);
    }

    public function test_unreadable_pricing_is_never_explained_as_a_wallet_problem_and_no_rate_is_guessed(): void
    {
        [$owner, $business] = $this->restaurant(now()->subDay());
        $policy = \Mockery::mock(app(BusinessAccessPolicy::class))->makePartial();
        $policy->shouldReceive('admissionFloorMinor')->andReturn(null);
        $policy->shouldReceive('hasFundsForAnOrder')->andReturn(false);
        $this->app->instance(BusinessAccessPolicy::class, $policy);

        $data = $this->summary($owner, $business);
        $this->assertSame(['new_orders_permitted' => false, 'reason_code' => 'PRICING_UNAVAILABLE', 'top_up_resolves' => false], $data['ai_orders']);
        $this->assertSame('PRICING_UNAVAILABLE', $this->workspace($owner, $business)['ai_disabled_reason'], '/workspace no longer asks for a top-up either');
    }

    public function test_ai_on_with_a_funded_wallet_and_during_the_trial_reports_ai_on(): void
    {
        [$owner, $funded] = $this->restaurant(now()->subDay());
        $this->fund($funded, 50_000);
        $this->assertSame(['new_orders_permitted' => true, 'reason_code' => 'AI_ON', 'top_up_resolves' => false], $this->summary($owner, $funded)['ai_orders']);

        [$trialOwner, $trial] = $this->restaurant(now()->addDays(4));
        $this->assertSame(['new_orders_permitted' => true, 'reason_code' => 'AI_ON', 'top_up_resolves' => false], $this->summary($trialOwner, $trial)['ai_orders']);
        $this->assertNull($this->workspace($trialOwner, $trial)['ai_disabled_reason']);
    }

    // ---- commission: this month's settled commissions, net of refunds, in the restaurant's time zone ----------------------

    public function test_this_months_net_commissions_use_restaurant_time_zone_boundaries_and_count_refunds_when_posted(): void
    {
        // 2026-12-01 03:00 UTC = 08:00 in Karachi (UTC+5): the Karachi month began 2026-11-30 19:00 UTC.
        Carbon::setTestNow('2026-11-30 18:00:00');
        [$owner, $business] = $this->restaurant(now()->subDays(20));
        $this->fund($business, 500_000);
        $wallet = app(WalletService::class);
        $charge = function (int $fee, string $at) use ($business, $wallet): WalletTransaction {
            Carbon::setTestNow($at);
            $order = $this->order($business);
            $wallet->reserve($business->id, $fee, WalletService::SOURCE_ORDER, (string) $order->id, "hold-{$order->id}");

            return $wallet->settle($business->id, WalletService::SOURCE_ORDER, (string) $order->id, $fee, "settle-{$order->id}")['transaction'];
        };
        $november = $charge(7_000, '2026-11-30 18:59:59');   // 23:59:59 on 30 Nov in Karachi: last month
        $charge(10_000, '2026-11-30 19:00:00');              // 00:00:00 on 1 Dec in Karachi: this month (still November in UTC)
        $refunded = $charge(2_500, '2026-12-01 01:00:00');
        Carbon::setTestNow('2026-12-01 02:00:00');
        $wallet->reverse($business->id, (string) $refunded->id, 'incorrect charge', 'refund-1');
        $wallet->reverse($business->id, (string) $november->id, 'dispute upheld', 'refund-2'); // last month's charge, refunded now
        Carbon::setTestNow('2026-12-01 03:00:00');

        $month = $this->summary($owner, $business)['commission']['this_month'];
        $this->assertSame([
            'period_start' => '2026-11-30T19:00:00+00:00', 'period_end' => '2026-12-31T19:00:00+00:00', 'timezone' => 'Asia/Karachi',
            'gross_minor' => 12_500, 'refunded_minor' => 9_500, 'net_minor' => 3_000, 'charged_orders' => 2, 'refunds' => 2,
        ], $month);
    }

    // ---- transactions -----------------------------------------------------------------------------------------------

    public function test_the_ledger_can_be_filtered_by_kind_and_names_the_restaurants_own_references(): void
    {
        [$owner, $business] = $this->restaurant(now()->subDays(2));
        // One second apart: the ledger has second-precision timestamps and no sequence, so same-second rows have no order.
        $topUp = $this->fund($business, 50_000);
        $wallet = app(WalletService::class);
        $order = $this->order($business);
        Carbon::setTestNow(now()->addSecond());
        $wallet->reserve($business->id, 2_500, WalletService::SOURCE_ORDER, (string) $order->id, 'h');
        Carbon::setTestNow(now()->addSecond());
        $debit = $wallet->settle($business->id, WalletService::SOURCE_ORDER, (string) $order->id, 2_500, 's')['transaction'];
        Carbon::setTestNow(now()->addSecond());
        $wallet->reverse($business->id, (string) $debit->id, 'refund', 'r');
        $get = fn (string $kind) => $this->as($owner, $business)->getJson("/api/v1/billing/wallet/transactions?kind={$kind}")->assertOk()->json('data');

        $this->assertSame(['reversal', 'debit'], array_column($get('commissions'), 'type'));
        $this->assertSame([$order->order_number, (string) $debit->id], [$get('commissions')[0]['order_number'], $get('commissions')[0]['reverses_transaction_id']]);
        $this->assertSame(['reservation'], array_column($get('holds'), 'type'));
        $this->assertSame([['credit', WalletTopUp::withoutGlobalScopes()->findOrFail($topUp->source_id)->reference]], array_map(fn ($r) => [$r['type'], $r['reference']], $get('topups')));
        $this->assertCount(4, $get('all'));
        $this->assertSame([], $get('addons'));
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet/transactions?kind=everything')->assertStatus(422);
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet/transactions?per_page=2&page=2')->assertOk()
            ->assertJsonPath('meta.total', 4)->assertJsonPath('meta.last_page', 2)->assertJsonCount(2, 'data');
    }

    public function test_a_proof_is_offered_only_when_stored_and_never_across_restaurants(): void
    {
        [$owner, $business] = $this->restaurant(now()->subDays(2));
        [$otherOwner, $other] = $this->restaurant(now()->subDays(2));
        $mine = $this->fund($business, 50_000, proofPath: '');   // a claim whose proof file is not recorded
        $theirs = $this->fund($other, 50_000);

        $rows = $this->as($owner, $business)->getJson('/api/v1/billing/wallet/topups')->assertOk()->json('data');
        $this->assertSame([false], array_column($rows, 'has_proof'));
        $this->as($owner, $business)->get('/api/v1/billing/wallet/topups/'.$theirs->source_id.'/proof')->assertNotFound();
        $this->as($owner, $business)->getJson('/api/v1/billing/wallet/transactions')->assertOk()->assertJsonMissing(['id' => (string) $theirs->id]);
        $this->assertNotSame($mine->id, $theirs->id);
        $this->assertNotEmpty($otherOwner->id);
    }

    // ---- access -----------------------------------------------------------------------------------------------------

    public function test_only_the_restaurants_owner_and_manager_can_read_it(): void
    {
        [$owner, $business] = $this->restaurant(now()->addDays(5));
        [$otherOwner] = $this->restaurant(now()->addDays(5));
        $manager = $this->member($business, 'manager');
        $operator = $this->member($business, 'operator');

        $this->as($manager, $business)->getJson('/api/v1/billing/summary')->assertOk();
        $this->as($manager, $business)->getJson('/api/v1/billing/wallet/transactions')->assertOk();
        $this->as($operator, $business)->getJson('/api/v1/billing/summary')->assertForbidden();
        $this->as($operator, $business)->getJson('/api/v1/billing/wallet/transactions')->assertForbidden();
        $this->as($otherOwner, $business)->getJson('/api/v1/billing/summary')->assertForbidden();
        $this->as($owner, $business)->getJson('/api/v1/billing/summary')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/summary')->assertUnauthorized();
    }

    public function test_enforced_access_reports_the_server_deadline_never_a_default(): void
    {
        config(['commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => 72]); // TEST value
        [$owner, $business] = $this->restaurant(now()->subDay());
        $this->artisan('commercial:reconcile-access-lifecycle')->assertSuccessful();
        $access = $this->summary($owner, $business)['commercial_access'];
        $this->assertSame(['grace', true, '2026-12-04T12:00:00+00:00'], [$access['state'], $access['enforced'], $access['grace_ends_at']]);

        config(['commercial_billing.access_lifecycle.grace_hours' => null]);
        $unset = $this->summary($owner, $business)['commercial_access'];
        $this->assertSame([false, ['table_qr' => true, 'web' => true]], [$unset['enforced'], $unset['public_ordering']]);
    }

    /** The dashboard asks for WhatsApp usage WITHOUT a period: the server's own clock picks the UTC month, at the exact boundary. */
    public function test_whatsapp_usage_without_a_period_is_the_servers_current_utc_month_at_the_boundary(): void
    {
        [$owner, $business] = $this->restaurant(now()->subDays(2));
        Carbon::setTestNow('2026-12-31 23:59:59');
        $this->assertSame(['2026-12-01T00:00:00+00:00', '2027-01-01T00:00:00+00:00'], array_values(array_intersect_key(
            $this->as($owner, $business)->getJson('/api/v1/billing/whatsapp-usage')->assertOk()->json('data.period'), array_flip(['start', 'end']))));
        Carbon::setTestNow('2027-01-01 00:00:00');
        $period = $this->as($owner, $business)->getJson('/api/v1/billing/whatsapp-usage')->assertOk()->json('data.period');
        $this->assertSame(['2027-01-01T00:00:00+00:00', '2027-02-01T00:00:00+00:00'], [$period['start'], $period['end']]);
        $this->assertFalse($this->as($owner, $business)->getJson('/api/v1/billing/whatsapp-usage')->json('data.charged_to_wallet'));
    }

    public function test_a_weekly_restaurant_gets_no_wallet_and_no_commission_block(): void
    {
        $business = Business::create(['name' => 'Weekly '.uniqid(), 'slug' => 'weekly-'.uniqid(), 'type' => 'restaurant', 'is_active' => true, 'approval_status' => 'approved', 'plan' => 'Business']);
        $owner = $this->member($business, 'owner');
        $data = $this->summary($owner, $business);
        $this->assertSame(['legacy_weekly', null, null], [$data['billing_model'], $data['wallet'], $data['commission']]);
    }

    // --------------------------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Business} */
    private function restaurant(\DateTimeInterface $trialEndsAt, bool $aiOn = true): array
    {
        $business = Business::create([
            'name' => 'Summary '.uniqid(), 'slug' => 'summary-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved', 'metadata' => ['ai_active' => $aiOn],
        ]);
        $end = Carbon::instance($trialEndsAt);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $end->copy()->subDays(14), $end));
        $business->forceFill(['trial_started_at' => $end->copy()->subDays(14), 'trial_ends_at' => $end, 'ai_enabled' => $aiOn])->save();

        return [$this->member($business, 'owner'), $business->fresh()];
    }

    private function order(Business $business): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'C', 'phone' => '+92300'.random_int(1000000, 9999999)]);

        return RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'P8-'.Str::upper(Str::random(6)), 'customer_id' => $customer->id, 'status' => 'confirmed',
            'fulfillment_type' => 'pickup', 'subtotal' => '1000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '1000.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(),
        ]);
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function as(User $user, Business $business)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id);
    }

    /** @return array<string, mixed> */
    private function summary(User $user, Business $business): array
    {
        return $this->as($user, $business)->getJson('/api/v1/billing/summary')->assertOk()->json('data');
    }

    /** @return array<string, mixed> */
    private function workspace(User $user, Business $business): array
    {
        return $this->as($user, $business)->getJson('/api/v1/workspace')->assertOk()->json('data');
    }

    private function fund(Business $business, int $amountMinor, ?string $proofPath = null): WalletTransaction
    {
        $u = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => $proofPath ?? 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);

        return app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp)['transaction'];
    }
}
