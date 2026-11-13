<?php

namespace Tests\Feature\Phase8;

use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 8: GET /billing/summary is a read-only snapshot of decisions made elsewhere, for owners and managers of the restaurant
 * only. It reports the immutable trial dates, the exact wallet figures, the AI admission status, the commercial access
 * decision (Phase 7, off by default) and the canonical entitlements/add-on periods (Phase 6), and writes nothing.
 */
class BillingSummaryApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_trial_restaurant_sees_its_exact_trial_end_and_a_trial_top_up_as_wallet_money(): void
    {
        [$owner, $business] = $this->restaurant(now()->addDays(3)->addHours(2));
        $this->fund($business, 150_000);
        $ledger = WalletTransaction::withoutGlobalScopes()->count();

        $data = $this->as($owner, $business)->getJson('/api/v1/billing/summary')->assertOk()->json('data');

        $this->assertSame('2026-12-01T12:00:00+00:00', $data['server_time']);
        $this->assertSame(['state' => 'active', 'started_at' => '2026-11-20T14:00:00+00:00', 'ends_at' => '2026-12-04T14:00:00+00:00'], $data['trial']);
        $this->assertSame(['currency' => 'PKR', 'balance_minor' => 150_000, 'reserved_minor' => 0, 'available_minor' => 150_000, 'pending_topups' => 0], $data['wallet']);
        $this->assertSame(['new_orders_permitted' => true, 'reason_code' => 'TRIAL_ACTIVE'], $data['ai_orders']);
        $this->assertSame(['state' => 'not_applicable', 'reason_code' => 'LIFECYCLE_OFF', 'enforced' => false], array_intersect_key($data['commercial_access'], array_flip(['state', 'reason_code', 'enforced'])));
        $this->assertSame(['table_qr' => true, 'web' => true], $data['commercial_access']['public_ordering']);
        $this->assertSame([false, []], [$data['addon_purchases_enabled'], $data['addon_periods']]);
        $this->assertSame('core', collect($data['entitlements'])->firstWhere('feature', 'ai_bot')['state']);
        $this->assertSame('payg', $data['billing_model']);
        $this->assertSame($ledger, WalletTransaction::withoutGlobalScopes()->count(), 'read-only');
    }

    public function test_after_the_trial_reserved_funds_reduce_available_and_an_empty_wallet_needs_a_top_up(): void
    {
        [$owner, $business] = $this->restaurant(now()->subDay());
        $this->fund($business, 10_000);
        app(WalletService::class)->reserve($business->id, 10_000, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'summary-hold');

        $data = $this->as($owner, $business)->getJson('/api/v1/billing/summary')->assertOk()->json('data');
        $this->assertSame('ended', $data['trial']['state']);
        $this->assertSame([10_000, 10_000, 0], [$data['wallet']['balance_minor'], $data['wallet']['reserved_minor'], $data['wallet']['available_minor']]);
        $this->assertSame(['new_orders_permitted' => false, 'reason_code' => 'PREPAID_TOP_UP_REQUIRED'], $data['ai_orders']);
    }

    public function test_the_trial_end_is_end_exclusive_to_the_second(): void
    {
        [$owner, $business] = $this->restaurant(now()->addSecond());
        $this->assertSame('active', $this->as($owner, $business)->getJson('/api/v1/billing/summary')->json('data.trial.state'));
        Carbon::setTestNow(now()->addSecond());
        $this->assertSame('ended', $this->as($owner, $business)->getJson('/api/v1/billing/summary')->json('data.trial.state'));
    }

    public function test_with_enforcement_on_the_server_deadline_is_reported_never_a_default(): void
    {
        config(['commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => 72]); // TEST value
        [$owner, $business] = $this->restaurant(now()->subDay());
        $this->artisan('commercial:reconcile-access-lifecycle')->assertSuccessful();

        $access = $this->as($owner, $business)->getJson('/api/v1/billing/summary')->json('data.commercial_access');
        $this->assertSame(['grace', true, '2026-12-04T12:00:00+00:00'], [$access['state'], $access['enforced'], $access['grace_ends_at']]);

        config(['commercial_billing.access_lifecycle.grace_hours' => null]);
        $unset = $this->as($owner, $business)->getJson('/api/v1/billing/summary')->json('data.commercial_access');
        // Without a configured length nothing is enforced and both public channels are reported open.
        $this->assertSame([false, ['table_qr' => true, 'web' => true]], [$unset['enforced'], $unset['public_ordering']]);
    }

    public function test_only_the_restaurants_owner_and_manager_can_read_it(): void
    {
        [$owner, $business] = $this->restaurant(now()->addDays(5));
        [$otherOwner] = $this->restaurant(now()->addDays(5));
        $manager = $this->member($business, 'manager');
        $operator = $this->member($business, 'operator');

        $this->as($manager, $business)->getJson('/api/v1/billing/summary')->assertOk();
        $this->as($operator, $business)->getJson('/api/v1/billing/summary')->assertForbidden();
        $this->as($otherOwner, $business)->getJson('/api/v1/billing/summary')->assertForbidden();
        $this->as($owner, $business)->getJson('/api/v1/billing/summary')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/summary')->assertUnauthorized();
    }

    public function test_a_weekly_restaurant_gets_no_wallet(): void
    {
        $business = Business::create(['name' => 'Weekly '.uniqid(), 'slug' => 'weekly-'.uniqid(), 'type' => 'restaurant', 'is_active' => true, 'approval_status' => 'approved', 'plan' => 'Business']);
        $owner = $this->member($business, 'owner');

        $data = $this->as($owner, $business)->getJson('/api/v1/billing/summary')->assertOk()->json('data');
        $this->assertSame(['legacy_weekly', null], [$data['billing_model'], $data['wallet']]);
    }

    // --------------------------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Business} */
    private function restaurant(\DateTimeInterface $trialEndsAt): array
    {
        $business = Business::create([
            'name' => 'Summary '.uniqid(), 'slug' => 'summary-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $end = Carbon::instance($trialEndsAt);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $end->copy()->subDays(14), $end));
        $business->forceFill(['trial_started_at' => $end->copy()->subDays(14), 'trial_ends_at' => $end])->save();

        return [$this->member($business, 'owner'), $business->fresh()];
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

    private function fund(Business $business, int $amountMinor): void
    {
        $u = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp);
    }
}
