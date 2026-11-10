<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The SuperAdmin is told about prepaid wallet top-up claims, separately from weekly statement payments. */
class SuperAdminWalletTopUpNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    private function prepaidRestaurant(string $name = 'Wallet Hub'): array
    {
        $business = Business::create([
            'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)).'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        app(BillingModeService::class)->assignToNewBusiness($business);

        return [$owner, $business->fresh()];
    }

    private function claim(Business $business, User $submitter, int $amountMinor = 50_000, string $reference = 'JC-1', string $status = WalletTopUp::STATUS_PENDING): WalletTopUp
    {
        $unique = uniqid();

        return WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'jazzcash', 'reference' => $reference,
            'reference_key' => 'jazzcash:'.strtoupper($unique), 'status' => $status, 'idempotency_key' => 'k-'.$unique, 'minimum_applied_minor' => 50_000,
            'proof_disk' => 'local', 'proof_path' => 'private/commercial-payment-proofs/'.$business->id.'/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', 'k'.$unique), 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $submitter->id,
        ]);
    }

    private function notifications()
    {
        return $this->actingAs($this->admin)->getJson('/api/v1/superadmin/notifications')->assertOk();
    }

    public function test_a_pending_claim_appears_with_only_safe_fields_and_the_legacy_payments_are_unaffected(): void
    {
        [$owner, $business] = $this->prepaidRestaurant('Wallet Hub');
        $this->claim($business, $owner, 125_000, 'JC-77');

        $response = $this->notifications();
        $response->assertJsonPath('data.pending_wallet_topups.count', 1);
        $item = $response->json('data.pending_wallet_topups.items.0');
        $this->assertSame(['amount_formatted', 'amount_minor', 'business_id', 'business_name', 'currency', 'id', 'payment_method', 'reference', 'submitted_at'], collect($item)->keys()->sort()->values()->all());
        $this->assertSame([$business->id, 'Wallet Hub', 125_000, 'Rs. 1,250', 'PKR', 'jazzcash', 'JC-77'], [$item['business_id'], $item['business_name'], $item['amount_minor'], $item['amount_formatted'], $item['currency'], $item['payment_method'], $item['reference']]);
        $this->assertNotEmpty($item['submitted_at']);

        // Nothing about the proof or the storage leaks anywhere in the response.
        $body = json_encode($response->json());
        foreach (['proof', 'private/', 'sha256', 'idempotency', 'submitted_by'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }

        // The legacy list is unchanged and independent: still its own count and shape.
        $response->assertJsonPath('data.pending_payments.count', 0)->assertJsonPath('data.pending_payments.items', []);
        $weekly = Business::create(['name' => 'Weekly Cafe', 'slug' => 'weekly-cafe', 'type' => 'restaurant', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
        app(CommercialPaymentService::class)->submit($weekly->id, ['amount_minor' => 50_000, 'currency' => 'PKR', 'payment_method' => 'raast', 'external_reference' => 'WK-1'], (string) $owner->id);
        $this->notifications()->assertJsonPath('data.pending_payments.count', 1)->assertJsonPath('data.pending_wallet_topups.count', 1);
    }

    public function test_the_list_is_the_latest_ten_and_the_count_is_the_total(): void
    {
        [$owner, $business] = $this->prepaidRestaurant();
        foreach (range(1, 12) as $i) {
            $this->claim($business, $owner, 50_000 + $i, 'REF-'.$i);
        }

        $response = $this->notifications();
        $response->assertJsonPath('data.pending_wallet_topups.count', 12);
        $this->assertCount(10, $response->json('data.pending_wallet_topups.items'));
    }

    public function test_verified_rejected_and_reversed_claims_leave_the_pending_list_and_only_a_verification_credits_once(): void
    {
        [$owner, $business] = $this->prepaidRestaurant();
        $toVerify = $this->claim($business, $owner, 80_000, 'V-1');
        $toReject = $this->claim($business, $owner, 60_000, 'R-1');
        $this->notifications()->assertJsonPath('data.pending_wallet_topups.count', 2);
        $base = '/api/v1/superadmin/commercial-billing/wallet-topups/';
        $wallet = fn () => app(WalletService::class)->summary($business->id)['balance_minor'];
        $this->assertSame(0, $wallet());

        // Rejecting never credits.
        $this->actingAs($this->admin)->postJson($base.$toReject->id.'/reject', ['reason' => 'Money not received'])->assertOk();
        $this->assertSame(0, $wallet());
        $this->notifications()->assertJsonPath('data.pending_wallet_topups.count', 1);

        // Verifying credits exactly once, even if the same claim is verified again (a second admin, a double click).
        $this->actingAs($this->admin)->postJson($base.$toVerify->id.'/verify')->assertOk()->assertJsonPath('data.status', 'verified');
        $this->actingAs($this->admin)->postJson($base.$toVerify->id.'/verify');
        $this->assertSame(80_000, $wallet());
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'credit')->count());
        $this->notifications()->assertJsonPath('data.pending_wallet_topups.count', 0)->assertJsonPath('data.pending_wallet_topups.items', []);

        // A reversed claim is not pending either.
        $this->actingAs($this->admin)->postJson($base.$toVerify->id.'/reverse', ['reason' => 'Bank bounced it'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->notifications()->assertJsonPath('data.pending_wallet_topups.count', 0);
        $this->assertSame(0, $wallet());
    }

    public function test_only_a_superadmin_can_read_them(): void
    {
        [$owner, $business] = $this->prepaidRestaurant();
        $this->claim($business, $owner);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/superadmin/notifications')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/superadmin/notifications')->assertUnauthorized();
    }
}
