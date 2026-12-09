<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionRefund;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Reconciliation exceptions and audited off-platform refunds (spec §9.5, §25.2). An exception never creates coverage. */
class PaymentExceptionAndRefundTest extends TestCase
{
    use PaymentFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
    }

    private function open(\App\Models\User $admin, string $businessId, array $over = [])
    {
        return $this->adminPost($admin, 'exceptions', $over + ['business_id' => $businessId, 'kind' => 'unmatched_receipt', 'amount_minor' => 250000, 'reason' => 'Transfer seen, no claim']);
    }

    public function test_an_exception_is_opened_listed_and_audited_and_never_creates_coverage(): void
    {
        [$business, , , $invoice] = $this->monthlyBusiness();
        $admin = $this->admin();

        $id = $this->open($admin, $business->id, ['payment_method' => 'bank_transfer', 'reference' => 'UNM-100200', 'related_invoice_id' => $invoice->id])->assertCreated()
            ->assertJsonPath('data.status', 'open')->assertJsonPath('data.reference_key', 'bank_transfer:UNM100200')->json('data.id');
        $this->adminGet($admin, 'exceptions?status=open')->assertOk()->assertJsonPath('meta.total', 1);
        $this->adminGet($admin, 'exceptions/'.$id)->assertOk()->assertJsonPath('data.kind', 'unmatched_receipt');
        $this->assertSame(0, SubscriptionPeriod::query()->count());
        $this->assertSame(0, $this->writer->activations);
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_exception_opened')->count());

        $this->open($admin, $business->id, ['kind' => 'nonsense'])->assertStatus(422);
        $this->open($admin, $business->id, ['amount_minor' => 0])->assertStatus(422);
        $this->open($admin, $business->id, ['reason' => ''])->assertStatus(422);
        $this->open($admin, $business->id, ['payment_method' => 'bank_transfer', 'reference' => 'UNM-100200'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_REFERENCE_ALREADY_CLAIMED');
        $this->open($this->admin(), $business->id, ['payment_method' => 'cash', 'reference' => 'UNM-300400'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_REFERENCE_INVALID');
        $this->actingAs(\App\Models\User::factory()->create())->postJson('/api/v1/superadmin/subscription-billing/exceptions', [])->assertForbidden();
    }

    public function test_a_duplicate_transfer_exception_may_name_the_payments_own_reference_but_nothing_else_may(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice, ['reference' => 'ORIG-909090']);
        $admin = $this->admin();

        $this->open($admin, $business->id, ['kind' => 'duplicate_transfer', 'payment_method' => 'bank_transfer', 'reference' => 'ORIG-909090', 'related_payment_id' => $payment->id])->assertCreated();
        // Without naming the payment it relates to, the same reference is simply a claimed one.
        $this->open($admin, $business->id, ['kind' => 'unmatched_receipt', 'payment_method' => 'bank_transfer', 'reference' => 'ORIG-909090'])->assertStatus(409);
        // A payment of another restaurant cannot be referenced.
        [$other, $otherOwner, , $otherInvoice] = $this->monthlyBusiness();
        $foreign = $this->pending($otherOwner, $other, $otherInvoice);
        $this->open($admin, $business->id, ['related_payment_id' => $foreign->id])->assertNotFound();
    }

    public function test_link_applies_an_exact_exception_to_an_open_invoice_and_only_then_the_normal_path_activates_once(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $admin = $this->admin();
        $verifier = $this->admin();
        $id = $this->open($admin, $business->id, ['payment_method' => 'bank_transfer', 'reference' => 'LINK-424242'])->json('data.id');

        $this->adminPost($admin, 'exceptions/'.$id.'/resolve', ['resolution' => 'link', 'invoice_id' => $invoice->id])->assertOk()
            ->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.resolution', 'applied_to_pending_invoice')->assertJsonPath('data.related_invoice_id', $invoice->id);
        $this->assertSame(0, SubscriptionPeriod::query()->count(), 'linking is not a payment');
        $this->assertSame('open', $invoice->refresh()->status);

        // The transfer is now released for the one payment that pays THAT invoice, and for nothing else.
        [$other, $otherOwner, , $otherInvoice] = $this->monthlyBusiness();
        $this->submit($otherOwner, $other, $otherInvoice, ['reference' => 'LINK-424242'])->assertStatus(409);
        $payment = $this->pending($owner, $business, $invoice, ['reference' => 'link 424242']);
        $this->adminPost($verifier, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $this->assertSame(1, SubscriptionPeriod::query()->count());
        $this->assertSame(1, $this->writer->activations);
    }

    public function test_link_refusals_amount_state_duplicate_kind_consumed_reference_and_live_payment(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $admin = $this->admin();

        foreach ([249999, 250001] as $amount) {
            $id = $this->open($admin, $business->id, ['amount_minor' => $amount])->json('data.id');
            $this->adminPost($admin, 'exceptions/'.$id.'/resolve', ['resolution' => 'link', 'invoice_id' => $invoice->id])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH');
            $this->assertSame('open', SubscriptionPaymentException::query()->findOrFail($id)->status);
        }
        $dup = $this->open($admin, $business->id, ['kind' => 'duplicate_transfer'])->json('data.id');
        $this->adminPost($admin, 'exceptions/'.$dup.'/resolve', ['resolution' => 'link', 'invoice_id' => $invoice->id])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_EXCEPTION_RESOLUTION_INVALID');

        // A live payment on the invoice: nothing more can be applied.
        $payment = $this->pending($owner, $business, $invoice, ['reference' => 'LIVE-111222']);
        $ok = $this->open($admin, $business->id)->json('data.id');
        $this->adminPost($admin, 'exceptions/'.$ok.'/resolve', ['resolution' => 'link', 'invoice_id' => $invoice->id])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_ALREADY_PENDING');
        $this->adminPost($this->admin(), 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $this->adminPost($admin, 'exceptions/'.$ok.'/resolve', ['resolution' => 'link', 'invoice_id' => $invoice->id])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_INVOICE_NOT_OPEN');
        $this->adminPost($admin, 'exceptions/'.$ok.'/resolve', ['resolution' => 'link', 'invoice_id' => (string) \Illuminate\Support\Str::uuid()])->assertNotFound();
    }

    public function test_a_consumed_transfer_can_never_be_applied_again(): void
    {
        [$a, $ownerA, , $invoiceA] = $this->monthlyBusiness();
        [$b, , , $invoiceB] = $this->monthlyBusiness();
        $admin = $this->admin();
        $this->pending($ownerA, $a, $invoiceA, ['reference' => 'USED-818181']);
        // An exception of restaurant B that carries the same (already consumed) transfer, as an imported or legacy row could.
        $exception = SubscriptionPaymentException::query()->create(['business_id' => $b->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 250000, 'reference_key' => 'bank_transfer:USED818181', 'status' => 'open', 'reason' => 'x', 'created_by_id' => $admin->id]);

        $this->adminPost($admin, 'exceptions/'.$exception->id.'/resolve', ['resolution' => 'link', 'invoice_id' => $invoiceB->id])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_REFERENCE_ALREADY_CLAIMED');
        $this->assertSame('open', $exception->refresh()->status);
        $this->assertSame('open', $invoiceB->refresh()->status);
    }

    public function test_dismiss_needs_a_reason_and_keeps_the_reference_consumed(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $admin = $this->admin();
        $id = $this->open($admin, $business->id, ['payment_method' => 'bank_transfer', 'reference' => 'DISM-515151'])->json('data.id');

        $this->adminPost($admin, 'exceptions/'.$id.'/resolve', ['resolution' => 'dismiss'])->assertStatus(422)->assertJsonPath('error.code', 'REASON_REQUIRED');
        $this->adminPost($admin, 'exceptions/'.$id.'/resolve', ['resolution' => 'dismiss', 'reason' => '  '])->assertStatus(422);
        $this->adminPost($admin, 'exceptions/'.$id.'/resolve', ['resolution' => 'dismiss', 'reason' => 'Customer confirmed it was a mistake'])->assertOk()->assertJsonPath('data.resolution', 'closed_no_action');
        $this->adminPost($admin, 'exceptions/'.$id.'/resolve', ['resolution' => 'dismiss', 'reason' => 'again'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_EXCEPTION_NOT_OPEN');
        $this->assertSame('Customer confirmed it was a mistake', CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_exception_dismissed')->value('reason'));

        $this->submit($owner, $business, $invoice, ['reference' => 'DISM-515151'])->assertStatus(409);
        $this->assertSame(0, SubscriptionPeriod::query()->count());
    }

    public function test_a_refund_needs_a_second_administrator_and_is_append_only(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice, ['reference' => 'IN-600600']);
        $first = $this->admin();
        $second = $this->admin();
        $id = $this->open($first, $business->id, ['kind' => 'overpayment', 'related_payment_id' => $payment->id, 'amount_minor' => 5000])->json('data.id');

        $this->adminPost($first, 'exceptions/'.$id.'/resolve', ['resolution' => 'refund'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_REFERENCE_INVALID');
        $this->adminPost($first, 'exceptions/'.$id.'/resolve', ['resolution' => 'refund', 'payment_method' => 'bank_transfer', 'reference' => 'ab'])->assertStatus(422);
        $this->adminPost($first, 'exceptions/'.$id.'/resolve', ['resolution' => 'refund', 'payment_method' => 'bank_transfer', 'reference' => 'OUT-700700', 'reason' => 'refund overpaid part'])->assertOk()
            ->assertJsonPath('data.status', 'open')->assertJsonPath('data.awaiting_second_administrator', true)->assertJsonPath('data.refund_reference', 'OUT-700700');
        $this->assertSame(0, SubscriptionRefund::query()->count(), 'a request alone records no refund');

        $this->adminPost($first, 'exceptions/'.$id.'/confirm-refund')->assertStatus(403)->assertJsonPath('error.code', 'PAYMENT_SAME_ACTOR');
        $this->assertSame(0, SubscriptionRefund::query()->count());

        $refund = $this->adminPost($second, 'exceptions/'.$id.'/confirm-refund')->assertCreated()
            ->assertJsonPath('data.amount_minor', 5000)->assertJsonPath('data.requested_by_id', $first->id)->assertJsonPath('data.approved_by_id', $second->id)->assertJsonPath('data.bank_reference', 'OUT-700700');
        $this->adminPost($second, 'exceptions/'.$id.'/confirm-refund')->assertCreated()->assertJsonPath('data.id', $refund->json('data.id'));   // idempotent
        $this->assertSame(1, SubscriptionRefund::query()->count());
        $row = SubscriptionPaymentException::query()->findOrFail($id);
        $this->assertSame('resolved', $row->status);
        $this->assertSame($second->id, $row->confirmed_by_id);
        $this->assertSame((string) $payment->id, SubscriptionRefund::query()->sole()->subscription_payment_id);
        $this->assertSame('bank_transfer:OUT700700', SubscriptionRefund::query()->sole()->reference_key);
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_refund_recorded')->count());
        $this->assertSame('pending_verification', $payment->refresh()->status, 'a refund record moves no money and changes no payment');

        $this->adminGet($first, 'refunds')->assertOk()->assertJsonPath('meta.total', 1);
        $this->adminGet($first, 'refunds/'.$refund->json('data.id'))->assertOk();

        // The record is append-only at the database.
        foreach ([fn () => DB::table('subscription_refunds')->update(['reason' => 'edited']), fn () => DB::table('subscription_refunds')->delete()] as $write) {
            try {
                $write();
                $this->fail('the refund record must be immutable');
            } catch (QueryException $e) {
                $this->assertStringContainsString('SUBSCRIPTION_RECORD_IMMUTABLE', $e->getMessage());
            }
        }
    }

    public function test_the_database_refuses_a_refund_approved_by_its_requester(): void
    {
        [$business] = $this->monthlyBusiness();
        $admin = $this->admin();

        try {
            SubscriptionRefund::query()->create(['business_id' => $business->id, 'amount_minor' => 1, 'bank_reference' => 'X-12345', 'reference_key' => 'bank_transfer:X12345', 'reason' => 'x', 'requested_by_id' => $admin->id, 'approved_by_id' => $admin->id]);
            $this->fail('same requester and approver must be refused');
        } catch (QueryException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_REFUND_SAME_ACTOR', $e->getMessage());
        }
        $this->assertSame(0, SubscriptionRefund::query()->count());
    }

    public function test_a_refund_reference_must_be_its_own_and_unclaimed_and_the_request_can_be_replaced_before_confirmation(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $this->pending($owner, $business, $invoice, ['reference' => 'TAKEN-121212']);
        $first = $this->admin();
        $second = $this->admin();
        $id = $this->open($first, $business->id, ['payment_method' => 'bank_transfer', 'reference' => 'RCVD-343434'])->json('data.id');

        $this->adminPost($first, 'exceptions/'.$id.'/resolve', ['resolution' => 'refund', 'payment_method' => 'bank_transfer', 'reference' => 'rcvd 343434'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_REFUND_REFERENCE_INVALID');
        $this->adminPost($first, 'exceptions/'.$id.'/resolve', ['resolution' => 'refund', 'payment_method' => 'bank_transfer', 'reference' => 'TAKEN-121212'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_REFERENCE_ALREADY_CLAIMED');
        $this->adminPost($second, 'exceptions/'.$id.'/confirm-refund')->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_EXCEPTION_NOT_PENDING_REFUND');

        $this->adminPost($first, 'exceptions/'.$id.'/resolve', ['resolution' => 'refund', 'payment_method' => 'bank_transfer', 'reference' => 'OUT-000111'])->assertOk();
        $this->adminPost($second, 'exceptions/'.$id.'/resolve', ['resolution' => 'refund', 'payment_method' => 'bank_transfer', 'reference' => 'OUT-000222'])->assertOk()->assertJsonPath('data.refund_reference', 'OUT-000222');
        // Now the second administrator is the requester, so the first confirms.
        $this->adminPost($second, 'exceptions/'.$id.'/confirm-refund')->assertStatus(403);
        $this->adminPost($first, 'exceptions/'.$id.'/confirm-refund')->assertCreated()->assertJsonPath('data.bank_reference', 'OUT-000222');
    }

    public function test_exception_and_refund_endpoints_never_create_coverage_whatever_is_done(): void
    {
        [$business, , , $invoice] = $this->monthlyBusiness();
        $a = $this->admin();
        $b = $this->admin();
        $one = $this->open($a, $business->id)->json('data.id');
        $this->adminPost($a, 'exceptions/'.$one.'/resolve', ['resolution' => 'link', 'invoice_id' => $invoice->id])->assertOk();
        $two = $this->open($a, $business->id, ['kind' => 'overpayment'])->json('data.id');
        $this->adminPost($a, 'exceptions/'.$two.'/resolve', ['resolution' => 'refund', 'payment_method' => 'bank_transfer', 'reference' => 'ZERO-COVER-1'])->assertOk();
        $this->adminPost($b, 'exceptions/'.$two.'/confirm-refund')->assertCreated();

        $this->assertSame(0, SubscriptionPeriod::query()->count());
        $this->assertSame(0, $this->writer->activations);
        $this->assertSame(0, SubscriptionPayment::query()->count());
        $this->assertSame('open', $invoice->refresh()->status);
    }
}
