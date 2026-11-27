<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialAuditRecord;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/** Manual wallet top-ups: claim with a private proof, independent SuperAdmin verification, one atomic credit. */
class WalletTopUpTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use RefreshDatabase;

    private User $admin;

    private int $fileCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWalletReceivingAccounts();
        Storage::fake('local');
        config(['commercial_billing.prepaid_enabled' => true]);
        config(['commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        $this->resetLedgerListeners();
        parent::tearDown();
    }

    // ---- submitting a claim ---------------------------------------------------------------------------------------

    public function test_an_owner_submits_a_claim_that_waits_for_verification_and_changes_nothing_yet(): void
    {
        [$owner, $business] = $this->businessWithMember('owner');

        $response = $this->submit($owner, $business, ['reference' => 'JC-77 12 34'])->assertCreated()
            ->assertJsonPath('data.status', WalletTopUp::STATUS_PENDING)
            ->assertJsonPath('data.amount_minor', 50_000)
            ->assertJsonPath('data.payment_method', 'jazzcash');

        // The restaurant is never shown where the proof is kept.
        $this->assertArrayNotHasKey('proof_path', $response->json('data'));
        $this->assertArrayNotHasKey('proof_sha256', $response->json('data'));

        $topUp = WalletTopUp::withoutGlobalScopes()->firstOrFail();
        $this->assertStringStartsWith('private/commercial-payment-proofs/'.$business->id.'/'.$topUp->id.'/', $topUp->proof_path);
        Storage::disk('local')->assertExists($topUp->proof_path);
        $this->assertSame(50_000, $topUp->minimum_applied_minor);
        $this->assertSame((string) $owner->id, $topUp->submitted_by_id);

        // Nothing is credited by a claim.
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->count());
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'wallet_topup_submitted')->where('business_id', $business->id)->exists());
    }

    public function test_a_top_up_above_the_maximum_is_refused_in_plain_words_and_the_maximum_itself_is_accepted(): void
    {
        [$owner, $business] = $this->businessWithMember('maximum');

        $response = $this->submit($owner, $business, ['amount_minor' => 100_000_001, 'reference' => 'BIG-1111'])->assertStatus(422)
            ->assertJsonPath('error.code', 'WALLET_TOPUP_ABOVE_MAXIMUM')
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
        $this->assertSame('The largest single top-up is PKR 1,000,000.00. Please enter a smaller amount.', $response->json('error.message'));
        $this->assertSame(0, WalletTopUp::withoutGlobalScopes()->count());

        $this->submit($owner, $business, ['amount_minor' => 100_000_000, 'reference' => 'BIG-2222', 'idempotency_key' => 'big-2'])->assertCreated();
    }

    public function test_the_minimum_top_up_method_reference_currency_and_proof_are_enforced(): void
    {
        [$owner, $business] = $this->businessWithMember('rules');

        $this->submit($owner, $business, ['amount_minor' => 49_999])->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_BELOW_MINIMUM')->assertJsonPath('error.message', 'The smallest top-up is PKR 500.00.');
        $this->submit($owner, $business, ['amount_minor' => 50_000])->assertCreated();
        $this->submit($owner, $business, ['payment_method' => 'cash', 'reference' => 'CASH-1111'])->assertStatus(422);
        $this->submit($owner, $business, ['currency' => 'USD', 'reference' => 'USD-1111'])->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_CURRENCY_INVALID');
        $this->submit($owner, $business, ['reference' => 'ab'])->assertStatus(422);
        $this->submit($owner, $business, ['reference' => '----'])->assertStatus(422);
        $this->submit($owner, $business, ['reference' => 'NOFILE-1111'], false)->assertStatus(422);
        $this->submit($owner, $business, ['reference' => 'TEXT-1111'], UploadedFile::fake()->createWithContent('proof.txt', 'not an image'))->assertStatus(422);
        $this->assertSame(1, WalletTopUp::withoutGlobalScopes()->count());
    }

    public function test_only_the_owner_can_submit_while_manager_can_look_and_operator_cannot_do_either(): void
    {
        [$owner, $business] = $this->businessWithMember('roles');
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $operator = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $operator->id, 'role' => 'operator', 'is_active' => true]);

        $this->submit($manager, $business)->assertForbidden();
        $this->submit($operator, $business)->assertForbidden();
        $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/wallet')->assertOk()
            ->assertJsonPath('data.minimum_topup_minor', 50_000)
            ->assertJsonPath('data.wallet.balance_minor', 0);
        $this->actingAs($operator)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/wallet')->assertForbidden();
        $this->assertSame(0, WalletTopUp::withoutGlobalScopes()->count());
    }

    public function test_a_payment_reference_or_proof_can_be_claimed_only_once_and_the_refusal_reveals_nothing(): void
    {
        [$ownerA, $businessA] = $this->businessWithMember('dup-a');
        [$ownerB, $businessB] = $this->businessWithMember('dup-b');
        $proof = $this->png('shared');
        $this->submit($ownerA, $businessA, ['reference' => 'TID 123-456 789', 'payment_method' => 'easypaisa'], $this->file($proof))->assertCreated();

        // Same transaction written differently, by the same restaurant or another one: refused, with a generic message.
        foreach ([[$ownerA, $businessA], [$ownerB, $businessB]] as [$user, $business]) {
            $response = $this->submit($user, $business, ['reference' => 'tid123456789', 'payment_method' => 'easypaisa', 'idempotency_key' => 'dup-'.$business->id])->assertStatus(422);
            $this->assertSame('WALLET_TOPUP_DUPLICATE', $response->json('error.code'));
            $this->assertStringNotContainsString('WALLET_TOPUP_DUPLICATE', (string) $response->json('error.message'));
            $this->assertStringNotContainsStringIgnoringCase('dup-a', $response->getContent());
        }
        // The same screenshot used for a different reference is refused too.
        $this->submit($ownerB, $businessB, ['reference' => 'OTHER-REF-1', 'payment_method' => 'easypaisa', 'idempotency_key' => 'dup-file'], $this->file($proof))->assertStatus(422);
        // The same reference by another method is a different transaction.
        $this->submit($ownerB, $businessB, ['reference' => 'TID123456789', 'payment_method' => 'jazzcash', 'idempotency_key' => 'other-method'])->assertCreated();

        $this->assertSame(2, WalletTopUp::withoutGlobalScopes()->count());
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_a_transaction_a_weekly_billed_restaurant_claimed_for_a_statement_cannot_also_fund_a_wallet(): void
    {
        [$prepaidOwner, $prepaid] = $this->businessWithMember('cross-prepaid');
        $legacy = Business::create(['name' => 'Legacy Co '.uniqid(), 'slug' => 'legacy-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
        app(CommercialPaymentService::class)->submit($legacy->id, ['amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'easypaisa', 'external_reference' => 'TID-998877'], 'legacy-owner');

        $this->submit($prepaidOwner, $prepaid, ['reference' => 'tid 998877', 'payment_method' => 'easypaisa'])->assertStatus(422);
        $this->assertSame(0, WalletTopUp::withoutGlobalScopes()->count());

        // And the other way round: a reference already claimed for a wallet cannot be used for a weekly statement payment.
        $this->submit($prepaidOwner, $prepaid, ['reference' => 'WALLET-REF-5544', 'payment_method' => 'jazzcash'])->assertCreated();
        $this->assertThrowsAccounting('COMMERCIAL_PAYMENT_REFERENCE_ALREADY_CLAIMED', fn () => app(CommercialPaymentService::class)->submit($legacy->id, ['amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'jazzcash', 'external_reference' => 'wallet ref 5544'], 'legacy-owner'));
    }

    public function test_repeating_a_submission_returns_the_first_claim_and_a_different_claim_under_one_key_is_refused(): void
    {
        [$owner, $business] = $this->businessWithMember('retry');
        $first = $this->submit($owner, $business, ['idempotency_key' => 'retry-1', 'reference' => 'RETRY-1111'])->assertCreated()->json('data.id');
        $again = $this->submit($owner, $business, ['idempotency_key' => 'retry-1', 'reference' => 'RETRY-1111'], $this->file($this->png('another-file')))->assertCreated()->json('data.id');

        $this->assertSame($first, $again);
        $this->assertSame(1, WalletTopUp::withoutGlobalScopes()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());

        $this->submit($owner, $business, ['idempotency_key' => 'retry-1', 'reference' => 'RETRY-1111', 'amount_minor' => 90_000])->assertStatus(422)
            ->assertJsonPath('error.code', 'WALLET_TOPUP_IDEMPOTENCY_CONFLICT');
    }

    // ---- verification and the credit --------------------------------------------------------------------------------

    public function test_verification_credits_the_wallet_exactly_once_however_often_it_is_repeated(): void
    {
        [$owner, $business] = $this->businessWithMember('verify');
        $id = $this->submit($owner, $business, ['amount_minor' => 120_000])->json('data.id');

        $this->actingAs($this->admin)->postJson($this->admin('verify', $id))->assertOk()
            ->assertJsonPath('data.status', WalletTopUp::STATUS_VERIFIED)
            ->assertJsonPath('data.verified_by_id', (string) $this->admin->id);
        $this->actingAs($this->admin)->postJson($this->admin('verify', $id))->assertOk();
        app(WalletTopUpService::class)->verify($id, (string) $this->admin->id);

        $summary = app(WalletService::class)->summary($business->id);
        $this->assertSame(120_000, $summary['balance_minor']);
        $credits = WalletTransaction::withoutGlobalScopes()->where('type', 'credit')->get();
        $this->assertCount(1, $credits);
        $this->assertSame($id, $credits[0]->source_id);
        $this->assertSame('wallet_topup', $credits[0]->source_type);
        $this->assertSame($credits[0]->id, WalletTopUp::withoutGlobalScopes()->find($id)->wallet_transaction_id);
        $this->assertTrue(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'wallet_topup_verified')->exists());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);

        // The restaurant sees the credit in its own history.
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/wallet/transactions')->assertOk()
            ->assertJsonPath('data.0.type', 'credit')->assertJsonPath('data.0.balance_after_minor', 120_000);
    }

    public function test_a_restaurant_can_never_verify_reject_or_reverse_its_own_claim(): void
    {
        [$owner, $business] = $this->businessWithMember('self');
        $id = $this->submit($owner, $business)->json('data.id');

        foreach (['verify', 'reject', 'reverse'] as $action) {
            $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->postJson($this->admin($action, $id), ['reason' => 'No'])->assertForbidden();
        }
        $this->assertSame(WalletTopUp::STATUS_PENDING, WalletTopUp::withoutGlobalScopes()->find($id)->status);

        // Even a SuperAdmin cannot verify a claim that they submitted themselves.
        $selfAdmin = User::factory()->create(['is_superadmin' => true]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $selfAdmin->id, 'role' => 'owner', 'is_active' => true]);
        $mine = $this->submit($selfAdmin, $business, ['reference' => 'SELF-ADMIN-1', 'idempotency_key' => 'self-admin'])->json('data.id');
        $this->actingAs($selfAdmin)->postJson($this->admin('verify', $mine))->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'WALLET_TOPUP_SELF_VERIFIED'));
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);
    }

    public function test_if_the_credit_cannot_be_posted_the_claim_stays_pending_and_nothing_is_credited(): void
    {
        [$owner, $business] = $this->businessWithMember('atomic');
        $id = $this->submit($owner, $business)->json('data.id');

        WalletTransaction::creating(function () {
            throw new \RuntimeException('ledger unavailable');
        });
        try {
            app(WalletTopUpService::class)->verify($id, (string) $this->admin->id);
            $this->fail('The verification should have failed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('ledger unavailable', $exception->getMessage());
        }
        $this->resetLedgerListeners();

        $topUp = WalletTopUp::withoutGlobalScopes()->find($id);
        $this->assertSame(WalletTopUp::STATUS_PENDING, $topUp->status);
        $this->assertNull($topUp->verified_by_id);
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->count());
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);

        // Once the ledger works again the same claim verifies normally.
        app(WalletTopUpService::class)->verify($id, (string) $this->admin->id);
        $this->assertSame(50_000, app(WalletService::class)->summary($business->id)['balance_minor']);
    }

    public function test_a_rejected_claim_credits_nothing_and_its_reference_can_be_claimed_again_correctly(): void
    {
        [$owner, $business] = $this->businessWithMember('reject');
        $id = $this->submit($owner, $business, ['reference' => 'REJ-5555', 'idempotency_key' => 'rej-1'])->json('data.id');

        $this->actingAs($this->admin)->postJson($this->admin('reject', $id), [])->assertStatus(422);
        $this->actingAs($this->admin)->postJson($this->admin('reject', $id), ['reason' => 'Amount does not match the bank statement'])->assertOk()
            ->assertJsonPath('data.status', WalletTopUp::STATUS_REJECTED)
            ->assertJsonPath('data.rejection_reason', 'Amount does not match the bank statement');
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['balance_minor']);

        $this->actingAs($this->admin)->postJson($this->admin('verify', $id))->assertStatus(422);
        $this->submit($owner, $business, ['reference' => 'REJ-5555', 'idempotency_key' => 'rej-2'], $this->file($this->png('corrected')))->assertCreated();
    }

    public function test_a_verified_top_up_can_be_reversed_once_and_its_reference_stays_blocked(): void
    {
        [$owner, $business] = $this->businessWithMember('reverse');
        $id = $this->submit($owner, $business, ['reference' => 'REV-9999', 'amount_minor' => 100_000])->json('data.id');

        $this->actingAs($this->admin)->postJson($this->admin('reverse', $id), ['reason' => 'Too early'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson($this->admin('verify', $id))->assertOk();
        $this->actingAs($this->admin)->postJson($this->admin('reverse', $id), [])->assertStatus(422);

        // 30,000 is already promised to an order when the bank recalls the transfer.
        app(WalletService::class)->reserve($business->id, 30_000, 'restaurant_order', 'order-1', 'hold-1');
        $this->actingAs($this->admin)->postJson($this->admin('reverse', $id), ['reason' => 'Bank recalled the transfer'])->assertOk()
            ->assertJsonPath('data.status', WalletTopUp::STATUS_REVERSED);
        $this->actingAs($this->admin)->postJson($this->admin('reverse', $id), ['reason' => 'Again'])->assertOk();

        $summary = app(WalletService::class)->summary($business->id);
        $this->assertSame(0, $summary['balance_minor']);
        $this->assertSame(-30_000, $summary['available_minor']);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('type', 'reversal')->count());
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('type', 'credit')->count());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($business->id)['ok']);

        $this->submit($owner, $business, ['reference' => 'REV-9999', 'idempotency_key' => 'rev-again'], $this->file($this->png('rev-new')))->assertStatus(422);
    }

    public function test_claims_only_move_along_the_allowed_states_and_never_change_what_was_claimed(): void
    {
        [$owner, $business] = $this->businessWithMember('states');
        $id = $this->submit($owner, $business)->json('data.id');
        $fresh = fn () => WalletTopUp::withoutGlobalScopes()->find($id);

        // A fresh copy for each attempt: a refused update leaves the rejected change on the object it was tried on.
        $this->assertThrowsAccounting('WALLET_TOPUP_IMMUTABLE', fn () => $fresh()->update(['amount_minor' => 1_000_000]));
        $this->assertThrowsAccounting('WALLET_TOPUP_IMMUTABLE', fn () => $fresh()->update(['reference' => 'CHANGED-1']));
        $this->assertThrowsAccounting('WALLET_TOPUP_STATE_INVALID', fn () => $fresh()->update(['status' => WalletTopUp::STATUS_REVERSED]));
        $this->assertThrowsAccounting('WALLET_TOPUP_IMMUTABLE', fn () => $fresh()->delete());

        app(WalletTopUpService::class)->verify($id, (string) $this->admin->id);
        $this->assertThrowsAccounting('WALLET_TOPUP_STATE_INVALID', fn () => $fresh()->update(['status' => WalletTopUp::STATUS_REJECTED]));
        $this->assertThrowsAccounting('WALLET_TOPUP_NOT_PENDING', fn () => app(WalletTopUpService::class)->reject($id, 'Too late', (string) $this->admin->id));
    }

    // ---- who can see what -------------------------------------------------------------------------------------------

    public function test_one_restaurant_cannot_see_or_download_anothers_claim_but_the_superadmin_sees_all(): void
    {
        [$ownerA, $businessA] = $this->businessWithMember('iso-a');
        [$ownerB, $businessB] = $this->businessWithMember('iso-b');
        $idA = $this->submit($ownerA, $businessA, ['reference' => 'ISO-A-1111'])->json('data.id');
        $idB = $this->submit($ownerB, $businessB, ['reference' => 'ISO-B-2222'])->json('data.id');

        $this->actingAs($ownerB)->withHeader('X-Business-Id', $businessB->id)->getJson('/api/v1/billing/wallet/topups/'.$idA)->assertNotFound();
        $this->actingAs($ownerB)->withHeader('X-Business-Id', $businessB->id)->getJson('/api/v1/billing/wallet/topups/'.$idA.'/proof')->assertNotFound();
        $this->actingAs($ownerB)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/wallet')->assertForbidden();
        $this->actingAs($ownerB)->withHeader('X-Business-Id', $businessB->id)->getJson('/api/v1/billing/wallet/topups')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $idB);

        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->get('/api/v1/billing/wallet/topups/'.$idA.'/proof')->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($this->admin)->getJson($this->admin('index', null))->assertOk()->assertJsonPath('meta.total', 2);
        $this->actingAs($this->admin)->getJson($this->admin('index', null).'?business_id='.$businessA->id)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.business_name', $businessA->name);
        $this->actingAs($this->admin)->get($this->admin('proof', $idB))->assertOk();
        $this->actingAs($ownerA)->getJson($this->admin('index', null))->assertForbidden();
    }

    public function test_wallet_top_ups_and_statement_payments_never_mix(): void
    {
        [$owner, $business] = $this->businessWithMember('separate');
        $id = $this->submit($owner, $business)->json('data.id');
        $this->actingAs($this->admin)->postJson($this->admin('verify', $id))->assertOk();

        // A verified top-up is not a statement payment: it is not listed there and the statement endpoints do not know it.
        $this->assertDatabaseCount('commercial_payments', 0);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/payments')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$id.'/verify', ['allocations' => [['statement_id' => (string) Str::uuid(), 'amount_minor' => 50_000]]])->assertNotFound();

        // A prepaid restaurant cannot submit a statement payment at all, and the wallet is untouched.
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->postJson('/api/v1/billing/payments', ['amount_minor' => 70_000, 'currency' => 'PKR', 'payment_method' => 'raast', 'external_reference' => 'STATEMENT-1'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'COMMERCIAL_PAYG_NO_STATEMENT_PAYMENTS'));
        $this->assertDatabaseCount('commercial_payments', 0);
        $this->assertSame(50_000, app(WalletService::class)->summary($business->id)['balance_minor']);
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->count());
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Business} */
    private function businessWithMember(string $suffix): array
    {
        $business = Business::create([
            'name' => 'Top-up '.$suffix.' '.uniqid(), 'slug' => 'topup-'.$suffix.'-'.uniqid(), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        // A new restaurant is prepaid from its approval.
        app(BillingModeService::class)->assignToNewBusiness($business);

        return [$owner, $business];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  UploadedFile|false|null  $file  null = a fresh valid proof, false = no file at all
     */
    private function submit(User $user, Business $business, array $overrides = [], UploadedFile|false|null $file = null)
    {
        $payload = array_merge([
            'amount_minor' => 50_000, 'payment_method' => 'jazzcash', 'reference' => 'REF-'.uniqid(),
            'idempotency_key' => 'key-'.uniqid(),
        ], $overrides);
        if ($file !== false) {
            $payload['file'] = $file ?? $this->file($this->png('auto-'.++$this->fileCounter.'-'.uniqid()));
        }

        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->post('/api/v1/billing/wallet/topups', $payload, ['Accept' => 'application/json']);
    }

    private function admin(string $action, ?string $id): string
    {
        $base = '/api/v1/superadmin/commercial-billing/wallet-topups';

        return match ($action) {
            'index' => $base,
            'show' => $base.'/'.$id,
            default => $base.'/'.$id.($action === 'proof' ? '/proof' : '/'.$action),
        };
    }

    private function file(string $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', $bytes);
    }

    /** A valid PNG that differs per $salt (the extra bytes sit after the image data), so every proof has its own hash. */
    private function png(string $salt): string
    {
        return (base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true) ?: '').$salt;
    }

    /** Removes any listener a test added to the ledger model and restores the model's own built-in rules. */
    private function resetLedgerListeners(): void
    {
        WalletTransaction::flushEventListeners();
        WalletTransaction::clearBootedModels();
    }

    private function assertThrowsAccounting(string $code, callable $action): void
    {
        try {
            $action();
        } catch (CommercialAccountingException $exception) {
            $this->assertStringStartsWith($code, $exception->getMessage());

            return;
        }

        $this->fail("Expected {$code}.");
    }
}
