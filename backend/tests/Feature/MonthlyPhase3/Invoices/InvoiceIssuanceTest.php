<?php

namespace Tests\Feature\MonthlyPhase3\Invoices;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Subscriptions\Invoices\InvoiceCoverageReader;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceException;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Issuance of the initial, renewal and reactivation invoice: timing, idempotency, numbering, snapshots and pricing. */
class InvoiceIssuanceTest extends TestCase
{
    use InvoiceFixtures;
    use RefreshDatabase;

    private SubscriptionInvoiceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.subscription.invoice_lead_days' => 7]);
        $this->service = app(SubscriptionInvoiceService::class);
    }

    private function renewing(array $over = [], int $price = 450000): \App\Models\BusinessSubscription
    {
        $sub = $this->subscription($this->makeBusiness(), $this->plan($price), $over);
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');

        return $sub;
    }

    public function test_renewal_is_issued_exactly_at_the_lead_boundary_and_not_a_second_before(): void
    {
        $sub = $this->renewing();
        $opens = $this->at('2026-12-25 00:00:00');                              // 2027-01-01 minus 7 days

        $this->assertNull($this->service->issueDue($sub->id, $opens->subSecond()), 't-1s: too early');
        $this->assertSame(0, SubscriptionInvoice::count());

        $invoice = $this->service->issueDue($sub->id, $opens);                   // t
        $this->assertNotNull($invoice);
        $this->assertSame('renewal', $invoice->kind);
        $this->assertTrue($invoice->expected_period_start->equalTo($this->at('2027-01-01 00:00:00')));
        $this->assertTrue($invoice->due_at->equalTo($this->at('2027-01-01 00:00:00')), 'a renewal is due when the covered period ends');
        $this->assertNull($this->service->issueDue($sub->id, $opens->addSecond()), 't+1s: already issued, nothing new');
        $this->assertSame(1, SubscriptionInvoice::count());
    }

    public function test_the_lead_time_is_configurable(): void
    {
        config(['commercial_billing.subscription.invoice_lead_days' => 3]);
        $sub = $this->renewing();

        $this->assertNull($this->service->issueDue($sub->id, $this->at('2026-12-28 23:59:59')));
        $this->assertNotNull($this->service->issueDue($sub->id, $this->at('2026-12-29 00:00:00')));
    }

    public function test_the_initial_invoice_follows_the_trial_end_and_is_issued_at_the_lead_boundary(): void
    {
        $sub = $this->subscription($this->makeBusiness(), $this->plan(), ['trial_ends_at' => $this->at('2026-12-20 00:00:00')]);
        $opens = $this->at('2026-12-13 00:00:00');

        $this->assertNull($this->service->issueDue($sub->id, $opens->subSecond()));
        $invoice = $this->service->issueDue($sub->id, $opens);
        $this->assertSame('initial', $invoice->kind);
        $this->assertTrue($invoice->expected_period_start->equalTo($this->at('2026-12-20 00:00:00')), 'the first payment starts at the trial end');
        $this->assertFalse($invoice->terms_changed);
    }

    public function test_the_initial_invoice_without_a_trial_is_due_immediately(): void
    {
        $sub = $this->subscription($this->makeBusiness(), $this->plan(), ['started_at' => $this->at('2026-12-05 09:00:00')]);
        $invoice = $this->service->issueDue($sub->id, $this->at('2026-12-05 09:00:00'));

        $this->assertSame('initial', $invoice->kind);
        $this->assertTrue($invoice->due_at->equalTo($invoice->issued_at), 'switch with no trial: first invoice due immediately (spec 8.4)');
    }

    public function test_a_reactivation_invoice_is_issued_after_expiry_with_a_stable_key(): void
    {
        $sub = $this->renewing();
        $this->assertNull($this->service->issueDue($sub->id, $this->at('2026-12-24 23:59:59')));
        $renewal = $this->service->issueDue($sub->id, $this->at('2026-12-25 00:00:00'));
        $this->service->voidOpenInvoice($renewal->id, (string) \Illuminate\Support\Str::uuid(), 'Replaced by a reactivation test');

        $this->assertNull($this->service->issueDue($sub->id, $this->at('2026-12-31 23:59:59')), 'still covered: the voided renewal is not silently replaced');
        $reactivation = $this->service->issueDue($sub->id, $this->at('2027-01-01 00:00:00'));           // coverage lapsed
        $this->assertSame('reactivation', $reactivation->kind);
        $this->assertTrue($reactivation->due_at->equalTo($reactivation->issued_at));
        $this->assertTrue($reactivation->expected_period_start->equalTo($this->at('2027-01-01 00:00:00')));
        $this->assertNull($this->service->issueDue($sub->id, $this->at('2027-01-02 00:00:00')), 'one open invoice per subscription');
    }

    public function test_the_same_issuance_twice_is_the_same_invoice_and_two_open_invoices_are_impossible(): void
    {
        $sub = $this->renewing();
        $now = $this->at('2026-12-26 00:00:00');
        $first = $this->service->issueDue($sub->id, $now);
        $this->assertNull($this->service->issueDue($sub->id, $now));
        $this->assertSame(1, SubscriptionInvoice::count());

        // Even a code path that bypasses the service cannot add a second open invoice or a second invoice for the period.
        $copy = $first->replicate(['id', 'invoice_number', 'issue_key'])->fill(['invoice_number' => 'OPS-X-1', 'issue_key' => 'other-key']);
        try {
            $copy->save();
            $this->fail('A second open invoice must be refused by the database.');
        } catch (QueryException) {
            $this->assertSame(1, SubscriptionInvoice::count());
        }
        $duplicateKey = $first->replicate(['id', 'invoice_number'])->fill(['invoice_number' => 'OPS-X-2', 'status' => 'void']);
        $this->expectException(QueryException::class);
        $duplicateKey->save();                                                    // same issue_key
    }

    public function test_numbers_are_unique_sequential_per_local_month_and_gap_tolerant(): void
    {
        $a = $this->service->issueDue($this->renewing()->id, $this->at('2026-12-26 00:00:00'));
        $b = $this->service->issueDue($this->renewing()->id, $this->at('2026-12-26 00:00:01'));
        $this->assertSame('OPS-202612-000001', $a->invoice_number);
        $this->assertSame('OPS-202612-000002', $b->invoice_number);

        // The month is the platform's local month (Asia/Karachi, UTC+5): 2026-12-31 20:00 UTC is already 1 January there.
        $sub = $this->renewing();
        $c = $this->service->issueDue($sub->id, $this->at('2026-12-31 20:00:00'));
        $this->assertSame('OPS-202701-000001', $c->invoice_number);

        // A rolled-back issuance returns its number; the next one is still unique.
        try {
            DB::transaction(function (): void {
                app(\App\Domain\CommercialBilling\Subscriptions\Invoices\InvoiceNumberGenerator::class)->next(CarbonImmutable::parse('2026-12-27 00:00:00', 'UTC'));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $d = $this->service->issueDue($this->renewing()->id, $this->at('2026-12-27 00:00:00'));
        $this->assertSame('OPS-202612-000003', $d->invoice_number);
        $this->assertSame(SubscriptionInvoice::count(), SubscriptionInvoice::distinct()->count('invoice_number'));
    }

    public function test_the_invoice_carries_immutable_plan_and_receiving_account_snapshots(): void
    {
        CommercialReceivingAccount::create(['method' => 'bank_transfer', 'label' => 'Meezan', 'provider_name' => 'Meezan Bank', 'account_title' => 'OrderPilot', 'account_number' => '0101', 'iban' => 'PK00X', 'is_active' => true, 'display_order' => 1]);
        $version = $this->plan(450000, 'Growth', ['order_placement', 'analytics'], ['ai_daily_runs' => 500]);
        $sub = $this->subscription($this->makeBusiness(), $version);
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        $invoice = $this->service->issueDue($sub->id, $this->at('2026-12-26 00:00:00'));

        $this->assertSame(450000, $invoice->amount_minor);
        $this->assertSame('PKR', $invoice->currency);
        $this->assertSame($version->id, $invoice->plan_version_id);
        $this->assertSame('Growth', $invoice->plan_snapshot['name']);
        $this->assertSame(1, $invoice->plan_snapshot['version']);
        $this->assertSame(450000, $invoice->plan_snapshot['price_minor']);
        $this->assertSame(['order_placement', 'analytics'], array_column($invoice->plan_snapshot['features'], 'key'));
        $this->assertSame(500, $invoice->plan_snapshot['limits'][0]['value']);
        $this->assertSame('Meezan', $invoice->receiving_accounts_snapshot[0]['label']);
        $this->assertArrayNotHasKey('is_active', $invoice->receiving_accounts_snapshot[0]);
        $this->assertStringNotContainsStringIgnoringCase('tax', json_encode($invoice->getAttributes()));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('subscription_invoices', 'tax_minor'));

        // Changing the account list afterwards never rewrites the issued invoice, and the database refuses every edit path.
        CommercialReceivingAccount::query()->update(['label' => 'Changed']);
        $this->assertSame('Meezan', $invoice->refresh()->receiving_accounts_snapshot[0]['label']);
        $other = $this->version($version->plan, 2, 1, 'Other');
        foreach (['amount_minor' => 1, 'plan_version_id' => $other->id, 'invoice_number' => 'OPS-0', 'kind' => 'initial', 'terms_changed' => true, 'issue_key' => 'x'] as $column => $value) {
            try {
                DB::table('subscription_invoices')->where('id', $invoice->id)->update([$column => $value]);
                $this->fail("Editing {$column} must be refused");
            } catch (QueryException $e) {
                $this->assertStringContainsString('SUBSCRIPTION_INVOICE_IMMUTABLE', $e->getMessage());
            }
        }
        foreach ([['plan_snapshot', '{"name":"Hacked"}'], ['receiving_accounts_snapshot', '[]']] as [$column, $value]) {
            try {
                DB::table('subscription_invoices')->where('id', $invoice->id)->update([$column => $value]);
                $this->fail("Editing {$column} must be refused");
            } catch (QueryException $e) {
                $this->assertStringContainsString('SUBSCRIPTION_INVOICE_IMMUTABLE', $e->getMessage());
            }
        }
        $this->expectException(QueryException::class);
        DB::table('subscription_invoices')->where('id', $invoice->id)->delete();
    }

    public function test_a_later_plan_price_never_changes_an_issued_invoice(): void
    {
        $version = $this->plan(450000);
        $sub = $this->subscription($this->makeBusiness(), $version);
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        $invoice = $this->service->issueDue($sub->id, $this->at('2026-12-26 00:00:00'));
        $newVersion = $this->version($version->plan, 2, 999900, 'Growth');
        $sub->update(['plan_version_id' => $newVersion->id]);

        $this->assertSame(450000, $invoice->refresh()->amount_minor);
        $this->assertSame(1, $invoice->plan_snapshot['version']);
    }

    public function test_a_scheduled_plan_change_prices_the_invoice_at_its_effective_period_and_flags_changed_terms(): void
    {
        $v1 = $this->plan(450000);
        $v2 = $this->version($v1->plan, 2, 520000, 'Growth');
        $sub = $this->subscription($this->makeBusiness(), $v1, ['scheduled_plan_version_id' => $v2->id, 'scheduled_effective_period_start' => $this->at('2027-02-01 00:00:00')]);
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00', null, $v1->id);

        $january = $this->service->issueDue($sub->id, $this->at('2026-12-26 00:00:00'));
        $this->assertSame($v1->id, $january->plan_version_id, 'the change is not effective for the January period');
        $this->assertSame(450000, $january->amount_minor);
        $this->assertFalse($january->terms_changed);

        // The January invoice is paid and its period written; the February invoice is the first at or after the effective start.
        $this->period($sub, '2027-01-01 00:00:00', '2027-02-01 00:00:00', null, $v1->id);
        SubscriptionInvoice::query()->whereKey($january->id)->update(['status' => 'void', 'void_reason' => 'test']);
        $february = $this->service->issueDue($sub->id, $this->at('2027-01-25 00:00:00'));
        $this->assertSame($v2->id, $february->plan_version_id);
        $this->assertSame(520000, $february->amount_minor);
        $this->assertTrue($february->terms_changed, 'version differs from the one last paid: the owner must see old and new terms');
        $this->assertSame(2, $february->plan_snapshot['version']);
    }

    public function test_a_boundary_exactly_at_the_scheduled_effective_start_uses_the_new_version(): void
    {
        $v1 = $this->plan(450000);
        $v2 = $this->version($v1->plan, 2, 520000, 'Growth');
        $sub = $this->subscription($this->makeBusiness(), $v1, ['scheduled_plan_version_id' => $v2->id, 'scheduled_effective_period_start' => $this->at('2027-01-01 00:00:00')]);
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00', null, $v1->id);

        $invoice = $this->service->issueDue($sub->id, $this->at('2026-12-25 00:00:00'));
        $this->assertSame($v2->id, $invoice->plan_version_id, 'expected_period_start >= scheduled start (t): new version');

        $sub2 = $this->subscription($this->makeBusiness(), $v1, ['scheduled_plan_version_id' => $v2->id, 'scheduled_effective_period_start' => $this->at('2027-01-01 00:00:01')]);
        $this->period($sub2, '2026-12-01 00:00:00', '2027-01-01 00:00:00', null, $v1->id);
        $this->assertSame($v1->id, $this->service->issueDue($sub2->id, $this->at('2026-12-25 00:00:00'))->plan_version_id, 't+1s: still the old version');
    }

    public function test_an_archived_plan_still_renews_on_its_pinned_version(): void
    {
        $version = $this->plan();
        $version->plan->update(['status' => 'archived', 'archived_at' => now()]);
        $sub = $this->subscription($this->makeBusiness(), $version);
        $this->period($sub, '2026-12-01 00:00:00', '2027-01-01 00:00:00');

        $this->assertNotNull($this->service->issueDue($sub->id, $this->at('2026-12-26 00:00:00')));
    }

    public function test_cancelling_and_closed_subscriptions_get_no_invoices(): void
    {
        $cancelling = $this->renewing(['cancel_at_period_end' => true]);
        $closed = $this->renewing(['current_guard' => null]);
        $cancelled = $this->renewing(['cancelled_at' => $this->at('2026-12-10 00:00:00')]);
        foreach ([$cancelling, $closed, $cancelled] as $sub) {
            $this->assertNull($this->service->issueDue($sub->id, $this->at('2027-01-05 00:00:00')));
        }
        $this->assertSame(0, SubscriptionInvoice::count());
    }

    public function test_coverage_is_read_through_a_replaceable_reader(): void
    {
        $sub = $this->subscription($this->makeBusiness(), $this->plan());
        $double = new class extends InvoiceCoverageReader
        {
            public function coveredUntil(\App\Models\BusinessSubscription $subscription): ?CarbonImmutable
            {
                return CarbonImmutable::parse('2027-03-01 00:00:00', 'UTC');
            }

            public function hasEverBeenCovered(\App\Models\BusinessSubscription $subscription): bool
            {
                return true;
            }

            public function lastCoveredPlanVersionId(\App\Models\BusinessSubscription $subscription): ?string
            {
                return null;
            }
        };
        $this->app->instance(InvoiceCoverageReader::class, $double);
        $service = $this->app->make(SubscriptionInvoiceService::class);

        $this->assertNull($service->issueDue($sub->id, $this->at('2027-02-21 23:59:59')));
        $this->assertTrue($service->issueDue($sub->id, $this->at('2027-02-22 00:00:00'))->expected_period_start->equalTo($this->at('2027-03-01 00:00:00')));
    }

    public function test_the_issued_event_is_raised_once_after_commit_with_a_stable_dedupe_key(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        $sub = $this->renewing();
        $invoice = $this->service->issueDue($sub->id, $this->at('2026-12-26 00:00:00'));
        $this->service->issueDue($sub->id, $this->at('2026-12-26 00:15:00'));

        Event::assertDispatchedTimes(SubscriptionLifecycleEvent::class, 1);
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn (SubscriptionLifecycleEvent $e) => $e->kind === SubscriptionLifecycleEvent::INVOICE_ISSUED
            && $e->dedupeKey === 'invoice-issued:'.$invoice->id && $e->businessId === $invoice->business_id && $e->subscriptionId === $sub->id && $e->entityId === $invoice->id
            && $e->facts['amount_minor'] === 450000 && ! array_key_exists('proof_path', $e->facts));
    }

    public function test_no_event_leaks_out_of_a_rolled_back_issuance(): void
    {
        Event::fake([SubscriptionLifecycleEvent::class]);
        $sub = $this->renewing();
        try {
            DB::transaction(function () use ($sub): void {
                $this->service->issueDue($sub->id, $this->at('2026-12-26 00:00:00'));
                throw new \RuntimeException('outer failure');
            });
        } catch (\RuntimeException) {
        }
        Event::assertNotDispatched(SubscriptionLifecycleEvent::class);
        $this->assertSame(0, SubscriptionInvoice::count());
    }

    public function test_the_due_reminder_seam_raises_one_fact_per_stage_for_open_invoices_only(): void
    {
        $invoice = $this->service->issueDue($this->renewing()->id, $this->at('2026-12-26 00:00:00'));
        Event::fake([SubscriptionLifecycleEvent::class]);

        $this->assertTrue($this->service->raiseDueReminder($invoice, '3d'));
        $this->assertFalse($this->service->raiseDueReminder($invoice, 'bogus'));
        Event::assertDispatched(SubscriptionLifecycleEvent::class, fn ($e) => $e->kind === SubscriptionLifecycleEvent::INVOICE_DUE_REMINDER && $e->dedupeKey === 'invoice-due-reminder:'.$invoice->id.':3d');

        SubscriptionInvoice::query()->whereKey($invoice->id)->update(['status' => 'void']);
        $this->assertFalse($this->service->raiseDueReminder($invoice->refresh(), '1d'));
    }

    public function test_issuance_writes_an_audit_record_and_the_void_requires_a_reason_and_no_live_payment(): void
    {
        $invoice = $this->service->issueDue($this->renewing()->id, $this->at('2026-12-26 00:00:00'));
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.issued')->where('business_id', $invoice->business_id)->count());

        $actor = (string) \Illuminate\Support\Str::uuid();
        try {
            $this->service->voidOpenInvoice($invoice->id, $actor, '  ');
            $this->fail('a reason is required');
        } catch (SubscriptionInvoiceException $e) {
            $this->assertSame('SUBSCRIPTION_INVOICE_REASON_REQUIRED', $e->errorCode);
        }

        $payment = $this->pendingPayment($invoice);
        try {
            $this->service->voidOpenInvoice($invoice->id, $actor, 'Issued with the wrong plan');
            $this->fail('a live payment blocks the void');
        } catch (SubscriptionInvoiceException $e) {
            $this->assertSame('SUBSCRIPTION_INVOICE_HAS_LIVE_PAYMENT', $e->errorCode);
        }
        $payment->forceFill(['status' => 'rejected', 'rejected_by_id' => $actor, 'rejected_at' => now(), 'reject_reason' => 'x'])->save();

        $voided = $this->service->voidOpenInvoice($invoice->id, $actor, 'Issued with the wrong plan');
        $this->assertSame('void', $voided->status);
        $this->assertSame('Issued with the wrong plan', $voided->void_reason);
        $this->assertSame($actor, $voided->void_by);
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_invoice.voided')->sole();
        $this->assertSame('Issued with the wrong plan', $audit->reason);
        $this->assertSame($invoice->business_id, $audit->business_id);

        try {
            $this->service->voidOpenInvoice($invoice->id, $actor, 'Voiding twice');
            $this->fail('only an open invoice can be voided');
        } catch (SubscriptionInvoiceException $e) {
            $this->assertSame('SUBSCRIPTION_INVOICE_NOT_OPEN', $e->errorCode);
        }
        $this->assertSame('void', DB::table('subscription_invoices')->where('id', $invoice->id)->value('status'));
    }

    public function test_a_paid_invoice_cannot_be_voided_and_a_void_invoice_cannot_come_back(): void
    {
        $invoice = $this->service->issueDue($this->renewing()->id, $this->at('2026-12-26 00:00:00'));
        $this->verify($this->pendingPayment($invoice));
        $this->expectException(SubscriptionInvoiceException::class);
        try {
            $this->service->voidOpenInvoice($invoice->id, (string) \Illuminate\Support\Str::uuid(), 'Trying to void a paid one');
        } finally {
            $this->assertSame('paid', $invoice->refresh()->status);
            try {
                DB::table('subscription_invoices')->where('id', $invoice->id)->update(['status' => 'void']);
                $this->fail('the database refuses paid -> void');
            } catch (QueryException $e) {
                $this->assertStringContainsString('SUBSCRIPTION_INVOICE_IMMUTABLE', $e->getMessage());
            }
        }
    }

    public function test_the_superadmin_reactivation_invoice_needs_a_lapsed_subscription_and_no_open_invoice(): void
    {
        $sub = $this->renewing();
        $actor = (string) \Illuminate\Support\Str::uuid();
        try {
            $this->service->issueReactivationInvoice($sub->id, $actor, 'Restaurant asked to come back', $this->at('2026-12-31 23:59:59'));
            $this->fail('still covered');
        } catch (SubscriptionInvoiceException $e) {
            $this->assertSame('SUBSCRIPTION_STILL_COVERED', $e->errorCode);
        }
        $first = $this->service->issueReactivationInvoice($sub->id, $actor, 'Restaurant asked to come back', $this->at('2027-01-01 00:00:00'));
        $this->assertSame('reactivation', $first->kind);
        try {
            $this->service->issueReactivationInvoice($sub->id, $actor, 'Again please', $this->at('2027-01-01 00:00:01'));
            $this->fail('one open invoice');
        } catch (SubscriptionInvoiceException $e) {
            $this->assertSame('SUBSCRIPTION_INVOICE_ALREADY_OPEN', $e->errorCode);
        }
        $this->service->voidOpenInvoice($first->id, $actor, 'Wrong plan version on it');
        $second = $this->service->issueReactivationInvoice($sub->id, $actor, 'Reissue at the current version', $this->at('2027-01-01 00:00:02'));
        $this->assertNotSame($first->issue_key, $second->issue_key);
        $this->assertSame('open', $second->status);
    }
}
