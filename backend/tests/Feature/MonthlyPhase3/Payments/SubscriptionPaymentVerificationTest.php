<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** SuperAdmin verify / reject / reverse (spec §9.3, §9.4): atomic, separated duties, never extends coverage before verification. */
class SubscriptionPaymentVerificationTest extends TestCase
{
    use PaymentFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
    }

    public function test_a_different_superadmin_verifies_atomically_invoice_paid_one_period_audit_and_event(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        [$business, $owner, $sub, $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $admin = $this->admin();

        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk()
            ->assertJsonPath('data.status', 'verified')->assertJsonPath('data.verified_amount_minor', 250000)->assertJsonPath('data.invoice_status', 'paid');

        $payment->refresh();
        $this->assertSame((string) $admin->id, $payment->verified_by_id);
        $this->assertSame(250000, $payment->verified_amount_minor);
        $this->assertSame('paid', $invoice->refresh()->status);
        $this->assertNotNull($invoice->paid_at);
        $this->assertSame(1, SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->count());
        $this->assertSame(1, $this->writer->activations);
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_payment_verified')->sole();
        $this->assertSame((string) $admin->id, $audit->actor_id);
        $this->assertSame('verified', $audit->new_values['status']);
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PAYMENT_VERIFIED && $e->subscriptionId === (string) $sub->id);
        Event::assertDispatchedTimes(SubscriptionLifecycleEvent::class, 2);   // submitted + verified
    }

    public function test_verifying_a_verified_payment_is_idempotent_and_creates_no_second_period(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $admin = $this->admin();
        $second = $this->admin();

        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $this->adminPost($second, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk()->assertJsonPath('data.status', 'verified');
        $this->assertSame(1, SubscriptionPeriod::query()->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_payment_verified')->count());
        $this->assertSame((string) $admin->id, $payment->refresh()->verified_by_id, 'the first verifier stays on record');
    }

    public function test_the_submitter_can_never_verify_in_the_service_and_the_database_trigger_backs_it_up(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $owner->update(['is_superadmin' => true]);   // an owner who is also a SuperAdmin still cannot verify their own claim
        $payment = $this->pending($owner, $business, $invoice);

        $this->adminPost($owner, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertStatus(403)->assertJsonPath('error.code', 'PAYMENT_SAME_ACTOR');
        $this->assertSame('pending_verification', $payment->refresh()->status);
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame(0, SubscriptionPeriod::query()->count());

        // Straight to the table, bypassing the service and the model: the trigger refuses it.
        try {
            DB::table('subscription_payments')->where('id', $payment->id)->update(['status' => 'verified', 'verified_by_id' => $owner->id, 'verified_at' => now(), 'verified_amount_minor' => 250000]);
            $this->fail('the database must refuse a self-verification');
        } catch (QueryException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_SEPARATION_OF_DUTIES', $e->getMessage());
        }
        try {
            DB::table('subscription_payments')->where('id', $payment->id)->update(['status' => 'verified', 'verified_by_id' => $this->admin()->id, 'verified_at' => now(), 'verified_amount_minor' => 249999]);
            $this->fail('the database must refuse a verified amount that differs from the payment');
        } catch (QueryException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_SEPARATION_OF_DUTIES', $e->getMessage());
        }
        $this->assertSame('pending_verification', $payment->refresh()->status);
    }

    public function test_the_received_amount_must_equal_the_invoice_exactly_and_nothing_changes_otherwise(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $admin = $this->admin();

        foreach ([249999, 250001, 0] as $wrong) {
            $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => $wrong])->assertStatus(422)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH');
        }
        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', [])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertSame('pending_verification', $payment->refresh()->status);
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame(0, SubscriptionPeriod::query()->count());
    }

    public function test_verification_rolls_back_completely_when_the_period_writer_fails(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $this->app->instance(\App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter::class, new class implements \App\Domain\CommercialBilling\Subscriptions\SubscriptionPeriodWriter
        {
            public function activateForPayment(SubscriptionPayment $payment, \Carbon\CarbonImmutable $verifiedAt): SubscriptionPeriod
            {
                throw new \RuntimeException('writer down');
            }

            public function voidForPayment(SubscriptionPayment $payment, string $reason, string $actorId, \Carbon\CarbonImmutable $at): ?SubscriptionPeriod
            {
                return null;
            }
        });

        $this->withoutExceptionHandling();
        try {
            app(\App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService::class)->verify($payment->id, (string) $this->admin()->id, 250000);
            $this->fail('expected the failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('writer down', $e->getMessage());
        }
        $this->assertSame('pending_verification', $payment->refresh()->status);
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame(0, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_payment_verified')->count());
    }

    public function test_reject_needs_a_reason_keeps_the_invoice_open_never_extends_coverage_and_frees_the_reference(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice, ['reference' => 'REUSE-9001']);
        $admin = $this->admin();

        $this->adminPost($admin, 'payments/'.$payment->id.'/reject', [])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->adminPost($admin, 'payments/'.$payment->id.'/reject', ['reason' => '   '])->assertStatus(422);
        $this->assertSame('pending_verification', $payment->refresh()->status);

        $this->adminPost($admin, 'payments/'.$payment->id.'/reject', ['reason' => 'Amount not on statement'])->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.reject_reason', 'Amount not on statement');
        $this->adminPost($admin, 'payments/'.$payment->id.'/reject', ['reason' => 'again'])->assertOk();   // idempotent
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame(0, SubscriptionPeriod::query()->count());
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PAYMENT_REJECTED);

        // The same transfer reference can be claimed again after a rejection.
        $this->submit($owner, $business, $invoice, ['reference' => 'reuse 9001'])->assertCreated();
    }

    public function test_reversal_voids_the_period_reopens_the_invoice_and_keeps_the_reference_claimed(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice, ['reference' => 'REV-4444']);
        $admin = $this->admin();
        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk();

        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', [])->assertStatus(422);
        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'Bank recalled the transfer'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'again'])->assertOk();   // idempotent

        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertNull($invoice->paid_at);
        $period = SubscriptionPeriod::query()->sole();
        $this->assertNotNull($period->voided_at);
        $this->assertSame('Bank recalled the transfer', $period->void_reason);
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PAYMENT_REVERSED);

        // The reopened invoice can be paid again, but not with the reversed transfer.
        $this->submit($owner, $business, $invoice, ['reference' => 'REV-4444'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_REFERENCE_ALREADY_CLAIMED');
        $this->submit($owner, $business, $invoice, ['reference' => 'REV-5555'])->assertCreated();
    }

    /**
     * Contract: spec 9.3 (verified -> reversed: period voided, invoice paid -> open with its due date unchanged) and 25.2 Phase 3 ("define
     * the audited resolution" when a later invoice is already open and reopening would break one-open-invoice). Resolution under test: the
     * REVERSED invoice is the one that comes back, with its original terms; the later invoice carries no money, so the system voids it
     * (audited, void_by null) and it is re-derived from the corrected coverage later. It never silently replaces the reversed obligation.
     * (Before the integration this asserted a 409 refusal; the integrated "stand-in" rewrite was rejected as unsafe.)
     */
    public function test_a_reversal_with_an_unpaid_renewal_invoice_reopens_the_reversed_invoice_and_voids_the_renewal(): void
    {
        [$business, $owner, $sub, $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $admin = $this->admin();
        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $columns = ['amount_minor', 'plan_version_id', 'plan_snapshot', 'expected_period_start', 'issued_at', 'due_at', 'issue_key', 'invoice_number', 'terms_changed', 'currency', 'kind', 'receiving_accounts_snapshot'];
        $raw = fn () => (array) collect((array) \Illuminate\Support\Facades\DB::table('subscription_invoices')->where('id', $invoice->id)->first())->only($columns)->all();
        $original = $raw();
        $renewal = $this->invoice($sub, \App\Models\SubscriptionPlanVersion::query()->firstOrFail(), 250000, ['expected_period_start' => now()->addDays(35), 'kind' => 'renewal']);

        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'Bank recalled the transfer'])->assertOk()->assertJsonPath('data.status', 'reversed');

        $this->assertNotNull(SubscriptionPeriod::query()->sole()->voided_at, 'the reversed coverage is void');
        $invoice->refresh();
        $this->assertSame('open', $invoice->status, 'the reversed invoice is unpaid again and is the invoice to pay');
        $this->assertNull($invoice->paid_at);
        $this->assertSame($original, $raw(), 'every historical term of the reopened invoice is exactly as sold');
        $this->assertSame((string) $payment->id, (string) $invoice->reversed_payment_id);
        $this->assertNull($invoice->replaced_by_invoice_id, 'no invoice stands in for another one');
        $renewal->refresh();
        $this->assertSame('void', $renewal->status);
        $this->assertNull($renewal->void_by, 'voided by the system, not an administrator');
        $this->assertStringContainsString($invoice->invoice_number, (string) $renewal->void_reason);
        $this->assertSame(1, \App\Models\SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('status', 'open')->count());
        $this->assertSame(0, \App\Domain\CommercialBilling\Subscriptions\Payments\CollectedPayments::totalMinor((string) $business->id), 'a reversed payment is not collected money');
        foreach (['subscription_invoice.reopened_after_reversal', 'subscription_invoice.voided_superseded'] as $action) {
            $this->assertSame(1, \App\Models\CommercialAuditRecord::withoutGlobalScopes()->where('action', $action)->count(), $action);
        }
        $this->assertSame([], \App\Domain\CommercialBilling\Subscriptions\SubscriptionLedgerInvariants::violations((string) $sub->id));
    }

    public function test_a_reversal_is_refused_and_changes_nothing_while_the_renewal_invoice_has_a_pending_payment(): void
    {
        [$business, $owner, $sub, $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $admin = $this->admin();
        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $renewal = $this->invoice($sub, \App\Models\SubscriptionPlanVersion::query()->firstOrFail(), 250000, ['expected_period_start' => now()->addDays(35), 'kind' => 'renewal']);
        $renewalPayment = $this->pending($owner, $business, $renewal);

        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_REVERSAL_BLOCKED')
            ->assertJsonPath('error.details.blocking_invoice_id', (string) $renewal->id);

        $this->assertSame('verified', $payment->refresh()->status);
        $this->assertNull(SubscriptionPeriod::query()->sole()->voided_at, 'the period void rolled back with the refusal');
        $this->assertSame('paid', $invoice->refresh()->status);
        $this->assertSame('open', $renewal->refresh()->status);
        $this->assertSame('pending_verification', $renewalPayment->refresh()->status);
        $this->assertSame(250000, \App\Domain\CommercialBilling\Subscriptions\Payments\CollectedPayments::totalMinor((string) $business->id));

        // Once that payment is rejected the reversal can proceed.
        $this->adminPost($admin, 'payments/'.$renewalPayment->id.'/reject', ['reason' => 'not on the statement'])->assertOk();
        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'x'])->assertOk();
        $this->assertSame('open', $invoice->refresh()->status);
        $this->assertSame('void', $renewal->refresh()->status);
    }

    public function test_every_other_transition_is_refused(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $admin = $this->admin();

        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION');
        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $this->adminPost($admin, 'payments/'.$payment->id.'/reject', ['reason' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION');
        $this->adminPost($admin, 'payments/'.$payment->id.'/reverse', ['reason' => 'x'])->assertOk();
        $this->adminPost($admin, 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION');
        $this->adminPost($admin, 'payments/'.$payment->id.'/reject', ['reason' => 'x'])->assertStatus(409);

        $rejected = $this->pending($owner, $business, $invoice, ['reference' => 'OTHER-7777']);
        $this->adminPost($admin, 'payments/'.$rejected->id.'/reject', ['reason' => 'x'])->assertOk();
        $this->adminPost($admin, 'payments/'.$rejected->id.'/verify', ['received_amount_minor' => 250000])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION');

        // The database refuses the same illegal moves on every write path.
        foreach ([['rejected', 'verified'], ['reversed', 'verified'], ['rejected', 'reversed']] as [$from, $to]) {
            $row = SubscriptionPayment::query()->where('status', $from)->firstOrFail();
            try {
                DB::table('subscription_payments')->where('id', $row->id)->update(['status' => $to, 'verified_by_id' => $admin->id, 'verified_amount_minor' => $row->amount_minor]);
                $this->fail("{$from} -> {$to} must be refused by the database");
            } catch (QueryException $e) {
                $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_INVALID_TRANSITION', $e->getMessage());
            }
        }
    }

    public function test_an_unauthenticated_caller_gets_401_on_the_superadmin_routes(): void
    {
        $this->getJson('/api/v1/superadmin/subscription-billing/payments')->assertUnauthorized();
        $this->postJson('/api/v1/superadmin/subscription-billing/payments/'.\Illuminate\Support\Str::uuid().'/verify', ['received_amount_minor' => 1])->assertUnauthorized();
    }

    public function test_only_a_superadmin_can_decide_and_a_missing_two_factor_setup_is_refused(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $payment = $this->pending($owner, $business, $invoice);
        $plain = User::factory()->create();

        foreach (['verify' => ['received_amount_minor' => 250000], 'reject' => ['reason' => 'x'], 'reverse' => ['reason' => 'x']] as $action => $data) {
            $this->actingAs($owner)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$payment->id.'/'.$action, $data)->assertForbidden();
            $this->actingAs($plain)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$payment->id.'/'.$action, $data)->assertForbidden();
        }
        $this->actingAs($owner)->getJson('/api/v1/superadmin/subscription-billing/payments')->assertForbidden();

        config(['security.superadmin.two_factor_required' => true]);
        $this->adminPost($this->admin(), 'payments/'.$payment->id.'/verify', ['received_amount_minor' => 250000])->assertForbidden()->assertJsonPath('error.code', 'TWO_FACTOR_SETUP_REQUIRED');
        $this->assertSame('pending_verification', $payment->refresh()->status);
    }

    public function test_the_queue_lists_pending_first_filters_and_exposes_who_submitted_and_a_streamed_proof(): void
    {
        [$businessA, $ownerA, , $invoiceA] = $this->monthlyBusiness();
        [$businessB, $ownerB, , $invoiceB] = $this->monthlyBusiness();
        $a = $this->pending($ownerA, $businessA, $invoiceA, ['reference' => 'QUEUE-AAAA']);
        $b = $this->pending($ownerB, $businessB, $invoiceB, ['reference' => 'QUEUE-BBBB']);
        $admin = $this->admin();
        $this->adminPost($admin, 'payments/'.$a->id.'/reject', ['reason' => 'x'])->assertOk();

        $list = $this->adminGet($admin, 'payments')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertSame($b->id, $list->json('data.0.id'), 'pending first');
        $this->assertSame($businessB->name, $list->json('data.0.business_name'));
        $this->assertSame($ownerB->name, $list->json('data.0.submitted_by_name'));
        $this->adminGet($admin, 'payments?status=rejected')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $a->id);
        $this->adminGet($admin, 'payments?business_id='.$businessB->id)->assertJsonPath('meta.total', 1);
        $this->adminGet($admin, 'payments?search=BBBB')->assertJsonPath('meta.total', 1);
        $this->adminGet($admin, 'payments?status=bogus')->assertStatus(422);

        $show = $this->adminGet($admin, 'payments/'.$b->id)->assertOk()->assertJsonPath('data.proof.sha256', $b->proof_sha256)->assertJsonPath('data.invoice_amount_minor', 250000);
        $this->assertStringNotContainsString('proof_path', json_encode($show->json()));
        $this->actingAs($admin)->get('/api/v1/superadmin/subscription-billing/payments/'.$b->id.'/proof')->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->adminGet($admin, 'payments/'.\Illuminate\Support\Str::uuid())->assertNotFound();
    }

    public function test_pending_rejected_and_reversed_payments_never_extend_coverage(): void
    {
        [$business, $owner, , $invoice] = $this->monthlyBusiness();
        $admin = $this->admin();
        $p1 = $this->pending($owner, $business, $invoice, ['reference' => 'COV-1111']);
        $this->assertSame(0, SubscriptionPeriod::query()->count());
        $this->adminPost($admin, 'payments/'.$p1->id.'/reject', ['reason' => 'x'])->assertOk();
        $p2 = $this->pending($owner, $business, $invoice, ['reference' => 'COV-2222']);
        $this->adminPost($admin, 'payments/'.$p2->id.'/verify', ['received_amount_minor' => 250000])->assertOk();
        $this->adminPost($admin, 'payments/'.$p2->id.'/reverse', ['reason' => 'x'])->assertOk();

        $this->assertSame(1, SubscriptionPeriod::query()->count());
        $this->assertSame(0, SubscriptionPeriod::query()->whereNull('voided_at')->count(), 'no live coverage remains');
        $this->assertSame(1, $this->writer->activations, 'only the verification activated a period');
    }
}
