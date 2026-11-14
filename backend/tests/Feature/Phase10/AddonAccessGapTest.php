<?php

namespace Tests\Feature\Phase10;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 10: QA matrix scenarios that the coverage audit found missing for the add-on engine (purchases stay switched OFF in the
 * product; they are enabled here only inside the test, with TEST-ONLY terms — no real SKU, price or period is implied).
 *  - T28: a paid add-on keeps its paid expiry when the wallet later reaches zero.
 *  - T31: a manager (or any non-owner) cannot purchase; nothing is held or debited.
 *  - T27 (insufficient funds stays locked, nothing debited) is asserted again here with the wallet untouched and the ledger intact.
 */
class AddonAccessGapTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->seed(PlanSeeder::class);
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.addon_purchases_enabled' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_t28_a_paid_addon_keeps_its_paid_expiry_when_the_wallet_reaches_zero(): void
    {
        $business = $this->prepaidRestaurant(30);
        $this->sku('table_qr', ['table_ordering'], 99_900, 30);
        $this->fund($business, 99_900);
        $api = $this->actingAs($this->member($business, 'owner'))->withHeader('X-Business-Id', $business->id);

        $purchase = $api->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k-zero'])->assertStatus(201)->json('data');
        $wallet = app(WalletService::class)->summary((string) $business->id);
        $this->assertSame([0, 0], [$wallet['balance_minor'], $wallet['available_minor']], 'the purchase took the last of the wallet');

        $state = app(EntitlementResolver::class)->resolve($business->fresh(), 'table_ordering');
        $this->assertSame([Entitlement::PAID_ADDON, $purchase['period_ends_at']], [$state->state, $state->endsAt], 'the wallet at zero does not revoke what was paid for');
        // ...and a day later, still zero, still entitled until exactly the paid end.
        Carbon::setTestNow(now()->addDays(15));
        $this->assertSame(Entitlement::PAID_ADDON, app(EntitlementResolver::class)->resolve($business->fresh(), 'table_ordering')->state);
        Carbon::setTestNow(Carbon::parse($purchase['period_ends_at']));
        $this->assertSame(Entitlement::NOT_PURCHASED, app(EntitlementResolver::class)->resolve($business->fresh(), 'table_ordering')->state, 'then it locks');
        $this->assertTrue(app(WalletService::class)->verifyIntegrity((string) $business->id)['ok']);
    }

    public function test_t31_only_the_owner_can_purchase_and_a_refused_attempt_moves_no_money(): void
    {
        $business = $this->prepaidRestaurant(30);
        $this->sku('table_qr', ['table_ordering'], 99_900, 30);
        $this->fund($business, 150_000);
        $before = app(WalletService::class)->summary((string) $business->id);

        foreach (['manager', 'operator'] as $role) {
            $this->actingAs($this->member($business, $role))->withHeader('X-Business-Id', $business->id)
                ->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => "k-{$role}"])->assertForbidden();
        }
        $outsider = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($outsider)->withHeader('X-Business-Id', $business->id)->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k-out'])->assertForbidden();

        $this->assertSame($before, app(WalletService::class)->summary((string) $business->id));
        $this->assertSame([0, 0], [BusinessAddonPurchase::query()->count(), WalletTransaction::withoutGlobalScopes()->where('source_type', WalletService::SOURCE_ADDON)->count()]);
        // The owner can.
        $this->actingAs($this->member($business, 'owner'))->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k-owner'])->assertStatus(201);
    }

    public function test_t27_insufficient_funds_leaves_the_feature_locked_and_the_wallet_and_ledger_untouched(): void
    {
        $business = $this->prepaidRestaurant(30);
        $this->sku('table_qr', ['table_ordering'], 99_900, 30);
        $this->fund($business, 50_000);
        $before = app(WalletService::class)->summary((string) $business->id);
        $ledgerRows = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count();

        $this->actingAs($this->member($business, 'owner'))->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/billing/addons/table_qr/purchase', ['idempotency_key' => 'k-poor'])
            ->assertStatus(402)->assertJsonPath('error.code', 'ADDON_INSUFFICIENT_FUNDS');

        $this->assertSame($before, app(WalletService::class)->summary((string) $business->id));
        $this->assertSame($ledgerRows, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'no hold, no debit, no row');
        $this->assertSame(Entitlement::NOT_PURCHASED, app(EntitlementResolver::class)->resolve($business->fresh(), 'table_ordering')->state, 'stays locked');
    }

    private function prepaidRestaurant(int $approvedDaysAgo): Business
    {
        $business = Business::create([
            'name' => 'P10 '.uniqid(), 'slug' => 'p10-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        $approved = now()->subDays($approvedDaysAgo)->startOfSecond();
        $business->forceFill(['trial_started_at' => $approved, 'trial_ends_at' => $approved->copy()->addDays(14)])->save();
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14)));
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    /** @param list<string> $features */
    private function sku(string $sku, array $features, int $priceMinor, int $days): void
    {
        // TEST-ONLY terms: real SKUs, prices and periods await product approval.
        app(AddonCatalogService::class)->recordVersion($sku, 'Test '.$sku, $features, $priceMinor, $days, 'approved', now()->subDay(), 'TEST-ONLY', null, (string) $this->admin->id);
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $u = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp((string) $business->id, $topUp);
    }
}
