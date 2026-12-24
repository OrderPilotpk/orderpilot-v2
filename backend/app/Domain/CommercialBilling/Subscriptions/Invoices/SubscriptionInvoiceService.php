<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Plans\LimitCatalog;
use App\Domain\CommercialBilling\Subscriptions\PinnedVersionDeriver;
use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use App\Domain\CommercialBilling\Transitions\PendingTransitionGuard;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

/**
 * Subscription invoices (spec §9, §8.4): issuance of the initial, renewal and reactivation invoice, voiding, and the reversal seam.
 * See docs/billing/SUBSCRIPTION_INVOICES.md for the rules and the reversal decision table.
 *
 * Lock order (spec §17): business row -> subscription row -> invoice row (the payment row is the payment stream's). The issuing
 * transaction also increments the invoice counter, a leaf lock taken last. An issuance is idempotent twice over: the `issue_key`
 * ("<subscription>:<expected period start>:<kind>") is unique, and the one-open-invoice and one-non-void-invoice-per-period partial
 * unique indexes refuse a second invoice even if two different code paths race.
 */
class SubscriptionInvoiceService
{
    public const DUE_REMINDER_STAGES = ['3d', '1d'];

    public function __construct(
        private readonly InvoiceCoverageReader $coverage,
        private readonly InvoiceNumberGenerator $numbers,
        private readonly CommercialReceivingAccountService $receivingAccounts,
        private readonly CommercialAuditService $audit,
        private readonly PinnedVersionDeriver $pinned,
    ) {}

    // ---- issuance -------------------------------------------------------------------------------------------------------------

    /**
     * Issues the invoice that is due for one subscription at `$now`, if any. Returns the NEW invoice, or null when nothing was due
     * (not yet in the lead window, an open invoice already exists, the subscription is closed or cancelling, or this exact issuance
     * already happened). Safe to call repeatedly and concurrently.
     */
    public function issueDue(string $subscriptionId, ?CarbonImmutable $now = null): ?SubscriptionInvoice
    {
        $now ??= CarbonImmutable::now('UTC');
        $probe = BusinessSubscription::query()->find($subscriptionId);
        if ($probe === null || $this->decide($probe, $now) === null) {
            return null;                                                       // the cheap exit: no locks when nothing is due
        }

        return DB::transaction(function () use ($subscriptionId, $now): ?SubscriptionInvoice {
            [, $subscription] = $this->lockChain($subscriptionId);
            $decision = $this->decide($subscription, $now);
            if ($decision === null) {
                return null;
            }
            [$kind, $expectedStart] = $decision;
            $issueKey = $this->nextAutomaticIssueKey($this->issueKey($subscription->id, $expectedStart, $kind));
            if ($issueKey === null) {
                return null;                                                   // already issued (it may since have been paid, or voided by an administrator)
            }
            if (SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('expected_period_start', $expectedStart)->where('status', '<>', SubscriptionInvoice::STATUS_VOID)->exists()) {
                return null;                                                   // the period is already billed by a live invoice
            }

            return $this->create($subscription, $kind, $expectedStart, $now, $issueKey, null, null);
        });
    }

    /**
     * SuperAdmin action (spec §14.2): a fresh reactivation invoice at the current pinned version for a lapsed subscription, e.g. after
     * voiding a stale invoice. Refused while an invoice is open or while the restaurant is still covered.
     */
    public function issueReactivationInvoice(string $subscriptionId, string $actorId, string $reason, ?CarbonImmutable $now = null): SubscriptionInvoice
    {
        $now ??= CarbonImmutable::now('UTC');
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($subscriptionId, $actorId, $reason, $now): SubscriptionInvoice {
            [, $subscription] = $this->lockChain($subscriptionId);
            if ($subscription->current_guard !== BusinessSubscription::GUARD_CURRENT) {
                throw new SubscriptionInvoiceException('SUBSCRIPTION_INACTIVE', 'The subscription is closed.');
            }
            if (SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', SubscriptionInvoice::STATUS_OPEN)->exists()) {
                throw new SubscriptionInvoiceException('SUBSCRIPTION_INVOICE_ALREADY_OPEN', 'The subscription already has an open invoice. Void it first.');
            }
            $lapsedAt = $this->coverage->coveredUntil($subscription) ?? CarbonImmutable::instance($subscription->started_at);
            if ($now->lt($lapsedAt)) {
                throw new SubscriptionInvoiceException('SUBSCRIPTION_STILL_COVERED', 'The restaurant is still covered; the renewal invoice is issued automatically.');
            }
            $base = $this->issueKey($subscription->id, $lapsedAt, SubscriptionInvoice::KIND_REACTIVATION);
            $sequence = SubscriptionInvoice::query()->where('issue_key', 'like', $base.'%')->count();
            $issueKey = $sequence === 0 ? $base : $base.':'.($sequence + 1);

            return $this->create($subscription, SubscriptionInvoice::KIND_REACTIVATION, $lapsedAt, $now, $issueKey, $actorId, $reason);
        });
    }

    /**
     * What is due at `$now`: [kind, expected period start] or null. Pure reads, called before and again under the locks.
     *
     * @return array{0: string, 1: CarbonImmutable}|null
     */
    public function decide(BusinessSubscription $subscription, CarbonImmutable $now): ?array
    {
        if ($subscription->current_guard !== BusinessSubscription::GUARD_CURRENT || $subscription->cancel_at_period_end || $subscription->cancelled_at !== null) {
            return null;                                                       // closed, or cancelling: no further invoices (spec §8.4, A-3)
        }
        if (PendingTransitionGuard::suppressesInvoicing((string) $subscription->business_id, $now)) {
            return null;                                                       // a monthly -> PAYG transition is pending: no invoice for its boundary (MT-6)
        }
        if (SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', SubscriptionInvoice::STATUS_OPEN)->exists()) {
            return null;                                                       // one open invoice per subscription
        }
        $lead = max(0, (int) config('commercial_billing.subscription.invoice_lead_days', 7));
        $started = CarbonImmutable::instance($subscription->started_at);
        $covered = $this->coverage->coveredUntil($subscription);

        $hadInitial = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('kind', SubscriptionInvoice::KIND_INITIAL)->exists();
        if (! $hadInitial && ! $this->coverage->hasEverBeenCovered($subscription)) {
            $first = $subscription->trial_ends_at !== null ? CarbonImmutable::instance($subscription->trial_ends_at)->max($started) : $started;

            return $now->gte($first->subDays($lead)) ? [SubscriptionInvoice::KIND_INITIAL, $first] : null;
        }

        $end = $covered ?? $started;
        if ($now->gte($end)) {
            return [SubscriptionInvoice::KIND_REACTIVATION, $end];             // coverage has lapsed: bill from now (the period starts at verification)
        }

        return $now->gte($end->subDays($lead)) ? [SubscriptionInvoice::KIND_RENEWAL, $end] : null;
    }

    /** Creates the invoice. The caller holds business -> subscription locks inside a transaction. */
    private function create(BusinessSubscription $subscription, string $kind, CarbonImmutable $expectedStart, CarbonImmutable $now, string $issueKey, ?string $actorId, ?string $reason): SubscriptionInvoice
    {
        $effectiveRef = $kind === SubscriptionInvoice::KIND_REACTIVATION ? $expectedStart->max($now) : $expectedStart;
        $version = $this->versionFor($subscription, $effectiveRef);
        $lastVersionId = $kind === SubscriptionInvoice::KIND_INITIAL ? null : $this->lastAcceptedVersionId($subscription);
        $dueAt = $kind === SubscriptionInvoice::KIND_REACTIVATION ? $now : $expectedStart->max($now);

        try {
            $invoice = DB::transaction(function () use ($subscription, $kind, $expectedStart, $now, $issueKey, $version, $lastVersionId, $dueAt): SubscriptionInvoice {   // a savepoint: a refused insert must not poison the outer transaction
                return SubscriptionInvoice::query()->create([
                    'invoice_number' => $this->numbers->next($now),
                    'business_id' => $subscription->business_id,
                    'subscription_id' => $subscription->id,
                    'plan_version_id' => $version->id,
                    'plan_snapshot' => $this->planSnapshot($version),
                    'amount_minor' => (int) $version->price_minor,
                    'currency' => $version->currency ?: 'PKR',
                    'kind' => $kind,
                    'expected_period_start' => $expectedStart,
                    'issued_at' => $now,
                    'due_at' => $dueAt,
                    'status' => SubscriptionInvoice::STATUS_OPEN,
                    'terms_changed' => $lastVersionId !== null && $lastVersionId !== $version->id,
                    'receiving_accounts_snapshot' => $this->receivingAccounts->getActiveSnapshot(),
                    'issue_key' => $issueKey,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            $existing = SubscriptionInvoice::query()->where('issue_key', $issueKey)->first();
            if ($existing !== null) {
                return $existing;                                              // the same logical issuance won the race: same invoice
            }
            throw new SubscriptionInvoiceException('SUBSCRIPTION_INVOICE_PERIOD_EXISTS', 'The subscription already has an open or paid invoice for this period.');
        }

        $this->audit->record($subscription->business_id, 'subscription_invoice.issued', $invoice, $actorId === null ? 'system' : 'superadmin', $actorId, $reason, $invoice->invoice_number, null, [
            'kind' => $kind, 'amount_minor' => $invoice->amount_minor, 'plan_version_id' => $version->id, 'expected_period_start' => $expectedStart->toIso8601String(), 'terms_changed' => $invoice->terms_changed,
        ], 'subscription-invoice-issued:'.$invoice->id);
        $this->raiseAfterCommit(SubscriptionLifecycleEvent::INVOICE_ISSUED, $invoice, 'invoice-issued:'.$invoice->id, $now, [
            'invoice_number' => $invoice->invoice_number, 'kind' => $kind, 'amount_minor' => $invoice->amount_minor, 'currency' => $invoice->currency,
            'due_at' => $dueAt->toIso8601String(), 'expected_period_start' => $expectedStart->toIso8601String(), 'terms_changed' => $invoice->terms_changed,
        ]);

        return $invoice;
    }

    /** The version for an invoice: the scheduled one once its effective period start has been reached (spec §8.6), else the pinned one. */
    private function versionFor(BusinessSubscription $subscription, CarbonImmutable $effectiveRef): SubscriptionPlanVersion
    {
        $versionId = $subscription->plan_version_id;
        if ($subscription->scheduled_plan_version_id !== null && $subscription->scheduled_effective_period_start !== null
            && $effectiveRef->gte(CarbonImmutable::instance($subscription->scheduled_effective_period_start))) {
            $versionId = $subscription->scheduled_plan_version_id;
        }
        $version = SubscriptionPlanVersion::query()->find($versionId);
        if ($version === null || $version->status === SubscriptionPlanVersion::STATUS_DRAFT) {
            throw new SubscriptionInvoiceException('SUBSCRIPTION_PLAN_VERSION_UNAVAILABLE', 'The plan version to bill is missing or not published.');
        }

        return $version;
    }

    /** The version the restaurant last accepted: the latest non-voided period's, else the latest paid invoice's, else the latest invoice's. */
    private function lastAcceptedVersionId(BusinessSubscription $subscription): ?string
    {
        return $this->coverage->lastCoveredPlanVersionId($subscription)
            ?? SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', SubscriptionInvoice::STATUS_PAID)->orderByDesc('issued_at')->value('plan_version_id')
            ?? SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', '<>', SubscriptionInvoice::STATUS_VOID)->orderByDesc('issued_at')->value('plan_version_id');
    }

    /**
     * What the restaurant is buying, frozen on the invoice: name, version, price, and a human summary of features and limits (labels
     * included, so an old invoice never changes when the catalog is reworded).
     *
     * @return array<string, mixed>
     */
    public function planSnapshot(SubscriptionPlanVersion $version): array
    {
        $features = [];
        foreach ((array) $version->features as $key) {
            $features[] = ['key' => (string) $key, 'label' => FeatureCatalog::FEATURES[$key]['name'] ?? (string) $key];
        }
        $limits = [];
        foreach ((array) $version->limits as $key => $value) {
            $limits[] = ['key' => (string) $key, 'label' => LimitCatalog::LIMITS[$key]['label'] ?? (string) $key, 'value' => $value, 'unit' => LimitCatalog::LIMITS[$key]['unit'] ?? null];
        }

        return [
            'plan_id' => (string) $version->plan_id, 'plan_version_id' => (string) $version->id, 'name' => (string) $version->name, 'version' => (int) $version->version,
            'description' => $version->description, 'price_minor' => (int) $version->price_minor, 'currency' => $version->currency ?: 'PKR', 'interval' => $version->interval ?: 'month',
            'features' => $features, 'limits' => $limits,
        ];
    }

    // ---- void -----------------------------------------------------------------------------------------------------------------

    /**
     * Voids an OPEN invoice (SuperAdmin, with a reason; audited). Refused while a payment is pending or verified for it (reject the
     * pending one first). A void invoice is terminal; the renewal job never re-issues an invoice an administrator voided.
     */
    public function voidOpenInvoice(string $invoiceId, string $actorId, string $reason): SubscriptionInvoice
    {
        $reason = $this->requireReason($reason);
        $probe = SubscriptionInvoice::query()->find($invoiceId);
        if ($probe === null) {
            throw new SubscriptionInvoiceException('SUBSCRIPTION_INVOICE_NOT_FOUND', 'Invoice not found.', 404);
        }

        return DB::transaction(function () use ($probe, $actorId, $reason): SubscriptionInvoice {
            [, , $invoice] = $this->lockChain($probe->subscription_id, $probe->id);
            if ($invoice->status !== SubscriptionInvoice::STATUS_OPEN) {
                throw new SubscriptionInvoiceException('SUBSCRIPTION_INVOICE_NOT_OPEN', 'Only an open invoice can be voided.');
            }
            if ($this->hasLivePayment($invoice)) {
                throw new SubscriptionInvoiceException('SUBSCRIPTION_INVOICE_HAS_LIVE_PAYMENT', 'A payment is pending or verified for this invoice. Reject or reverse it first.');
            }
            $this->markVoid($invoice, $reason, $actorId, CarbonImmutable::now('UTC'));
            $this->audit->record($invoice->business_id, 'subscription_invoice.voided', $invoice, 'superadmin', $actorId, $reason, $invoice->invoice_number, ['status' => 'open'], ['status' => 'void'], 'subscription-invoice-voided:'.$invoice->id);

            return $invoice->refresh();
        });
    }

    /**
     * Voids every open invoice of a subscription that carries no live payment and was never paid before, because the subscription is
     * being cancelled (nothing can be activated by paying it). An invoice reopened by a payment reversal stays open: it records money
     * that is still owed. The caller holds business -> (reference locks) -> subscription. System action: `void_by` stays
     * null and the audit actor is the administrator who cancelled. Returns the voided invoices.
     *
     * @return list<SubscriptionInvoice>
     */
    public function voidOpenInvoicesForCancellation(BusinessSubscription $subscription, string $reason, ?string $actorId, CarbonImmutable $at): array
    {
        $voided = [];
        foreach (SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('status', SubscriptionInvoice::STATUS_OPEN)->orderBy('id')->lockForUpdate()->get() as $invoice) {
            if ($this->hasLivePayment($invoice) || $invoice->reversed_payment_id !== null) {
                continue;                                                      // a pending payment is routed to an exception by the caller; a reopened invoice is a debt only an administrator closes
            }
            $this->markVoid($invoice, $reason, null, $at);
            $this->audit->record($invoice->business_id, 'subscription_invoice.voided', $invoice, $actorId === null ? 'system' : 'superadmin', $actorId, $reason, $invoice->invoice_number, ['status' => 'open'], ['status' => 'void', 'cause' => 'subscription_cancelled'], 'subscription-invoice-voided:'.$invoice->id);
            $voided[] = $invoice->refresh();
        }

        return $voided;
    }

    /**
     * After a payment for it became an exception because the subscription can no longer be activated: voids the invoice (system) when it
     * was never paid before (an unrequested renewal of a cancelled subscription is no obligation). An invoice that was reopened by a
     * reversal (`reversed_payment_id` set) stays open: that money really is still owed and an administrator decides. The caller holds
     * the locks. Returns whether it was voided.
     */
    public function voidWhenUnpayable(SubscriptionInvoice $invoice, string $reason, ?string $actorId, CarbonImmutable $at): bool
    {
        $invoice = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        if ($invoice->status !== SubscriptionInvoice::STATUS_OPEN || $invoice->reversed_payment_id !== null || $this->hasLivePayment($invoice)) {
            return false;
        }
        $this->markVoid($invoice, $reason, null, $at);
        $this->audit->record($invoice->business_id, 'subscription_invoice.voided', $invoice, $actorId === null ? 'system' : 'superadmin', $actorId, $reason, $invoice->invoice_number, ['status' => 'open'], ['status' => 'void', 'cause' => 'subscription_not_activatable'], 'subscription-invoice-voided:'.$invoice->id);

        return true;
    }

    private function hasLivePayment(SubscriptionInvoice $invoice): bool
    {
        return SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->whereIn('status', [SubscriptionPayment::PENDING, SubscriptionPayment::VERIFIED])->exists();
    }

    private function markVoid(SubscriptionInvoice $invoice, string $reason, ?string $actorId, CarbonImmutable $at): void
    {
        $invoice->status = SubscriptionInvoice::STATUS_VOID;
        $invoice->void_reason = mb_substr($reason, 0, 500);
        $invoice->void_by = $actorId;                                          // null = voided by the system: only those may be re-issued automatically
        $invoice->voided_at = $at;
        $invoice->save();
    }

    // ---- reversal seam (called by the payment stream) --------------------------------------------------------------------------

    /**
     * Whether the paid invoice of a payment that is about to be reversed can be reopened without destroying an obligation that has money
     * attached. Refuses (`SUBSCRIPTION_REVERSAL_BLOCKED`, 409, nothing changed) when ANOTHER open invoice of the subscription already has
     * a pending payment: that payment has to be rejected, or verified, first. Pure read: call it before the period is voided.
     */
    public function assertReopenable(SubscriptionPayment $payment): void
    {
        $invoice = SubscriptionInvoice::query()->findOrFail($payment->subscription_invoice_id);
        foreach (SubscriptionInvoice::query()->where('subscription_id', $invoice->subscription_id)->where('status', SubscriptionInvoice::STATUS_OPEN)->where('id', '<>', $invoice->id)->get() as $other) {
            if ($this->hasLivePayment($other)) {
                throw new SubscriptionInvoiceException('SUBSCRIPTION_REVERSAL_BLOCKED', "Invoice {$other->invoice_number} already has a payment waiting for verification. Reject or verify that payment first, then reverse this one. Nothing was changed.", 409, ['blocking_invoice_id' => (string) $other->id, 'blocking_invoice_number' => $other->invoice_number]);
            }
        }
    }

    /**
     * W3 calls this INSIDE its reversal transaction, after it marked the payment `reversed` and voided the period, while it holds
     * business -> reference -> subscription -> invoices (the reversed one and every open one, by id) -> payment. docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md
     * explains the design; in short:
     *
     *  - The invoice whose money was reversed goes paid -> open with its ORIGINAL snapshot, amount, version, expected period start and
     *    due date (the obligation really is unpaid again, and the customer's consent to exactly those terms stays valid). It is never
     *    replaced by another invoice.
     *  - An open invoice of the same subscription carries no money (it would otherwise block the reopening: one open invoice per
     *    subscription). It is voided by the system with an audited reason, and renewal issuance derives a fresh invoice from the
     *    corrected coverage afterwards (a revision of the issue key; see {@see nextAutomaticIssueKey}). If it has a live payment the
     *    reversal is refused instead ({@see assertReopenable}).
     *  - The plan-version pointer is reconciled from the records, never rolled back blindly ({@see PinnedVersionDeriver}).
     *
     * Idempotent: a repeated call for the same reversal changes nothing.
     */
    public function reopenAfterReversal(SubscriptionPayment $payment, ?string $actorId = null, ?CarbonImmutable $at = null): InvoiceReversalOutcome
    {
        $at ??= CarbonImmutable::now('UTC');
        if ($payment->status !== SubscriptionPayment::REVERSED) {
            throw new InvalidArgumentException('reopenAfterReversal() must be called after the payment is marked reversed.');
        }
        $invoice = SubscriptionInvoice::query()->whereKey($payment->subscription_invoice_id)->lockForUpdate()->firstOrFail();
        if ($invoice->status !== SubscriptionInvoice::STATUS_PAID) {
            return new InvoiceReversalOutcome(InvoiceReversalOutcome::NOOP, $invoice);   // already open (a repeat call) or void
        }
        if (SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->where('id', '<>', $payment->id)->where('status', SubscriptionPayment::VERIFIED)->exists()) {
            return new InvoiceReversalOutcome(InvoiceReversalOutcome::NOOP, $invoice);   // another verified payment still backs it
        }

        $this->assertReopenable($payment);
        $superseded = [];
        foreach (SubscriptionInvoice::query()->where('subscription_id', $invoice->subscription_id)->where('status', SubscriptionInvoice::STATUS_OPEN)->where('id', '<>', $invoice->id)->orderBy('id')->lockForUpdate()->get() as $other) {
            $reason = "Superseded: invoice {$invoice->invoice_number} is unpaid again because its payment was reversed. It is open again with its original terms; a new invoice is issued from the corrected coverage once it is settled.";
            $this->markVoid($other, $reason, null, $at);
            $this->audit->record($other->business_id, 'subscription_invoice.voided_superseded', $other, $actorId === null ? 'system' : 'superadmin', $actorId, $reason, $other->invoice_number, ['status' => 'open'], [
                'status' => 'void', 'reopened_invoice_id' => (string) $invoice->id, 'reversed_payment_id' => (string) $payment->id,
            ], 'subscription-invoice-superseded:'.$other->id.':'.$payment->id);
            $superseded[] = $other->refresh();
        }

        $invoice->status = SubscriptionInvoice::STATUS_OPEN;
        $invoice->paid_at = null;
        $invoice->reversed_at = $at;
        $invoice->reversed_payment_id = $payment->id;
        $invoice->save();                                                      // only status and the marker columns change; every financial column is guarded by the DB
        $this->audit->record($invoice->business_id, 'subscription_invoice.reopened_after_reversal', $invoice, $actorId === null ? 'system' : 'superadmin', $actorId, $payment->reverse_reason, $invoice->invoice_number, ['status' => 'paid'], [
            'status' => 'open', 'reversed_payment_id' => (string) $payment->id, 'superseded_invoice_ids' => array_map(fn (SubscriptionInvoice $i) => (string) $i->id, $superseded),
        ], 'subscription-invoice-reopened:'.$invoice->id.':'.$payment->id);

        $subscription = BusinessSubscription::query()->findOrFail($invoice->subscription_id);
        $corrected = $this->pinned->reconcile($subscription);
        if ($corrected !== null) {
            $this->audit->record($invoice->business_id, 'subscription.plan_pointer_reconciled', $subscription, 'system', null, 'Derived from the live periods and issued invoices after a payment reversal.', null,
                ['plan_version_id' => $corrected[0]], ['plan_version_id' => $corrected[1]], 'subscription-pointer-reconciled:'.$payment->id);
        }

        return new InvoiceReversalOutcome($superseded === [] ? InvoiceReversalOutcome::REOPENED : InvoiceReversalOutcome::REOPENED_SUPERSEDING, $invoice->refresh(), $superseded);
    }

    /**
     * The issue key for an AUTOMATIC issuance of the invoice identified by `$base` (subscription:expected start:kind), or null when it
     * must not be issued. A key is unique forever (void rows included), so a period whose only invoices were voided by the SYSTEM
     * (a reversal superseded them) is issued again under a revision suffix `:rN`; a period with a live invoice, or one an administrator
     * voided on purpose, is never issued automatically.
     */
    private function nextAutomaticIssueKey(string $base): ?string
    {
        $rows = SubscriptionInvoice::query()->where('issue_key', $base)->orWhere('issue_key', 'like', $base.':r%')->get(['status', 'void_by']);
        if ($rows->isEmpty()) {
            return $base;
        }
        if ($rows->contains(fn ($r) => $r->status !== SubscriptionInvoice::STATUS_VOID || $r->void_by !== null)) {
            return null;
        }

        return $base.':r'.($rows->count() + 1);
    }

    // ---- reminders seam (W4 owns the schedule) -----------------------------------------------------------------------------------

    /** Raises the due-reminder fact for an OPEN invoice at a stage ('3d' or '1d'); the dedupe key is stable per invoice and stage. */
    public function raiseDueReminder(SubscriptionInvoice $invoice, string $stage, ?CarbonImmutable $now = null): bool
    {
        if (! in_array($stage, self::DUE_REMINDER_STAGES, true) || $invoice->status !== SubscriptionInvoice::STATUS_OPEN) {
            return false;
        }
        $this->raiseAfterCommit(SubscriptionLifecycleEvent::INVOICE_DUE_REMINDER, $invoice, 'invoice-due-reminder:'.$invoice->id.':'.$stage, $now ?? CarbonImmutable::now('UTC'), [
            'invoice_number' => $invoice->invoice_number, 'amount_minor' => $invoice->amount_minor, 'currency' => $invoice->currency, 'due_at' => $invoice->due_at->toIso8601String(), 'stage' => $stage,
        ]);

        return true;
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------------------

    public function issueKey(string $subscriptionId, CarbonImmutable $expectedStart, string $kind): string
    {
        return $subscriptionId.':'.$expectedStart->utc()->format('Y-m-d\TH:i:s\Z').':'.$kind;
    }

    /**
     * Takes business -> subscription (-> invoice) in the spec's order and returns them freshly read under the locks.
     *
     * @return array{0: object, 1: BusinessSubscription, 2?: SubscriptionInvoice}
     */
    private function lockChain(string $subscriptionId, ?string $invoiceId = null): array
    {
        $businessId = BusinessSubscription::query()->whereKey($subscriptionId)->value('business_id');
        if ($businessId === null) {
            throw new SubscriptionInvoiceException('SUBSCRIPTION_NOT_FOUND', 'Subscription not found.', 404);
        }
        $business = DB::table('businesses')->where('id', $businessId)->lockForUpdate()->first();
        $subscription = BusinessSubscription::query()->whereKey($subscriptionId)->lockForUpdate()->firstOrFail();
        if ($invoiceId === null) {
            return [$business, $subscription];
        }
        $invoice = SubscriptionInvoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();

        return [$business, $subscription, $invoice];
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new SubscriptionInvoiceException('SUBSCRIPTION_INVOICE_REASON_REQUIRED', 'A reason of 5 to 500 characters is required.', 422);
        }

        return $reason;
    }

    /** @param array<string, mixed> $facts */
    private function raiseAfterCommit(string $kind, SubscriptionInvoice $invoice, string $dedupeKey, CarbonImmutable $at, array $facts): void
    {
        $event = new SubscriptionLifecycleEvent($kind, (string) $invoice->business_id, (string) $invoice->subscription_id, (string) $invoice->id, $dedupeKey, $at, $facts);
        DB::afterCommit(static fn () => Event::dispatch($event));
    }
}
