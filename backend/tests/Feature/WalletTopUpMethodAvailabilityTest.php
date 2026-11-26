<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialReceivingAccount;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/** A restaurant is only ever offered, and only ever allowed to use, a top-up method SuperAdmin has set up and left active. */
class WalletTopUpMethodAvailabilityTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use RefreshDatabase;

    private User $admin;

    private int $files = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    /** @return array{0: User, 1: Business} */
    private function restaurant(string $role = 'owner'): array
    {
        $business = Business::create([
            'name' => 'Method Hub '.uniqid(), 'slug' => 'method-hub-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
        app(BillingModeService::class)->assignToNewBusiness($business);

        return [$user, $business->fresh()];
    }

    private function png(): string
    {
        return (base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true) ?: '').'m'.++$this->files;
    }

    private function submit(User $user, Business $business, string $method, array $over = [])
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->post('/api/v1/billing/wallet/topups', array_merge([
            'amount_minor' => 50_000, 'payment_method' => $method, 'reference' => 'REF-'.uniqid(), 'idempotency_key' => 'key-'.uniqid(),
            'file' => UploadedFile::fake()->createWithContent('proof.png', $this->png()),
        ], $over), ['Accept' => 'application/json']);
    }

    private function methods(User $user, Business $business): array
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/wallet')->assertOk()->json('data.payment_methods');
    }

    private function account(string $method): CommercialReceivingAccount
    {
        return CommercialReceivingAccount::query()->where('method', $method)->firstOrFail();
    }

    /** A new claim by an unavailable method is refused with a clear code and leaves no claim and no stored proof behind. */
    private function assertUnavailable(User $user, Business $business, string $method, array $over = []): void
    {
        $claims = WalletTopUp::withoutGlobalScopes()->count();
        $files = count(Storage::disk('local')->allFiles());

        $response = $this->submit($user, $business, $method, $over);

        $response->assertStatus(422);
        $this->assertSame('WALLET_TOPUP_METHOD_UNAVAILABLE', $response->json('error.code'));
        $this->assertStringStartsWith('This payment method is not available right now.', (string) $response->json('error.message'));
        $this->assertSame($claims, WalletTopUp::withoutGlobalScopes()->count(), 'No claim may be created.');
        $this->assertCount($files, Storage::disk('local')->allFiles(), 'No proof file may be stored for a refused claim.');
    }

    public function test_only_methods_with_an_active_account_are_offered_and_accepted(): void
    {
        [$owner, $business] = $this->restaurant();
        $this->configureWalletReceivingAccounts(['easypaisa']);

        $this->assertSame(['easypaisa'], $this->methods($owner, $business));
        $this->submit($owner, $business, 'easypaisa')->assertCreated()->assertJsonPath('data.status', WalletTopUp::STATUS_PENDING);

        // Not offered, so not accepted either: a client cannot bypass the dropdown.
        $this->assertUnavailable($owner, $business, 'jazzcash');
        $this->assertUnavailable($owner, $business, 'bank_transfer');
    }

    public function test_adding_or_deactivating_an_account_changes_availability_immediately(): void
    {
        [$owner, $business] = $this->restaurant();
        $this->configureWalletReceivingAccounts(['easypaisa']);
        $this->assertSame(['easypaisa'], $this->methods($owner, $business));

        $this->configureWalletReceivingAccounts(['jazzcash']);
        $this->assertEqualsCanonicalizing(['easypaisa', 'jazzcash'], $this->methods($owner, $business));
        $this->submit($owner, $business, 'jazzcash')->assertCreated();

        $this->account('easypaisa')->update(['is_active' => false]);
        $this->assertSame(['jazzcash'], $this->methods($owner, $business));
        $this->assertUnavailable($owner, $business, 'easypaisa');

        // A second active account keeps a method available; the last one going away removes it.
        $this->configureWalletReceivingAccounts(['easypaisa']);
        $this->assertEqualsCanonicalizing(['easypaisa', 'jazzcash'], $this->methods($owner, $business));
    }

    public function test_with_no_account_configured_nothing_is_offered_and_every_new_claim_is_refused(): void
    {
        [$owner, $business] = $this->restaurant();

        $this->assertSame([], $this->methods($owner, $business));
        foreach (['bank_transfer', 'jazzcash', 'easypaisa'] as $method) {
            $this->assertUnavailable($owner, $business, $method);
        }
    }

    public function test_an_incomplete_account_does_not_count_and_unsupported_methods_stay_refused(): void
    {
        [$owner, $business] = $this->restaurant();
        // Active but with no wallet number: nowhere to send money.
        CommercialReceivingAccount::query()->create(['method' => 'jazzcash', 'label' => 'JC', 'account_title' => 'OrderPilot', 'is_active' => true, 'display_order' => 0]);
        // Supported by the receiving-account list but not by the wallet.
        $this->configureWalletReceivingAccounts(['raast']);

        $this->assertSame([], $this->methods($owner, $business));
        $this->assertUnavailable($owner, $business, 'jazzcash');
        $this->submit($owner, $business, 'raast')->assertStatus(422);
        $this->assertSame(0, WalletTopUp::withoutGlobalScopes()->count());
    }

    public function test_an_identical_retry_still_returns_the_first_claim_after_its_account_was_switched_off(): void
    {
        [$owner, $business] = $this->restaurant();
        $this->configureWalletReceivingAccounts(['easypaisa']);
        $payload = ['amount_minor' => 70_000, 'reference' => 'RETRY-0001', 'idempotency_key' => 'same-key'];
        $first = $this->submit($owner, $business, 'easypaisa', $payload)->assertCreated()->json('data.id');

        $this->account('easypaisa')->update(['is_active' => false]);

        // The same claim again is the same claim; a different claim under that key is still refused; a brand new one is unavailable.
        $this->submit($owner, $business, 'easypaisa', $payload)->assertCreated()->assertJsonPath('data.id', $first);
        $this->submit($owner, $business, 'easypaisa', array_merge($payload, ['amount_minor' => 90_000]))->assertStatus(422);
        $this->assertUnavailable($owner, $business, 'easypaisa');
    }

    public function test_existing_claims_can_still_be_verified_rejected_and_reversed_when_their_account_is_gone(): void
    {
        [$owner, $business] = $this->restaurant();
        $this->configureWalletReceivingAccounts(['easypaisa', 'jazzcash']);
        $toVerify = $this->submit($owner, $business, 'easypaisa')->assertCreated()->json('data.id');
        $toReject = $this->submit($owner, $business, 'jazzcash')->assertCreated()->json('data.id');

        CommercialReceivingAccount::query()->update(['is_active' => false]);
        $this->assertSame([], $this->methods($owner, $business));

        $base = '/api/v1/superadmin/commercial-billing/wallet-topups/';
        $this->actingAs($this->admin)->postJson($base.$toVerify.'/verify')->assertOk()->assertJsonPath('data.status', 'verified');
        $this->assertSame(50_000, app(WalletService::class)->summary($business->id)['balance_minor']);
        $this->actingAs($this->admin)->postJson($base.$toReject.'/reject', ['reason' => 'Not received'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->actingAs($this->admin)->postJson($base.$toVerify.'/reverse', ['reason' => 'Bounced'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);
    }

    public function test_permissions_and_tenant_rules_are_unchanged(): void
    {
        [$owner, $business] = $this->restaurant();
        [$manager, $managed] = $this->restaurant('manager');
        $this->configureWalletReceivingAccounts(['easypaisa']);

        // A manager sees the same list but still cannot submit.
        $this->assertSame(['easypaisa'], $this->methods($manager, $managed));
        $this->submit($manager, $managed, 'easypaisa')->assertForbidden();

        // An owner cannot use another restaurant's workspace.
        $this->submit($owner, $managed, 'easypaisa')->assertForbidden();
        $this->assertSame(0, WalletTopUp::withoutGlobalScopes()->count());
    }
}
