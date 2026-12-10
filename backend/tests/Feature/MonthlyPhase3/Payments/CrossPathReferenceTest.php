<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialPayment;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * One bank transaction funds one operation across EVERY financial path (spec §9.4, §25.2): wallet top-ups, legacy statement payments,
 * subscription payments, refunds and payment exceptions, in BOTH directions. PAYG behaviour is otherwise unchanged.
 */
class CrossPathReferenceTest extends TestCase
{
    use PaymentFixtures;
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
        config(['commercial_billing.prepaid_enabled' => true]);
    }

    /** @return array{0: Business, 1: User} a prepaid (PAYG) restaurant and its owner */
    private function paygBusiness(): array
    {
        $business = $this->makeBusiness();
        $this->markPrepaid($business);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$business, $owner];
    }

    private function topUp(User $owner, Business $business, string $reference, string $method = 'bank_transfer')
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true).'salt'.(++$this->seq).Str::random(6);

        return $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->post('/api/v1/billing/wallet/topups', [
            'amount_minor' => 50000, 'payment_method' => $method, 'reference' => $reference, 'idempotency_key' => 'tu-'.Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('p.png', $png),
        ], ['Accept' => 'application/json']);
    }

    public function test_a_subscription_reference_cannot_fund_a_wallet_top_up_and_a_rejection_frees_it(): void
    {
        [$sb, $so, , $invoice] = $this->monthlyBusiness();
        [$pb, $po] = $this->paygBusiness();
        $payment = $this->pending($so, $sb, $invoice, ['reference' => 'HBL-ABC 12345']);

        $this->topUp($po, $pb, 'hbl abc-12345')->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_DUPLICATE');
        $this->assertSame(0, WalletTopUp::withoutGlobalScopes()->count());

        $this->adminPost($this->admin(), 'payments/'.$payment->id.'/reject', ['reason' => 'x'])->assertOk();
        $this->topUp($po, $pb, 'hbl abc-12345')->assertCreated();
    }

    public function test_a_verified_and_a_reversed_subscription_payment_keep_blocking_the_wallet(): void
    {
        [$sb, $so, , $invoice] = $this->monthlyBusiness();
        [$pb, $po] = $this->paygBusiness();
        $admin = $this->admin();
        $payment = $this->pending($so, $sb, $invoice, ['reference' => 'KEEP-111111']);
        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $this->topUp($po, $pb, 'KEEP-111111')->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_DUPLICATE');
        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'x'])->assertOk();
        $this->topUp($po, $pb, 'KEEP-111111')->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_DUPLICATE');
    }

    public function test_a_wallet_top_up_reference_cannot_fund_a_subscription_payment_and_a_rejected_top_up_frees_it(): void
    {
        [$sb, $so, , $invoice] = $this->monthlyBusiness();
        [$pb, $po] = $this->paygBusiness();
        $this->topUp($po, $pb, 'WAL-777788')->assertCreated();

        $this->submit($so, $sb, $invoice, ['reference' => 'wal 777788'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_REFERENCE_ALREADY_CLAIMED');
        $this->assertSame(0, SubscriptionPayment::query()->count());

        $topUp = WalletTopUp::withoutGlobalScopes()->sole();
        $this->actingAs($this->admin())->postJson('/api/v1/superadmin/commercial-billing/wallet-topups/'.$topUp->id.'/reject', ['reason' => 'no money'])->assertOk();
        $this->submit($so, $sb, $invoice, ['reference' => 'wal 777788'])->assertCreated();
    }

    public function test_a_different_method_is_a_different_claim_exactly_like_the_existing_paths(): void
    {
        [$sb, $so, , $invoice] = $this->monthlyBusiness();
        [$pb, $po] = $this->paygBusiness();
        $this->topUp($po, $pb, 'SAME-5555', 'jazzcash')->assertCreated();

        $this->submit($so, $sb, $invoice, ['reference' => 'SAME-5555', 'receiving_account_id' => $this->accountId('bank_transfer')])->assertCreated();
    }

    public function test_legacy_statement_payments_are_protected_in_both_directions(): void
    {
        [$sb, $so, , $invoice] = $this->monthlyBusiness();
        $legacy = $this->makeBusiness();   // no billing mode row: weekly statements
        $actor = User::factory()->create();
        $service = app(CommercialPaymentService::class);
        $statement = fn (string $reference) => $service->submit($legacy->id, ['amount_minor' => 1000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => $reference, 'idempotency_key' => 'st-'.Str::uuid()], (string) $actor->id);

        // statement payment first -> subscription refused
        $statement('LEG-998877');
        $this->submit($so, $sb, $invoice, ['reference' => 'leg 998877'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_REFERENCE_ALREADY_CLAIMED');

        // subscription first -> statement payment refused
        $this->pending($so, $sb, $invoice, ['reference' => 'SUB-445566']);
        try {
            $statement('sub 445566');
            $this->fail('the statement path must refuse a reference behind a subscription payment');
        } catch (CommercialAccountingException $e) {
            $this->assertStringStartsWith('COMMERCIAL_PAYMENT_REFERENCE_ALREADY_CLAIMED', $e->getMessage());
        }
        $this->assertSame(1, CommercialPayment::withoutGlobalScopes()->count());
    }

    public function test_two_restaurants_cannot_use_one_reference_for_two_subscription_payments(): void
    {
        [$ab, $ao, , $ia] = $this->monthlyBusiness();
        [$bb, $bo, , $ib] = $this->monthlyBusiness();
        $this->pending($ao, $ab, $ia, ['reference' => 'DUP-123456']);

        $this->submit($bo, $bb, $ib, ['reference' => 'DUP-123456'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_REFERENCE_ALREADY_CLAIMED');
        // The answer never says who or what holds it.
        $body = json_encode($this->submit($bo, $bb, $ib, ['reference' => 'DUP-123456'])->json());
        $this->assertStringNotContainsString($ao->id, $body);
        $this->assertStringNotContainsString($ab->id, $body);
    }

    public function test_refund_references_and_exception_references_claim_across_paths(): void
    {
        [$sb, $so, , $invoice] = $this->monthlyBusiness();
        [$pb, $po] = $this->paygBusiness();
        $admin = $this->admin();
        $second = $this->admin();

        // An exception holds its inbound reference...
        $this->adminPost($admin, 'exceptions', ['business_id' => $sb->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 777, 'reason' => 'seen on statement', 'payment_method' => 'bank_transfer', 'reference' => 'EXC-246810'])->assertCreated();
        $this->topUp($po, $pb, 'EXC-246810')->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_DUPLICATE');
        $this->submit($so, $sb, $invoice, ['reference' => 'EXC-246810'])->assertStatus(409);

        // ...and a recorded refund holds its outbound reference forever.
        $exception = \App\Models\SubscriptionPaymentException::query()->sole();
        $this->adminPost($admin, 'exceptions/'.$exception->id.'/resolve', ['resolution' => 'refund', 'payment_method' => 'bank_transfer', 'reference' => 'RFND-135790'])->assertOk();
        $this->adminPost($second, 'exceptions/'.$exception->id.'/confirm-refund')->assertCreated();
        $this->topUp($po, $pb, 'RFND-135790')->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_DUPLICATE');
        $this->submit($so, $sb, $invoice, ['reference' => 'RFND-135790'])->assertStatus(409);
    }

    public function test_payg_wallet_behaviour_is_unchanged_for_unrelated_references_and_wallet_duplicates(): void
    {
        [$pb, $po] = $this->paygBusiness();
        [$qb, $qo] = $this->paygBusiness();
        [$sb, $so, , $invoice] = $this->monthlyBusiness();
        $this->pending($so, $sb, $invoice, ['reference' => 'MONTHLY-0001']);

        // An unrelated reference tops up exactly as before; the wallet's own duplicate rule is untouched.
        $this->topUp($po, $pb, 'PAYG-000111')->assertCreated()->assertJsonPath('data.status', 'pending_verification');
        $this->topUp($qo, $qb, 'PAYG-000111')->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_DUPLICATE');
        $this->topUp($po, $pb, 'PAYG-000222')->assertCreated();
        $this->assertSame(2, WalletTopUp::withoutGlobalScopes()->count());
    }
}
