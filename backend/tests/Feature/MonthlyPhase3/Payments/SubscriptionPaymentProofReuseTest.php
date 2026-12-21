<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * QA-BILL-1: one payment screenshot (same SHA-256) backs one payment. A subscription payment is refused (422
 * SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED) when the file already backs a pending, verified or reversed subscription payment, or a wallet
 * top-up that still holds it, in ANY restaurant; the error never names the other restaurant. A rejected payment or top-up frees the
 * file. SuperAdmin sees `proof_reused` / `proof_reused_count` on the payment review.
 */
class SubscriptionPaymentProofReuseTest extends TestCase
{
    use PaymentFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
        config(['commercial_billing.prepaid_enabled' => true]);
    }

    private function same(): array
    {
        return ['proof' => $this->png('proof.png', 'one-screenshot')];
    }

    /** @return array{0: Business, 1: User} */
    private function paygBusiness(): array
    {
        $business = $this->makeBusiness();
        $this->markPrepaid($business);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$business, $owner];
    }

    private function topUp(User $owner, Business $business, string $reference, string $salt)
    {
        return $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->post('/api/v1/billing/wallet/topups', [
            'amount_minor' => 50000, 'payment_method' => 'bank_transfer', 'reference' => $reference, 'idempotency_key' => 'tu-'.Str::uuid(),
            'file' => $this->png('p.png', $salt),
        ], ['Accept' => 'application/json']);
    }

    public function test_a_screenshot_already_pending_for_another_restaurant_is_refused_without_naming_it(): void
    {
        [$ba, $oa, , $ia] = $this->monthlyBusiness();
        [$bb, $ob, , $ib] = $this->monthlyBusiness();
        $first = $this->pending($oa, $ba, $ia, $this->same() + ['reference' => 'TRX-1111']);

        $r = $this->submit($ob, $bb, $ib, $this->same() + ['reference' => 'TRX-2222'])
            ->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED');
        $this->assertStringNotContainsString((string) $ba->name, $r->getContent());
        $this->assertStringNotContainsString((string) $ba->id, $r->getContent());
        $this->assertStringNotContainsString((string) $first->id, $r->getContent());
        $this->assertSame(0, SubscriptionPayment::query()->where('business_id', $bb->id)->count());
    }

    public function test_a_rejected_payment_frees_its_screenshot_and_the_review_flags_the_reuse(): void
    {
        [$b, $owner, , $invoice] = $this->monthlyBusiness();
        $admin = $this->admin();
        $first = $this->pending($owner, $b, $invoice, $this->same() + ['reference' => 'TRX-1111']);
        $this->assertSame($first->proof_sha256, $first->proof_key);
        $this->adminGet($admin, 'payments/'.$first->id)->assertOk()->assertJsonPath('data.proof_reused', false)->assertJsonPath('data.proof_reused_count', 0);

        $this->adminPost($admin, 'payments/'.$first->id.'/reject', ['reason' => 'Screenshot does not show the transfer'])->assertOk();
        $this->assertNull($first->refresh()->proof_key);

        // M-PY-8: the same screenshot with a new reference after a rejection is accepted, and SuperAdmin is warned it was seen before.
        $second = $this->pending($owner, $b, $invoice, $this->same() + ['reference' => 'TRX-3333']);
        $this->adminGet($admin, 'payments/'.$second->id)->assertOk()->assertJsonPath('data.proof_reused', true)->assertJsonPath('data.proof_reused_count', 1);
        // The owner's own view never carries the flag or the hash.
        $owned = $this->actingAs($owner)->withHeaders(['X-Business-Id' => $b->id])->getJson('/api/v1/billing/subscription/payments')->assertOk()->getContent();
        $this->assertStringNotContainsString('proof_reused', $owned);
    }

    public function test_a_verified_and_then_reversed_payment_keeps_its_screenshot(): void
    {
        [$ba, $oa, , $ia] = $this->monthlyBusiness();
        [$bb, $ob, , $ib] = $this->monthlyBusiness();
        $admin = $this->admin();
        $paid = $this->pending($oa, $ba, $ia, $this->same() + ['reference' => 'TRX-1111']);
        $this->adminPost($admin, 'payments/'.$paid->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $this->submit($ob, $bb, $ib, $this->same() + ['reference' => 'TRX-2222'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED');

        $this->adminPost($admin, 'payments/'.$paid->id.'/reverse', ['reason' => 'Bank recalled the transfer'])->assertOk();
        $this->submit($ob, $bb, $ib, $this->same() + ['reference' => 'TRX-3333'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED');
    }

    public function test_a_screenshot_held_by_a_wallet_top_up_is_refused_until_the_top_up_is_rejected(): void
    {
        [$pb, $po] = $this->paygBusiness();
        [$b, $owner, , $invoice] = $this->monthlyBusiness();
        $topUp = $this->topUp($po, $pb, 'WAL-0001', 'one-screenshot')->assertCreated()->json('data.id');

        $this->submit($owner, $b, $invoice, $this->same() + ['reference' => 'TRX-1111'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED');

        $this->actingAs($this->admin())->postJson('/api/v1/superadmin/commercial-billing/wallet-topups/'.$topUp.'/reject', ['reason' => 'Not received'])->assertOk();
        $this->submit($owner, $b, $invoice, $this->same() + ['reference' => 'TRX-1111'])->assertCreated();
    }

    public function test_a_wallet_top_up_cannot_reuse_a_subscription_payment_screenshot(): void
    {
        [$pb, $po] = $this->paygBusiness();
        [$b, $owner, , $invoice] = $this->monthlyBusiness();
        $this->pending($owner, $b, $invoice, $this->same() + ['reference' => 'TRX-1111']);

        $this->topUp($po, $pb, 'WAL-0001', 'one-screenshot')->assertStatus(422)->assertJsonPath('error.code', 'WALLET_TOPUP_DUPLICATE');
        $this->assertSame(0, WalletTopUp::withoutGlobalScopes()->count());
    }

    public function test_a_retry_of_the_same_request_is_a_replay_not_a_reuse(): void
    {
        [$b, $owner, , $invoice] = $this->monthlyBusiness();
        $first = $this->submit($owner, $b, $invoice, $this->same() + ['reference' => 'TRX-1111'], 'retry-key')->assertCreated()->json('data.id');

        $again = $this->submit($owner, $b, $invoice, $this->same() + ['reference' => 'TRX-1111'], 'retry-key')->assertOk();
        $this->assertSame($first, $again->json('data.id'));
        $this->assertSame(1, SubscriptionPayment::query()->count());
    }

    public function test_an_earlier_duplicate_without_a_proof_key_still_blocks(): void
    {
        // Rows written before the fix (or the later duplicates the migration left without a key) are still found by their hash.
        [$ba, $oa, , $ia] = $this->monthlyBusiness();
        [$bb, $ob, , $ib] = $this->monthlyBusiness();
        $old = $this->pending($oa, $ba, $ia, $this->same() + ['reference' => 'TRX-1111']);
        DB::table('subscription_payments')->where('id', $old->id)->update(['proof_key' => null]);

        $this->submit($ob, $bb, $ib, $this->same() + ['reference' => 'TRX-2222'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED');
    }

    public function test_the_database_refuses_a_second_payment_with_the_same_proof_key(): void
    {
        [$ba, $oa, , $ia] = $this->monthlyBusiness();
        [, , , $ib] = $this->monthlyBusiness();
        $p = $this->pending($oa, $ba, $ia, $this->same() + ['reference' => 'TRX-1111']);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        SubscriptionPayment::query()->create(array_merge($p->only(['currency', 'payment_method', 'accepted_amount_minor', 'submitted_by_id']), [
            'business_id' => $ib->business_id, 'subscription_invoice_id' => $ib->id, 'amount_minor' => $ib->amount_minor, 'accepted_plan_version_id' => $ib->plan_version_id,
            'external_reference' => 'OTHER-9999', 'reference_key' => 'bank_transfer:OTHER9999', 'status' => 'pending_verification', 'accepted_at' => now(), 'submitted_at' => now(),
            'idempotency_key' => 'x-'.Str::uuid(), 'proof_sha256' => $p->proof_sha256, 'proof_key' => $p->proof_sha256,
        ]));
    }
}
