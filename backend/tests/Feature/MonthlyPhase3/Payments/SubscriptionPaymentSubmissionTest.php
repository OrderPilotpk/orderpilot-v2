<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\CommercialReceivingAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use Tests\TestCase;

/** Owner submission of a subscription payment (spec §9.2, §9.6, §14.1). */
class SubscriptionPaymentSubmissionTest extends TestCase
{
    use PaymentFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
    }

    public function test_an_owner_submits_a_pending_payment_that_never_extends_coverage_and_never_leaks_the_proof_location(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        [$business, $owner, , $invoice] = $this->monthlyBusiness();

        $response = $this->submit($owner, $business, $invoice, ['reference' => 'HBL 7788-99'])->assertCreated()
            ->assertJsonPath('data.status', 'pending_verification')->assertJsonPath('data.amount_minor', 250000)->assertJsonPath('data.proof.mime_type', 'image/png');

        $json = json_encode($response->json());
        foreach (['proof_path', 'proof_disk', 'proof_sha256', 'private/commercial-payment-proofs'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, "{$secret} must never be serialised to the restaurant");
        }
        $payment = SubscriptionPayment::query()->sole();
        $this->assertStringStartsWith('private/commercial-payment-proofs/'.$business->id.'/'.$payment->id.'/', $payment->proof_path);
        Storage::disk('local')->assertExists($payment->proof_path);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($payment->proof_path)), $payment->proof_sha256);
        $this->assertSame('image/png', $payment->proof_mime);
        $this->assertSame(Storage::disk('local')->size($payment->proof_path), $payment->proof_size);
        $this->assertSame('bank_transfer:HBL778899', $payment->reference_key);
        $this->assertSame((string) $owner->id, $payment->submitted_by_id);

        // Pending changes nothing: invoice open, no period, writer never called.
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame(0, SubscriptionPeriod::query()->count());
        $this->assertSame(0, $this->writer->activations);
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_payment_submitted')->sole();
        $this->assertSame($this->accountId(), $audit->new_values['receiving_account_id']);
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PAYMENT_SUBMITTED && $e->entityId === $payment->id && ! str_contains(json_encode($e->facts), 'proof'));
    }

    public function test_only_the_owner_submits_manager_and_operator_cannot_and_a_manager_can_read(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $manager = $this->member($business, 'manager');
        $operator = $this->member($business, 'operator');
        $this->postJson('/api/v1/billing/subscription/invoices/'.$invoice->id.'/payments', [])->assertUnauthorized();

        $this->submit($manager, $business, $invoice)->assertForbidden();
        $this->submit($operator, $business, $invoice)->assertForbidden();
        $this->assertSame(0, SubscriptionPayment::query()->count());

        $payment = $this->pending($owner, $business, $invoice);
        $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/subscription/payments')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/subscription/payments/'.$payment->id)->assertOk();
        $this->actingAs($operator)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/subscription/payments')->assertForbidden();
    }

    public function test_the_servicing_gate_refuses_submission_with_409_while_reads_still_work(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        config(['commercial_billing.monthly.servicing_enabled' => false]);

        $this->submit($owner, $business, $invoice)->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        $this->assertSame(0, SubscriptionPayment::query()->count());
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/subscription/payments')->assertOk();
        $this->assertFalse((bool) (require base_path('config/commercial_billing.php'))['monthly']['servicing_enabled'], 'shipped default is off');
    }

    public function test_the_amount_must_equal_the_invoice_exactly_at_the_boundary(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness(250000);

        foreach ([249999, 250001, 0 + 1] as $wrong) {
            $this->submit($owner, $business, $invoice, ['amount_minor' => $wrong, 'accepted_amount_minor' => 250000])->assertStatus(422)
                ->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH')->assertJsonPath('error.details.expected_amount_minor', 250000);
        }
        $this->assertSame(0, SubscriptionPayment::query()->count());
        $this->submit($owner, $business, $invoice, ['amount_minor' => 250000])->assertCreated();
    }

    public function test_accepted_version_and_amount_must_match_the_invoice_snapshot(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness(250000);

        $this->submit($owner, $business, $invoice, ['accepted_amount_minor' => 249999])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_TERMS_CHANGED');
        $this->submit($owner, $business, $invoice, ['accepted_amount_minor' => 250001])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_TERMS_CHANGED');
        $this->submit($owner, $business, $invoice, ['accepted_plan_version_id' => (string) \Illuminate\Support\Str::uuid()])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_TERMS_CHANGED');
        $this->assertSame(0, SubscriptionPayment::query()->count());
        $created = $this->submit($owner, $business, $invoice)->assertCreated();
        $payment = SubscriptionPayment::query()->findOrFail($created->json('data.id'));
        $this->assertSame((string) $invoice->plan_version_id, $payment->accepted_plan_version_id);
        $this->assertSame(250000, $payment->accepted_amount_minor);
        $this->assertNotNull($payment->accepted_at);
    }

    public function test_a_changed_terms_invoice_needs_explicit_acceptance(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness(250000, ['terms_changed' => true]);

        $this->submit($owner, $business, $invoice)->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_TERMS_CHANGED')->assertJsonPath('error.details.explicit_acceptance_required', true);
        $this->submit($owner, $business, $invoice, ['terms_acknowledged' => false])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_TERMS_CHANGED');
        $this->assertSame(0, SubscriptionPayment::query()->count());
        $this->submit($owner, $business, $invoice, ['terms_acknowledged' => true])->assertCreated();
    }

    public function test_one_live_payment_per_invoice_even_with_a_different_reference_and_key_and_a_rejection_frees_the_invoice(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $first = $this->pending($owner, $business, $invoice);

        $this->submit($owner, $business, $invoice, ['reference' => 'OTHER-REF-1'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_ALREADY_PENDING');
        $this->assertSame(1, SubscriptionPayment::query()->count());

        $admin = $this->admin();
        $this->adminPost($admin, 'payments/'.$first->id.'/reject', ['reason' => 'Money not found'])->assertOk();
        $this->submit($owner, $business, $invoice, ['reference' => 'OTHER-REF-1'])->assertCreated();
        $this->assertSame(2, SubscriptionPayment::query()->count());
    }

    public function test_the_invoice_must_be_open(): void
    {
        [$business, $owner, $sub, $invoice] = $this->monthlyBusiness();
        $invoice->update(['status' => 'void', 'void_reason' => 'x', 'voided_at' => now()]);
        $this->submit($owner, $business, $invoice)->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_INVOICE_NOT_OPEN');

        $paid = $this->invoice($sub, \App\Models\SubscriptionPlanVersion::query()->firstOrFail(), 250000, ['expected_period_start' => now()->addDays(40), 'status' => 'paid', 'paid_at' => now()]);
        $this->submit($owner, $business, $paid)->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_INVOICE_NOT_OPEN');
    }

    public function test_billing_stays_available_after_expiry_an_overdue_invoice_can_still_be_paid(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness(250000, ['issued_at' => now()->subDays(60), 'due_at' => now()->subDays(45), 'expected_period_start' => now()->subDays(45)]);

        $this->submit($owner, $business, $invoice)->assertCreated();
    }

    public function test_idempotency_replays_the_same_payment_and_refuses_a_different_one_under_the_same_key(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $body = ['reference' => 'IDEM-REF-1'];

        $first = $this->submit($owner, $business, $invoice, $body, 'same-key')->assertCreated();
        $replay = $this->submit($owner, $business, $invoice, $body, 'same-key')->assertOk();
        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, SubscriptionPayment::query()->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_payment_submitted')->count());

        $this->submit($owner, $business, $invoice, ['reference' => 'IDEM-REF-2'], 'same-key')->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_CONFLICT');

        // The key is required.
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->withoutHeader('Idempotency-Key')->post('/api/v1/billing/subscription/invoices/'.$invoice->id.'/payments', $this->body($invoice), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');
        $this->submit($owner, $business, $invoice, [], str_repeat('k', 121))->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');
        $this->assertSame(1, SubscriptionPayment::query()->count());
    }

    public function test_receiving_account_proof_and_reference_are_validated(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();

        $this->submit($owner, $business, $invoice, ['receiving_account_id' => (string) \Illuminate\Support\Str::uuid()])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_ACCOUNT_INVALID');
        CommercialReceivingAccount::query()->where('method', 'jazzcash')->update(['is_active' => false]);
        $this->submit($owner, $business, $invoice, ['receiving_account_id' => CommercialReceivingAccount::query()->where('method', 'jazzcash')->value('id')])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_ACCOUNT_INVALID');
        $this->submit($owner, $business, $invoice, ['reference' => 'ab'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_REFERENCE_INVALID');
        $this->submit($owner, $business, $invoice, ['reference' => '----'])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_REFERENCE_INVALID');
        $this->submit($owner, $business, $invoice, ['proof' => UploadedFile::fake()->createWithContent('p.txt', 'not an image')])->assertStatus(422)->assertJsonPath('error.code', 'COMMERCIAL_PAYMENT_PROOF_INVALID_TYPE');
        $this->submit($owner, $business, $invoice, ['proof' => UploadedFile::fake()->createWithContent('p.png', '')])->assertStatus(422);
        $this->submit($owner, $business, $invoice, ['proof' => null])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertSame(0, SubscriptionPayment::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles(), 'a refused submission leaves no proof file behind');
    }

    public function test_a_restaurant_can_never_read_or_pay_another_restaurants_invoice_or_payment(): void
    {
        [$businessA, $ownerA, , $invoiceA] = $this->monthlyBusiness();
        [$businessB, $ownerB, , $invoiceB] = $this->monthlyBusiness();
        $paymentB = $this->pending($ownerB, $businessB, $invoiceB);

        $this->submit($ownerA, $businessA, $invoiceB)->assertNotFound();
        $this->submit($ownerA, $businessB, $invoiceB)->assertForbidden();   // not a member of B
        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/subscription/payments/'.$paymentB->id)->assertNotFound();
        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->get('/api/v1/billing/subscription/payments/'.$paymentB->id.'/proof')->assertNotFound();
        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/subscription/payments')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSame(1, SubscriptionPayment::query()->count());
        $this->assertSame('open', $invoiceA->refresh()->status);
    }

    public function test_the_owner_streams_their_own_proof_with_safe_headers(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->get('/api/v1/billing/subscription/payments/'.$payment->id.'/proof')
            ->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_superadmin_can_enter_a_payment_on_behalf_but_must_have_a_second_admin_verify_it(): void
    {
        [$business, , , $invoice] = $this->monthlyBusiness();
        $admin = $this->admin();
        $second = $this->admin();

        $id = $this->actingAs($admin)->withHeader('Idempotency-Key', 'behalf-1')->post('/api/v1/superadmin/subscription-billing/invoices/'.$invoice->id.'/payments', $this->body($invoice), ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
        $this->adminPost($admin, 'payments/'.$id.'/verify', ['received_amount_minor' => 250000])->assertStatus(403)->assertJsonPath('error.code', 'PAYMENT_SAME_ACTOR');
        $this->adminPost($second, 'payments/'.$id.'/verify', ['received_amount_minor' => 250000])->assertOk()->assertJsonPath('data.status', 'verified');
    }

    public function test_a_failed_lookup_in_the_servicing_off_state_for_superadmin_mutations_is_409_too(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $admin = $this->admin();
        config(['commercial_billing.monthly.servicing_enabled' => false]);

        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        $this->adminPost($admin, 'payments/'.$payment->id.'/reject', ['reason' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        $this->adminPost($admin, 'exceptions', [])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        $this->adminGet($admin, 'payments')->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame('pending_verification', $payment->refresh()->status);
        $this->assertSame('open', SubscriptionInvoice::query()->findOrFail($invoice->id)->status);
    }
}
