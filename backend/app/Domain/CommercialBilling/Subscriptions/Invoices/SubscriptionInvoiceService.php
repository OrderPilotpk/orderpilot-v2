<?php

namespace App\Domain\CommercialBilling\Subscriptions\Invoices;

use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Plans\LimitCatalog;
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
            $issueKey = $this->issueKey($subscription->id, $expectedStart, $kind);
            if (SubscriptionInvoice::query()->where('issue_key', $issueKey)->exists()) {
                return null;                                                   // already issued (it may since have been paid or voided)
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
        if (PendingTransitionGuard::suppressesInvoicing((string) $subscription->business_id)) {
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
     * pending one first). If the voided invoice had stood in for a paid-but-reversed invoice (see the reversal rule), that original
     * invoice is reopened so the restaurant is never left with nothing to pay.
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
            if (SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->whereIn('status', [SubscriptionPayment::PENDING, SubscriptionPayment::VERIFIED])->exists()) {
                throw new SubscriptionInvoiceException('SUBSCRIPTION_INVOICE_HAS_LIVE_PAYMENT', 'A payment is pending or verified for this invoice. Reject or reverse it first.');
            }
            $invoice->status = SubscriptionInvoice::STATUS_VOID;
            $invoice->void_reason = $reason;
            $invoice->void_by = $actorId;
            $invoice->voided_at = CarbonImmutable::now('UTC');
            $invoice->save();
            $this->audit->record($invoice->business_id, 'subscription_invoice.voided', $invoice, 'superadmin', $actorId, $reason, $invoice->invoice_number, ['status' => 'open'], ['status' => 'void'], 'subscription-invoice-voided:'.$invoice->id);

            $standsInFor = SubscriptionInvoice::query()->where('replaced_by_invoice_id', $invoice->id)->where('status', SubscriptionInvoice::STATUS_PAID)->orderBy('issued_at')->first();
            if ($standsInFor !== null) {
                $this->reopen($standsInFor, $standsInFor->reversed_payment_id, CarbonImmutable::now('UTC'), 'The invoice that replaced it was voided.');
            }

            return $invoice->refresh();
        });
    }

    // ---- reversal seam (called by the payment stream) --------------------------------------------------------------------------

    /**
     * W3 calls this INSIDE its reversal transaction, after it marked the payment `reversed` and voided the period, while it holds the
     * lock chain business -> reference -> subscription -> invoice -> payment (this method takes no lock of its own on that path).
     *
     * Rule (docs/billing/SUBSCRIPTION_INVOICES.md): the paid invoice goes paid -> open ONLY if the subscription has no other open
     * invoice. Otherwise it stays `paid`, marked reversed and linked to the open invoice, which stands in for it: the next payment
     * creates its period from max(verification time, covered_until), so it covers the gap. A second invoice for the same expected
     * period can never be issued while the original is not void (the partial unique index refuses it), and a paid invoice can never
     * become void, so no "fresh invoice for the same period" exists to issue; the open invoice is the replacement. Idempotent.
     */
    public function reopenOrReplaceAfterReversal(SubscriptionPayment $payment, ?string $actorId = null, ?CarbonImmutable $at = null): InvoiceReversalOutcome
    {
        $at ??= CarbonImmutable::now('UTC');
        if ($payment->status !== SubscriptionPayment::REVERSED) {
            throw new InvalidArgumentException('reopenOrReplaceAfterReversal() must be called after the payment is marked reversed.');
        }
        $invoice = SubscriptionInvoice::query()->whereKey($payment->subscription_invoice_id)->lockForUpdate()->firstOrFail();
        if ($invoice->status !== SubscriptionInvoice::STATUS_PAID) {
            return new InvoiceReversalOutcome(InvoiceReversalOutcome::NOOP, $invoice);   // already open (a repeat call) or void
        }
        if (SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->where('id', '<>', $payment->id)->where('status', SubscriptionPayment::VERIFIED)->exists()) {
            return new InvoiceReversalOutcome(InvoiceReversalOutcome::NOOP, $invoice);   // another verified payment still backs it
        }

        $other = SubscriptionInvoice::query()->where('subscription_id', $invoice->subscription_id)->where('status', SubscriptionInvoice::STATUS_OPEN)->where('id', '<>', $invoice->id)->first();
        if ($other === null) {
            $this->reopen($invoice, (string) $payment->id, $at, $payment->reverse_reason, $actorId);

            return new InvoiceReversalOutcome(InvoiceReversalOutcome::REOPENED, $invoice->refresh());
        }

        $invoice->reversed_at = $at;
        $invoice->reversed_payment_id = $payment->id;
        $invoice->replaced_by_invoice_id = $other->id;
        $invoice->save();                                                      // status stays paid; only the marker columns change
        $this->audit->record($invoice->business_id, 'subscription_invoice.reversed_replaced', $invoice, $actorId === null ? 'system' : 'superadmin', $actorId, $payment->reverse_reason, $invoice->invoice_number, ['status' => 'paid'], [
            'status' => 'paid', 'reversed_payment_id' => (string) $payment->id, 'replaced_by_invoice_id' => (string) $other->id, 'replaced_by_number' => $other->invoice_number,
        ], 'subscription-invoice-reversal:'.$invoice->id.':'.$payment->id);

        return new InvoiceReversalOutcome(InvoiceReversalOutcome::KEPT_PAID_REPLACED, $invoice->refresh(), $other);
    }

    /** paid -> open. The caller holds the locks and has checked that no other open invoice exists. */
    private function reopen(SubscriptionInvoice $invoice, ?string $paymentId, CarbonImmutable $at, ?string $reason, ?string $actorId = null): void
    {
        if (SubscriptionInvoice::query()->where('subscription_id', $invoice->subscription_id)->where('status', SubscriptionInvoice::STATUS_OPEN)->where('id', '<>', $invoice->id)->exists()) {
            return;                                                            // never violate the one-open-invoice rule (the DB would refuse it anyway)
        }
        $invoice->status = SubscriptionInvoice::STATUS_OPEN;
        $invoice->paid_at = null;
        $invoice->reversed_at ??= $at;
        $invoice->reversed_payment_id ??= $paymentId;
        $invoice->save();
        $this->audit->record($invoice->business_id, 'subscription_invoice.reopened_after_reversal', $invoice, $actorId === null ? 'system' : 'superadmin', $actorId, $reason, $invoice->invoice_number, ['status' => 'paid'], [
            'status' => 'open', 'reversed_payment_id' => $paymentId,
        ], 'subscription-invoice-reopened:'.$invoice->id.':'.($paymentId ?? 'none'));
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
