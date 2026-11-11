<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/**
 * Trial-to-paid, end to end through the real endpoints: an expired-trial prepaid restaurant is shown as "trial expired"
 * in the SuperAdmin only until a wallet top-up is verified. Pending, rejected and reversed claims never count as paid.
 * The trial date and the separate wallet-sufficiency state are untouched, and Web/QR stay free of the wallet.
 */
class TrialToPaidReconciliationTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use RefreshDatabase;

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWalletReceivingAccounts();
        Storage::fake('local');
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_an_expired_prepaid_restaurant_becomes_paid_only_through_a_verified_top_up_and_a_reversal_undoes_it(): void
    {
        [$owner, $business] = $this->restaurant();
        [, $other] = $this->restaurant(); // a second expired prepaid restaurant that never pays
        $trialEndsAt = $business->trial_ends_at->toIso8601String();

        // 1. Trial expired, wallet empty: shown as trial expired, top-up required, no AI orders.
        $this->assertSuperAdminSees($business, expired: true);
        $this->assertSame(2, $this->kpis()['trial_expired_businesses']);
        $this->assertAccess($business, 'insufficient', 'PREPAID_TOP_UP_REQUIRED', ai: false);

        // 2. A pending claim is not a payment, and resubmitting it is idempotent.
        $first = $this->submitTopUp($owner, $business, 'TRIAL-PAID-1', 'k-1')->assertCreated();
        $replay = $this->submitTopUp($owner, $business, 'TRIAL-PAID-1', 'k-1')->assertSuccessful();
        $this->assertSame($first->json('data.id'), $replay->json('data.id')); // same claim back, nothing new created
        $this->assertSame(1, WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSuperAdminSees($business, expired: true);

        // 3. A rejected claim is not a payment either.
        $this->admin()->postJson($this->topUpUrl($first->json('data.id'), 'reject'), ['reason' => 'Reference not found'])->assertOk();
        $this->assertSuperAdminSees($business, expired: true);
        $this->assertAccess($business, 'insufficient', 'PREPAID_TOP_UP_REQUIRED', ai: false);

        // 4. A verified top-up converts the restaurant; verifying again credits nothing more.
        $second = $this->submitTopUp($owner, $business, 'TRIAL-PAID-2', 'k-2')->assertCreated();
        $this->admin()->postJson($this->topUpUrl($second->json('data.id'), 'verify'))->assertOk()->assertJsonPath('data.status', 'verified');
        $this->admin()->postJson($this->topUpUrl($second->json('data.id'), 'verify'))->assertOk();
        $this->assertSame(5_000_000, app(WalletService::class)->summary($business->id)['balance_minor']);

        $this->assertSuperAdminSees($business, expired: false);
        $this->assertSame(1, $this->kpis()['trial_expired_businesses']); // only the restaurant that never paid
        $this->assertSuperAdminSees($other, expired: true);              // another restaurant's payment never counts here
        $this->assertSame($trialEndsAt, $this->show($business)['trial_ends_at']); // the SuperAdmin still shows the real trial date
        $this->assertSame($trialEndsAt, Business::find($business->id)->trial_ends_at->toIso8601String()); // the trial date is kept
        $this->assertTrue(Business::find($business->id)->isTrialExpired()); // access still knows the trial ended
        $this->assertAccess($business, 'sufficient', 'PREPAID_FUNDED', ai: true);

        // 5. Spending the wallet down does not undo the payment: it is a separate wallet state, not "trial expired".
        $available = app(WalletService::class)->summary($business->id)['available_minor'];
        app(WalletService::class)->reserve($business->id, $available, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'hold-all');
        $this->assertSuperAdminSees($business, expired: false);
        $this->assertAccess($business, 'insufficient', 'PREPAID_TOP_UP_REQUIRED', ai: false);

        // 6. Reversing the only verified top-up means the money was not received: back to trial expired.
        $this->admin()->postJson($this->topUpUrl($second->json('data.id'), 'reverse'), ['reason' => 'Bank recalled the transfer'])->assertOk();
        $this->assertSuperAdminSees($business, expired: true);
        $this->assertSame(2, $this->kpis()['trial_expired_businesses']);
    }

    public function test_a_second_verified_top_up_keeps_the_restaurant_paid_when_the_first_is_reversed(): void
    {
        [$owner, $business] = $this->restaurant();
        $a = $this->submitTopUp($owner, $business, 'TWO-A', 'k-a')->assertCreated();
        $b = $this->submitTopUp($owner, $business, 'TWO-B', 'k-b')->assertCreated();
        $this->admin()->postJson($this->topUpUrl($a->json('data.id'), 'verify'))->assertOk();
        $this->admin()->postJson($this->topUpUrl($b->json('data.id'), 'verify'))->assertOk();
        $this->admin()->postJson($this->topUpUrl($a->json('data.id'), 'reverse'), ['reason' => 'Duplicate transfer'])->assertOk();

        $this->assertSuperAdminSees($business, expired: false);
    }

    public function test_an_empty_wallet_never_blocks_free_web_ordering_but_suspension_and_approval_still_do(): void
    {
        [, $business] = $this->restaurant();
        $this->menuItem($business);
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['available_minor']);

        $this->getJson('/api/v1/storefront/'.$business->slug.'/menu')->assertOk();
        $placed = $this->placeWebOrder($business)->assertCreated();
        $order = RestaurantOrder::withoutGlobalScopes()->findOrFail($placed->json('data.id'));
        $this->assertSame('web', $order->source);
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count()); // nothing held

        [, $suspended] = $this->restaurant(active: false);
        $this->menuItem($suspended);
        $this->assertNotSame(201, $this->placeWebOrder($suspended)->status());

        // As signup creates it: pending approval and not yet active.
        [, $pending] = $this->restaurant(approval: 'pending', active: false);
        $this->menuItem($pending);
        $this->assertNotSame(201, $this->placeWebOrder($pending)->status());
    }

    public function test_weekly_restaurants_keep_their_trial_expired_behaviour(): void
    {
        [, $weekly] = $this->restaurant(prepaid: false);

        $this->assertSuperAdminSees($weekly, expired: true);
        $this->assertSame('weekly', app(BusinessAccessPolicy::class)->status($weekly)['billing_mode']);
        $this->getJson('/api/v1/storefront/'.$weekly->slug.'/menu')->assertStatus(403)->assertJsonPath('error.code', 'TRIAL_EXPIRED');
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function assertSuperAdminSees(Business $business, bool $expired): void
    {
        $show = $this->show($business);
        $this->assertSame($expired ? 'trial_expired' : 'active', $show['status'], 'show status');
        $this->assertSame($expired, $show['is_trial_expired'], 'show flag');

        $expiredIds = collect($this->admin()->getJson('/api/v1/superadmin/businesses?status=trial_expired&per_page=100')->assertOk()->json('data.data'))->pluck('id');
        $activeIds = collect($this->admin()->getJson('/api/v1/superadmin/businesses?status=active&per_page=100')->assertOk()->json('data.data'))->pluck('id');
        $this->assertSame($expired, $expiredIds->contains((string) $business->id), 'trial_expired filter');
        $this->assertSame(! $expired, $activeIds->contains((string) $business->id), 'active filter');

        $row = collect($this->admin()->getJson('/api/v1/superadmin/businesses?per_page=100')->assertOk()->json('data.data'))->firstWhere('id', (string) $business->id);
        $this->assertSame($expired, $row['is_trial_expired'], 'list flag');

        $alerts = collect($this->admin()->getJson('/api/v1/superadmin/overview')->assertOk()->json('data.trial_alerts'))->pluck('business_id');
        $this->assertSame($expired, $alerts->contains((string) $business->id), 'trial alert');
    }

    private function assertAccess(Business $business, string $walletState, string $reason, bool $ai): void
    {
        $fresh = Business::find($business->id);
        $status = app(BusinessAccessPolicy::class)->status($fresh);
        $this->assertSame(['prepaid', 'expired', $walletState, $reason], [$status['billing_mode'], $status['trial_state'], $status['wallet_state'], $status['reason_code']]);
        $this->assertSame($ai, $fresh->isAiEnabled());
    }

    /** @return array<string, mixed> */
    private function kpis(): array
    {
        return $this->admin()->getJson('/api/v1/superadmin/overview')->assertOk()->json('data.kpis');
    }

    /** @return array<string, mixed> */
    private function show(Business $business): array
    {
        return $this->admin()->getJson('/api/v1/superadmin/businesses/'.$business->id)->assertOk()->json('data');
    }

    private function admin()
    {
        return $this->actingAs($this->admin);
    }

    private function topUpUrl(string $id, string $action): string
    {
        return '/api/v1/superadmin/commercial-billing/wallet-topups/'.$id.'/'.$action;
    }

    private function submitTopUp(User $owner, Business $business, string $reference, string $key)
    {
        $png = (base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true) ?: '').$reference;

        return $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->post('/api/v1/billing/wallet/topups', [
            'amount_minor' => 5_000_000, 'payment_method' => 'jazzcash', 'reference' => $reference, 'idempotency_key' => $key,
            'file' => UploadedFile::fake()->createWithContent('proof.png', $png),
        ], ['Accept' => 'application/json']);
    }

    /** @return array{0: User, 1: Business} */
    private function restaurant(bool $prepaid = true, string $approval = 'approved', bool $active = true): array
    {
        $business = Business::create([
            'name' => 'Trial '.++$this->seq.' '.uniqid(), 'slug' => 'trial-'.$this->seq.'-'.Str::lower(Str::random(6)), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'plan' => 'Business', 'is_active' => $active, 'approval_status' => $approval,
            'metadata' => [
                'ai_active' => true, 'opening_time' => '00:00', 'closing_time' => '00:00',
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
            ],
        ]);
        $business->forceFill(['trial_ends_at' => now()->subDays(3)->startOfSecond(), 'ai_enabled' => true])->save();
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);
        if ($prepaid) {
            app(BillingModeService::class)->assignToNewBusiness($business);
            $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        }

        return [$user, $business->fresh()];
    }

    private function menuItem(Business $business): MenuItem
    {
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Meals', 'sort_order' => 1]);

        return MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Platter', 'price' => 1500, 'is_available' => true]);
    }

    private function placeWebOrder(Business $business)
    {
        $item = MenuItem::withoutGlobalScopes()->where('business_id', $business->id)->firstOrFail();

        return $this->postJson('/api/v1/storefront/'.$business->slug.'/web-orders', [
            'fulfillment_type' => 'pickup', 'customer_name' => 'Ayesha', 'customer_phone' => '+923001234567', 'payment_method' => 'cod',
            'idempotency_key' => 'web-'.$business->id,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1, 'expected_unit_price' => 1500]],
        ]);
    }
}
