<?php

namespace Tests\Feature\MonthlyPhase3\Reversal;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentRefusal;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionReconciliationService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\CommercialAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentException;
use App\Models\SubscriptionRefund;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Money for a subscription that can no longer be activated never waits in `pending_verification` forever: it becomes an audited
 * `payment_not_activatable` exception that keeps the amount and the bank reference (a consumed transfer is never reusable) and goes through
 * the normal reconciliation, including the two-person refund. The payment ends `rejected` with the system reason `cannot_activate`
 * (pending -> rejected is the only terminal move the payment matrix and the DB triggers allow without coverage).
 */
class PaymentAfterCancellationTest extends TestCase
{
    use RefreshDatabase;
    use ReversalHarness;

    protected function tearDown(): void
    {
        $this->tearDownScenario();
        parent::tearDown();
    }

    private function recon(): SubscriptionReconciliationService
    {
        return app(SubscriptionReconciliationService::class);
    }

    private function assertRefused(string $code, callable $action): void
    {
        try {
            $action();
            $this->fail("expected refusal {$code}");
        } catch (PaymentRefusal $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function test_an_immediate_cancellation_moves_a_pending_payment_to_an_exception_and_voids_the_unpayable_invoice(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        $this->bootScenario();
        $i1 = $this->issue();
        $payment = $this->pay($i1, 'TRX-PENDING-CANCEL');
        $this->assertSame('pending_verification', $payment->status);

        app(SubscriptionService::class)->cancelImmediately((string) $this->sub->id, 'Customer closed the restaurant', (string) $this->reverser->id, null, $this->clock('2026-03-06 09:00:00'));

        $payment->refresh();
        $this->assertSame(['rejected', 'cannot_activate', null], [$payment->status, $payment->reject_reason, $payment->rejected_by_id], 'a system rejection: no administrator, stable reason');
        $exception = SubscriptionPaymentException::query()->sole();
        $this->assertSame('payment_not_activatable', $exception->kind);
        $this->assertSame('open', $exception->status);
        $this->assertSame(500000, (int) $exception->amount_minor);
        $this->assertSame((string) $payment->reference_key, (string) $exception->reference_key, 'the bank reference claim moves to the exception');
        $this->assertSame([(string) $i1->id, (string) $payment->id], [(string) $exception->related_invoice_id, (string) $exception->related_payment_id]);
        $this->assertSame((string) $this->reverser->id, (string) $exception->created_by_id);
        $i1->refresh();
        $this->assertSame('void', $i1->status);
        $this->assertNull($i1->void_by);
        $this->assertSame(0, $this->livePeriods()->count(), 'an exception never creates coverage');
        $this->assertSame(0, $this->collected());
        $this->assertSame('cancelled', $this->state());
        $this->assertLedger();
        foreach (['subscription_payment_rejected', 'subscription_exception_opened', 'subscription_invoice.voided'] as $action) {
            $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', $action)->count(), $action);
        }
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::PAYMENT_REJECTED && ($e->facts['system_reason'] ?? null) === 'cannot_activate' && $e->facts['exception_id'] === (string) $exception->id);

        // A consumed transfer can never be reused, by a new payment or by a hand-made exception.
        $this->assertRefused('PAYMENT_REFERENCE_ALREADY_CLAIMED', fn () => $this->recon()->open(['business_id' => (string) $this->business->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 500000, 'reason' => 'again', 'payment_method' => 'bank_transfer', 'reference' => 'TRX-PENDING-CANCEL'], (string) $this->verifier->id));
    }

    public function test_the_exception_can_be_dismissed_or_refunded_by_two_administrators_and_never_linked_to_a_void_invoice(): void
    {
        $this->bootScenario();
        $i1 = $this->issue();
        $payment = $this->pay($i1, 'TRX-REFUND-ME');
        app(SubscriptionService::class)->cancelImmediately((string) $this->sub->id, 'Customer left', (string) $this->reverser->id, null, $this->clock('2026-03-06 09:00:00'));
        $exception = SubscriptionPaymentException::query()->sole();
        $a = $this->verifier;
        $b = $this->reverser;

        $this->assertRefused('SUBSCRIPTION_INVOICE_NOT_OPEN', fn () => $this->recon()->resolve((string) $exception->id, 'link', ['invoice_id' => (string) $i1->id], (string) $a->id));

        // Refund: one administrator requests with the OUTBOUND reference, a different one confirms. The inbound reference is refused as the outbound one.
        $this->assertRefused('SUBSCRIPTION_REFUND_REFERENCE_INVALID', fn () => $this->recon()->resolve((string) $exception->id, 'refund', ['payment_method' => 'bank_transfer', 'reference' => 'TRX-REFUND-ME'], (string) $a->id));
        $requested = $this->recon()->resolve((string) $exception->id, 'refund', ['payment_method' => 'bank_transfer', 'reference' => 'RFND-77001'], (string) $a->id);
        $this->assertSame('open', $requested->status, 'a request alone resolves nothing');
        $this->assertSame(0, SubscriptionRefund::query()->count());
        $this->assertRefused('PAYMENT_SAME_ACTOR', fn () => $this->recon()->confirmRefund((string) $exception->id, (string) $a->id));
        $refund = $this->recon()->confirmRefund((string) $exception->id, (string) $b->id);

        $this->assertSame([500000, (string) $payment->id, (string) $exception->id, (string) $a->id, (string) $b->id], [(int) $refund->amount_minor, (string) $refund->subscription_payment_id, (string) $refund->exception_id, (string) $refund->requested_by_id, (string) $refund->approved_by_id]);
        $this->assertSame('resolved', $exception->refresh()->status);
        $this->assertSame('refunded_off_platform', $exception->resolution);
        $this->assertSame(0, $this->collected(), 'a refunded exception was never collected revenue');
        $this->assertRefused('SUBSCRIPTION_EXCEPTION_NOT_OPEN', fn () => $this->recon()->resolve((string) $exception->id, 'dismiss', ['reason' => 'too late'], (string) $a->id));
        // Even resolved, the transfer stays consumed.
        $this->assertRefused('PAYMENT_REFERENCE_ALREADY_CLAIMED', fn () => $this->recon()->open(['business_id' => (string) $this->business->id, 'kind' => 'unmatched_receipt', 'amount_minor' => 500000, 'reason' => 'again', 'payment_method' => 'bank_transfer', 'reference' => 'TRX-REFUND-ME'], (string) $a->id));
    }

    public function test_dismissing_the_exception_closes_it_with_a_reason(): void
    {
        $this->bootScenario();
        $this->pay($this->issue(), 'TRX-DISMISS');
        app(SubscriptionService::class)->cancelImmediately((string) $this->sub->id, 'Customer left', (string) $this->reverser->id, null, $this->clock('2026-03-06 09:00:00'));
        $exception = SubscriptionPaymentException::query()->sole();

        $this->assertRefused('REASON_REQUIRED', fn () => $this->recon()->resolve((string) $exception->id, 'dismiss', [], (string) $this->verifier->id));
        $done = $this->recon()->resolve((string) $exception->id, 'dismiss', ['reason' => 'Customer confirmed the transfer was returned by the bank'], (string) $this->verifier->id);
        $this->assertSame(['resolved', 'closed_no_action'], [$done->status, $done->resolution]);
    }

    public function test_verifying_after_a_period_end_cancellation_took_effect_creates_an_exception_instead_of_failing_or_hanging(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        $this->bootScenario();
        [, $p1] = $this->payAndVerify($this->issue());
        $i2 = $this->issue('2026-03-29 09:00:00');
        $p2 = $this->pay($i2, 'TRX-RENEWAL-LATE');
        app(SubscriptionService::class)->cancelAtPeriodEnd((string) $this->sub->id, 'Customer is leaving', (string) $this->reverser->id, null, $this->clock('2026-03-30 09:00:00'));
        $this->assertSame('pending_verification', $p2->refresh()->status, 'a period-end cancellation leaves the pending payment alone while it can still extend coverage');
        $this->assertSame('open', $i2->refresh()->status);

        $result = $this->verifyPayment($p2, '2026-04-06 09:00:00');               // the cancellation (5 Apr 09:00) is now in effect

        $this->assertSame(['rejected', 'cannot_activate'], [$result->status, $result->reject_reason]);
        $exception = SubscriptionPaymentException::query()->sole();
        $this->assertSame(['payment_not_activatable', (string) $p2->id, (string) $this->verifier->id], [$exception->kind, (string) $exception->related_payment_id, (string) $exception->created_by_id]);
        $this->assertSame('void', $i2->refresh()->status, 'a renewal nobody can activate is not an obligation');
        $this->assertSame(1, $this->livePeriods()->count(), 'only period 1 exists');
        $this->assertSame(500000, $this->collected(), 'the exception money is not collected');
        $this->assertSame('cancelled', $this->state());
        $this->assertLedger();
        $this->assertNotNull($p1->id);
    }

    public function test_a_payment_submitted_for_a_closed_subscription_goes_straight_to_an_exception(): void
    {
        $this->bootScenario();
        $i1 = $this->issue();
        DB::table('business_subscriptions')->where('id', $this->sub->id)->update(['current_guard' => null]);   // closed (replaced)

        $payment = $this->pay($i1, 'TRX-CLOSED-SUB');

        $this->assertSame(['rejected', 'cannot_activate'], [$payment->status, $payment->reject_reason]);
        $this->assertSame('payment_not_activatable', SubscriptionPaymentException::query()->sole()->kind);
        $this->assertSame('void', $i1->refresh()->status, 'a never-paid invoice of a closed subscription is voided');
        $this->assertSame(0, $this->livePeriods()->count());
        // An idempotent replay of the same submission returns the stored (rejected) payment, creating nothing new.
        $replay = app(\App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService::class)->submit((string) $this->business->id, (string) $i1->id, ['idempotency_key' => $payment->idempotency_key, 'amount_minor' => 500000, 'receiving_account_id' => (string) \App\Models\CommercialReceivingAccount::query()->where('method', 'bank_transfer')->value('id'), 'reference' => 'TRX-CLOSED-SUB', 'accepted_plan_version_id' => (string) $this->v1->id, 'accepted_amount_minor' => 500000], $this->proof(), (string) $this->owner->id);
        $this->assertSame([true, (string) $payment->id], [$replay[1], (string) $replay[0]->id]);
        $this->assertSame(1, SubscriptionPaymentException::query()->count());
    }

    public function test_a_cancellation_at_period_end_voids_the_unpaid_renewal_and_a_later_payment_attempt_is_refused_as_not_open(): void
    {
        $this->bootScenario();
        $this->payAndVerify($this->issue());
        $i2 = $this->issue('2026-03-29 09:00:00');
        app(SubscriptionService::class)->cancelAtPeriodEnd((string) $this->sub->id, 'Customer is leaving', (string) $this->reverser->id, null, $this->clock('2026-03-30 09:00:00'));

        $this->assertSame('void', $i2->refresh()->status);
        $this->assertNull($i2->void_by);
        $this->assertRefused('SUBSCRIPTION_INVOICE_NOT_OPEN', fn () => $this->pay($i2));
        $this->assertSame('active', $this->state(), 'coverage runs to the end of the paid period');
        $this->assertLedger();
    }

    public function test_a_reopened_invoice_is_a_debt_that_cancellation_and_a_failed_payment_never_void(): void
    {
        $this->bootScenario();
        [$i1, $p1] = $this->payAndVerify($this->issue());
        $this->reversePayment($p1, '2026-03-06 09:00:00');
        app(SubscriptionService::class)->cancelImmediately((string) $this->sub->id, 'Customer left', (string) $this->reverser->id, null, $this->clock('2026-03-07 09:00:00'));
        $this->assertSame('open', $i1->refresh()->status, 'the unpaid, reversed invoice is not silently erased by a cancellation');

        $payment = $this->pay($i1, 'TRX-DEBT-PAID');                                       // the customer pays the old debt after leaving

        $this->assertSame('rejected', $payment->status);
        $this->assertSame('open', $i1->refresh()->status, 'only an administrator closes it');
        $this->assertSame('open', SubscriptionPaymentException::query()->sole()->status);
    }

    public function test_pending_payments_of_a_different_subscription_or_business_are_untouched(): void
    {
        $this->bootScenario();
        $mine = $this->pay($this->issue(), 'TRX-MINE');

        // A second, unrelated restaurant with its own pending payment.
        $other = $this->monthlyBusiness(null, null, 'UTC');
        $otherSub = app(SubscriptionService::class)->start($other, $this->v1, CarbonImmutable::now());
        $otherInvoice = app(\App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService::class)->issueDue((string) $otherSub->id, CarbonImmutable::now());
        $otherOwner = User::factory()->create();
        \App\Models\BusinessMember::create(['business_id' => $other->id, 'user_id' => $otherOwner->id, 'role' => 'owner', 'is_active' => true]);
        $theirs = app(\App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService::class)->submit((string) $other->id, (string) $otherInvoice->id, [
            'amount_minor' => 500000, 'receiving_account_id' => (string) \App\Models\CommercialReceivingAccount::query()->where('method', 'bank_transfer')->value('id'), 'reference' => 'TRX-THEIRS',
            'accepted_plan_version_id' => (string) $this->v1->id, 'accepted_amount_minor' => 500000, 'terms_acknowledged' => true, 'idempotency_key' => 'other-1',
        ], $this->proof(), (string) $otherOwner->id)[0];

        app(SubscriptionService::class)->cancelImmediately((string) $this->sub->id, 'Customer left', (string) $this->reverser->id, null, $this->clock('2026-03-06 09:00:00'));

        $this->assertSame('rejected', $mine->refresh()->status);
        $this->assertSame('pending_verification', $theirs->refresh()->status);
        $this->assertSame('open', SubscriptionInvoice::query()->whereKey($otherInvoice->id)->value('status'));
        $this->assertSame(1, SubscriptionPaymentException::query()->count());
    }

    public function test_the_superadmin_apis_show_the_system_rejection_its_exception_and_the_exception_queue_kind(): void
    {
        config(['commercial_billing.monthly.servicing_enabled' => true]);
        $this->bootScenario();
        $payment = $this->pay($this->issue(), 'TRX-API-VIEW');
        app(SubscriptionService::class)->cancelImmediately((string) $this->sub->id, 'Customer left', (string) $this->reverser->id, null, $this->clock('2026-03-06 09:00:00'));
        $exception = SubscriptionPaymentException::query()->sole();

        $row = $this->actingAs($this->verifier)->getJson('/api/v1/superadmin/subscription-billing/payments/'.$payment->id)->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_code', 'cannot_activate')->assertJsonPath('data.exception.id', (string) $exception->id)
            ->assertJsonPath('data.exception.status', 'open')->assertJsonPath('data.activated_period', null);
        $this->assertNotNull($row->json('data.reject_reason'));
        $this->actingAs($this->verifier)->getJson('/api/v1/superadmin/subscription-billing/exceptions')->assertOk()->assertJsonPath('data.0.kind', 'payment_not_activatable')->assertJsonPath('data.0.related_payment_id', (string) $payment->id);
        $owner = $this->actingAs($this->owner)->withHeaders(['X-Business-Id' => (string) $this->business->id])->getJson('/api/v1/billing/subscription/payments')->assertOk();
        $this->assertContains('cannot_activate', array_column($owner->json('data'), 'rejection_code'));
    }
}
