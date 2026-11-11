<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPaymentAllocation;
use App\Models\SubscriptionPlanVersion;
use App\Models\SubscriptionPlanChange;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class SubscriptionInvoiceService
{
    public const POLICY_V1_PRORATED_SIGNUP_ANCHOR = BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR;
    public const POLICY_V2_FULL_MONTH_TRIAL_ANCHOR = BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR;

    public function __construct(
        private readonly CommercialReceivingAccountService $receivingAccounts,
        private readonly SubscriptionAuditService $audit,
        private readonly CalendarBillingAnchor $anchor,
        private readonly BillingContractResolver $contracts
    ) {}

    public function issueInitial(
        BusinessSubscription $subscription,
        CarbonInterface $issuedAt,
        ?string $actorId = null,
        ?string $policyVersion = null,
        ?string $supersedesInvoiceId = null,
        ?string $supersessionReason = null
    ): SubscriptionInvoice {
        $periodStart = CarbonImmutable::instance($subscription->current_period_start);
        $periodEnd = CarbonImmutable::instance($subscription->current_period_end);
        $existing = SubscriptionInvoice::query()
            ->where('subscription_id', $subscription->id)
            ->where('period_start', $periodStart)
            ->where('period_end', $periodEnd)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $coverageStart = $subscription->trial_started_at !== null
            ? CarbonImmutable::instance($subscription->trial_started_at)
            : $periodStart;

        // A first invoice cannot bridge a gap or PPO cutover from trial/period start into its paid period.
        $this->assertMonthlyCoverage($subscription->business_id, $coverageStart, $periodEnd);

        $policy = $policyVersion ?: (string) config('subscription_billing.policy_version', self::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $isNoTrial = ($subscription->trial_ends_at === null);
        $prorateInitial = (! $isNoTrial && $policy === self::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $dueAt = $subscription->trial_ends_at !== null
            ? CarbonImmutable::instance($subscription->trial_ends_at)
            : CarbonImmutable::instance($issuedAt);

        return $this->issue(
            $subscription,
            $periodStart,
            $periodEnd,
            CarbonImmutable::instance($issuedAt),
            $dueAt,
            $actorId,
            prorateInitial: $prorateInitial,
            policyVersion: $policy,
            supersedesInvoiceId: $supersedesInvoiceId,
            supersessionReason: $supersessionReason,
        );
    }

    /** Caller holds the business and subscription locks and has revalidated preview state. */
    public function supersedeInitialForTrialExtension(
        BusinessSubscription $subscription,
        SubscriptionInvoice $original,
        CarbonInterface $issuedAt,
        string $actorId,
        string $reason,
        string $idempotencyKey,
        string $policyVersion,
    ): SubscriptionInvoice {
        $invoice = SubscriptionInvoice::query()->where('business_id', $subscription->business_id)->lockForUpdate()->findOrFail($original->id);
        if ($invoice->subscription_id !== $subscription->id || $invoice->invoice_status !== 'finalized') {
            throw new LogicException('TRIAL_EXTENSION_INVOICE_STALE: The initial invoice is no longer the finalized invoice for this trial.');
        }
        if ((int) $invoice->settled_minor !== 0 || (int) $invoice->outstanding_minor !== (int) $invoice->final_payable_minor || $invoice->collection_status !== 'unpaid') {
            throw new LogicException('TRIAL_EXTENSION_INVOICE_SETTLED: Only a fully unpaid initial invoice can be superseded.');
        }
        if (SubscriptionPaymentAllocation::query()->where('subscription_invoice_id', $invoice->id)->exists()) {
            throw new LogicException('TRIAL_EXTENSION_INVOICE_ALLOCATED: An invoice with any payment allocation cannot be superseded.');
        }

        $oldValues = [
            'invoice_id' => $invoice->id,
            'invoice_status' => $invoice->invoice_status,
            'collection_status' => $invoice->collection_status,
            'outstanding_minor' => (int) $invoice->outstanding_minor,
            'amount_minor' => (int) $invoice->amount_minor,
            'final_payable_minor' => (int) $invoice->final_payable_minor,
            'due_at' => $invoice->due_at?->toIso8601String(),
            'period_start' => $invoice->period_start?->toIso8601String(),
            'period_end' => $invoice->period_end?->toIso8601String(),
        ];
        $invoice->update(['invoice_status' => 'superseded', 'outstanding_minor' => 0, 'collection_status' => 'superseded']);
        $this->audit->record($subscription->business_id, $subscription->id, 'subscription_invoice_superseded', $actorId, $oldValues, [
            'invoice_id' => $invoice->id,
            'invoice_status' => 'superseded',
            'collection_status' => 'superseded',
            'outstanding_minor' => 0,
        ], ['reason' => $reason, 'operation' => 'trial_extension', 'idempotency_key' => $idempotencyKey]);

        $replacement = $this->issueInitial($subscription->fresh(), $issuedAt, $actorId, $policyVersion, $invoice->id, $reason);
        $this->audit->record($subscription->business_id, $subscription->id, 'subscription_trial_invoice_replaced', $actorId, $oldValues, [
            'original_invoice_id' => $invoice->id,
            'replacement_invoice_id' => $replacement->id,
            'replacement_amount_minor' => (int) $replacement->final_payable_minor,
            'replacement_due_at' => $replacement->due_at?->toIso8601String(),
            'replacement_period_start' => $replacement->period_start?->toIso8601String(),
            'replacement_period_end' => $replacement->period_end?->toIso8601String(),
        ], ['reason' => $reason, 'idempotency_key' => $idempotencyKey, 'policy_version' => $policyVersion]);

        return $replacement;
    }

    /** @return array{amount_minor:int,plan_version_id:string,plan_price_minor:int,currency:string,policy_version:string,proration:array<string,mixed>} */
    public function previewInitialTerms(BusinessSubscription $subscription, CarbonInterface $periodStart, CarbonInterface $periodEnd, string $policyVersion): array
    {
        $version = $subscription->planVersion()->firstOrFail();
        $business = $subscription->business()->firstOrFail();
        [$amount, $proration] = $this->calculateInitialTerms(
            $version,
            CarbonImmutable::instance($periodStart),
            CarbonImmutable::instance($periodEnd),
            (int) $subscription->billing_anchor_day,
            $business->timezone ?: 'UTC',
            $policyVersion === self::POLICY_V1_PRORATED_SIGNUP_ANCHOR,
        );

        return ['amount_minor' => $amount, 'plan_version_id' => $version->id, 'plan_price_minor' => (int) $version->price_minor, 'currency' => $version->currency, 'policy_version' => $policyVersion, 'proration' => $proration];
    }

    public function issueRenewal(
        BusinessSubscription $subscription,
        CarbonInterface $issuedAt,
        CarbonInterface $periodEnd,
        ?string $actorId = null
    ): SubscriptionInvoice {
        return DB::transaction(function () use ($subscription, $issuedAt, $periodEnd, $actorId): SubscriptionInvoice {
            BusinessSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            return $this->issueRenewalLocked($subscription, $issuedAt, $periodEnd, $actorId);
        }, 3);
    }

    private function issueRenewalLocked(BusinessSubscription $subscription, CarbonInterface $issuedAt, CarbonInterface $periodEnd, ?string $actorId): SubscriptionInvoice
    {
        $issuedAt = CarbonImmutable::instance($issuedAt);
        $fresh = BusinessSubscription::query()->findOrFail($subscription->id);
        $dueAt = CarbonImmutable::instance($fresh->current_period_end);
        if ($issuedAt->lessThan($dueAt->subDays(5))) {
            throw new LogicException('SUBSCRIPTION_INVOICE_TOO_EARLY: Renewal invoices may be issued only in the five-day advance window.');
        }
        if (! in_array($fresh->status, ['trialing', 'active', 'grace_period', 'suspended'], true)) {
            throw new LogicException('SUBSCRIPTION_INVOICE_STATE_INVALID: Renewal requires a billable current subscription state.');
        }
        if ($fresh->cancel_at_period_end) {
            throw new LogicException('SUBSCRIPTION_INVOICE_CANCELLING: Renewal cannot be issued for a subscription scheduled to end at this boundary.');
        }
        if ($fresh->invoices()->where('due_at', '<=', $dueAt)->where('outstanding_minor', '>', 0)->exists()) {
            throw new LogicException('SUBSCRIPTION_RENEWAL_OUTSTANDING: A renewal cannot be issued while a required prior invoice remains outstanding.');
        }
        $business = $fresh->business()->firstOrFail();
        $expectedEnd = $this->anchor->nextBoundary($dueAt, (int) $fresh->billing_anchor_day, $business->timezone ?: 'UTC');
        $periodEnd = CarbonImmutable::instance($periodEnd);
        if ($periodEnd->notEqualTo($expectedEnd) || $periodEnd->lessThanOrEqualTo($dueAt)) {
            throw new LogicException('SUBSCRIPTION_INVOICE_PERIOD_INVALID: Renewal period must be the next canonical anchored calendar period.');
        }
        $this->assertMonthlyCoverage($fresh->business_id, $dueAt, $periodEnd);

        $policyVersion = $this->resolvePolicyVersion($fresh);
        $change = SubscriptionPlanChange::query()->where('subscription_id', $fresh->id)->where('pending_guard', 'pending')->lockForUpdate()->first();
        if ($change && ! $change->effective_at->equalTo($dueAt)) throw new LogicException('PLAN_CHANGE_RECONCILIATION_REQUIRED: The scheduled boundary no longer matches the renewal boundary.');
        $targetVersion = $change ? SubscriptionPlanVersion::query()->findOrFail($change->to_version_id) : null;
        return $this->issue($fresh, $dueAt, $periodEnd, $issuedAt, $dueAt, $actorId, prorateInitial: false, policyVersion: $policyVersion, versionOverride: $targetVersion);
    }

    public function supersedeForLateReanchor(
        SubscriptionInvoice $original,
        CarbonImmutable $newPeriodStart,
        CarbonImmutable $newPeriodEnd,
        string $actorId,
        CarbonImmutable $verifiedAt,
        string $policyVersion = self::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR
    ): SubscriptionInvoice {
        $originalId = $original->id;
        $subscription = BusinessSubscription::query()->lockForUpdate()->findOrFail($original->subscription_id);
        if (SubscriptionPlanChange::query()->where('subscription_id', $subscription->id)->where('pending_guard', 'pending')->exists()) {
            throw new LogicException('PLAN_CHANGE_RECONCILIATION_REQUIRED: Late payment reanchor conflicts with a scheduled plan change.');
        }
        $freshOriginal = SubscriptionInvoice::query()->lockForUpdate()->findOrFail($originalId);

        if ($freshOriginal->invoice_status !== 'finalized') {
            throw new LogicException('SUBSCRIPTION_INVOICE_STATE_INVALID: Only finalized invoices can be superseded.');
        }

        if ((int) $freshOriginal->settled_minor !== 0) {
            throw new LogicException('SUBSCRIPTION_INVOICE_SETTLED_CANNOT_SUPERSEDE: Invoices with settled funds cannot be superseded.');
        }

        $this->assertMonthlyCoverage($subscription->business_id, $newPeriodStart, $newPeriodEnd);

        $version = $subscription->planVersion()->firstOrFail();
        $business = $subscription->business()->firstOrFail();
        $timezone = $business->timezone ?: 'UTC';
        $newAnchorDay = $newPeriodStart->setTimezone($timezone)->day;

        // 1. Supersede original invoice (zero out outstanding receivables)
        $oldPayable = (int) $freshOriginal->final_payable_minor;
        $freshOriginal->update([
            'invoice_status' => 'superseded',
            'outstanding_minor' => 0,
            'collection_status' => 'superseded',
        ]);

        $this->audit->record($subscription->business_id, $subscription->id, 'subscription_invoice_superseded', $actorId, [
            'invoice_status' => 'finalized',
            'outstanding_minor' => $oldPayable,
        ], [
            'invoice_id' => $freshOriginal->id,
            'invoice_status' => 'superseded',
            'outstanding_minor' => 0,
            'reason' => 'late_payment_reanchor',
        ]);

        // 2. Update subscription dates and anchor
        $oldStart = $subscription->current_period_start ? CarbonImmutable::instance($subscription->current_period_start)->toIso8601String() : null;
        $oldEnd = $subscription->current_period_end ? CarbonImmutable::instance($subscription->current_period_end)->toIso8601String() : null;
        $oldAnchor = $subscription->billing_anchor_day;

        $subscription->update([
            'current_period_start' => $newPeriodStart,
            'current_period_end' => $newPeriodEnd,
            'billing_anchor_day' => $newAnchorDay,
            'grace_ends_at' => null,
        ]);

        $this->audit->record($subscription->business_id, $subscription->id, 'subscription_reanchored_late_payment', $actorId, [
            'current_period_start' => $oldStart,
            'current_period_end' => $oldEnd,
            'billing_anchor_day' => $oldAnchor,
        ], [
            'current_period_start' => $newPeriodStart->toIso8601String(),
            'current_period_end' => $newPeriodEnd->toIso8601String(),
            'billing_anchor_day' => $newAnchorDay,
            'original_invoice_id' => $freshOriginal->id,
        ]);

        // 3. Issue replacement invoice
        $amount = $version->price_minor;
        $proration = [
            'policy' => 'full_calendar_month',
            'full_cycle_start' => $newPeriodStart->toIso8601String(),
            'full_cycle_end' => $newPeriodEnd->toIso8601String(),
            'entitled_seconds' => $newPeriodStart->diffInSeconds($newPeriodEnd),
            'full_cycle_seconds' => $newPeriodStart->diffInSeconds($newPeriodEnd),
        ];

        $replacement = SubscriptionInvoice::create([
            'business_id' => $subscription->business_id,
            'subscription_id' => $subscription->id,
            'invoice_number' => 'SUB-'.Str::upper(Str::random(20)),
            'plan_version_id' => $version->id,
            'period_start' => $newPeriodStart,
            'period_end' => $newPeriodEnd,
            'amount_minor' => $amount,
            'adjustments_minor' => 0,
            'final_payable_minor' => $amount,
            'settled_minor' => 0,
            'outstanding_minor' => $amount,
            'currency' => $version->currency,
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'issued_at' => $verifiedAt,
            'due_at' => $verifiedAt,
            'finalized_at' => $verifiedAt,
            'plan_snapshot' => [
                'plan_id' => $version->plan_id,
                'version' => $version->version,
                'price_minor' => $version->price_minor,
                'currency' => $version->currency,
                'staff_limit' => $version->staff_limit,
                'features' => $version->features_snapshot,
                'policy_version' => $policyVersion,
                'proration' => $proration,
                'supersedes_invoice_id' => $freshOriginal->id,
            ],
            'receiving_accounts_snapshot' => $this->receivingAccounts->getActiveSnapshot(),
        ]);

        $this->audit->record($subscription->business_id, $subscription->id, 'subscription_invoice_issued', $actorId, null, [
            'invoice_id' => $replacement->id,
            'period_start' => $newPeriodStart->toIso8601String(),
            'period_end' => $newPeriodEnd->toIso8601String(),
            'amount_minor' => $amount,
            'policy_version' => $policyVersion,
            'supersedes_invoice_id' => $freshOriginal->id,
        ]);

        return $replacement;
    }

    public function resolvePolicyVersion(BusinessSubscription $subscription): string
    {
        $initialInvoice = $subscription->invoices()->oldest('period_start')->first();
        if ($initialInvoice === null) {
            return (string) config('subscription_billing.policy_version', self::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        }

        $snapshot = $initialInvoice->plan_snapshot;
        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true) ?? [];
        }

        $policyVersion = $snapshot['policy_version'] ?? null;
        if (is_string($policyVersion) && $policyVersion !== '') {
            if (! in_array($policyVersion, [self::POLICY_V1_PRORATED_SIGNUP_ANCHOR, self::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR], true)) {
                throw new LogicException("SUBSCRIPTION_BILLING_POLICY_UNKNOWN: Unrecognized historical billing policy [{$policyVersion}].");
            }

            return $policyVersion;
        }

        $prorationPolicy = $snapshot['proration']['policy'] ?? null;
        if ($prorationPolicy === 'anchored_cycle_seconds_half_up') {
            return self::POLICY_V1_PRORATED_SIGNUP_ANCHOR;
        }

        if ($prorationPolicy === 'full_calendar_month') {
            return self::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR;
        }

        throw new LogicException("SUBSCRIPTION_BILLING_POLICY_AMBIGUOUS: Unable to determine historical billing policy for subscription {$subscription->id}.");
    }

    private function issue(
        BusinessSubscription $subscription,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        CarbonImmutable $issuedAt,
        CarbonImmutable $dueAt,
        ?string $actorId,
        bool $prorateInitial = false,
        string $policyVersion = self::POLICY_V1_PRORATED_SIGNUP_ANCHOR,
        ?string $supersedesInvoiceId = null,
        ?string $supersessionReason = null,
        ?SubscriptionPlanVersion $versionOverride = null
    ): SubscriptionInvoice {
        try {
            return DB::transaction(function () use ($subscription, $periodStart, $periodEnd, $issuedAt, $dueAt, $actorId, $prorateInitial, $policyVersion, $supersedesInvoiceId, $supersessionReason, $versionOverride): SubscriptionInvoice {
                $sub = BusinessSubscription::query()->lockForUpdate()->findOrFail($subscription->id);
                $existing = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('period_start', $periodStart)->first();
                if ($existing && $existing->period_end->notEqualTo($periodEnd)) {
                    throw new LogicException('SUBSCRIPTION_INVOICE_PERIOD_CONFLICT: A different invoice already exists for this subscription period start.');
                }
                if ($existing) {
                    return $existing;
                }
                $version = $versionOverride ?? $sub->planVersion()->firstOrFail();
                [$amount, $proration] = $this->calculateInitialTerms($version, $periodStart, $periodEnd, (int) $sub->billing_anchor_day, $sub->business()->value('timezone') ?: 'UTC', $prorateInitial);
                $planSnapshot = [
                    'plan_id' => $version->plan_id,
                    'version' => $version->version,
                    'price_minor' => $version->price_minor,
                    'currency' => $version->currency,
                    'staff_limit' => $version->staff_limit,
                    'features' => $version->features_snapshot,
                    'policy_version' => $policyVersion,
                    'proration' => $proration,
                ];
                if ($supersedesInvoiceId !== null) $planSnapshot['supersedes_invoice_id'] = $supersedesInvoiceId;
                if ($supersessionReason !== null) $planSnapshot['supersession_reason'] = $supersessionReason;
                $invoice = SubscriptionInvoice::create([
                    'business_id' => $sub->business_id,
                    'subscription_id' => $sub->id,
                    'invoice_number' => 'SUB-'.Str::upper(Str::random(20)),
                    'plan_version_id' => $version->id,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'amount_minor' => $amount,
                    'adjustments_minor' => 0,
                    'final_payable_minor' => $amount,
                    'settled_minor' => 0,
                    'outstanding_minor' => $amount,
                    'currency' => $version->currency,
                    'invoice_status' => 'finalized',
                    'collection_status' => 'unpaid',
                    'issued_at' => $issuedAt,
                    'due_at' => $dueAt,
                    'finalized_at' => $issuedAt,
                    'plan_snapshot' => $planSnapshot,
                    'receiving_accounts_snapshot' => $this->receivingAccounts->getActiveSnapshot(),
                ]);
                $this->audit->record($sub->business_id, $sub->id, 'subscription_invoice_issued', $actorId, null, [
                    'invoice_id' => $invoice->id,
                    'period_start' => $periodStart->toIso8601String(),
                    'period_end' => $periodEnd->toIso8601String(),
                    'amount_minor' => $amount,
                    'policy_version' => $policyVersion,
                ] + ($supersedesInvoiceId !== null ? ['supersedes_invoice_id' => $supersedesInvoiceId] : []));

                event(new \App\Domain\Billing\Events\MonthlyInvoiceIssuedEvent($invoice, $issuedAt, $actorId));

                return $invoice;
            });
        } catch (QueryException $exception) {
            // The period unique key is the final concurrency boundary. A competing issuer is an idempotent retry.
            $existing = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('period_start', $periodStart)->where('period_end', $periodEnd)->first();
            if ($existing !== null) {
                return $existing;
            }
            throw $exception;
        }
    }

    public function assertMonthlyCoverageForTrialExtension(string $businessId, CarbonInterface $start, CarbonInterface $end): void
    {
        $this->assertMonthlyCoverage($businessId, CarbonImmutable::instance($start), CarbonImmutable::instance($end));
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function calculateInitialTerms(SubscriptionPlanVersion $version, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, int $anchorDay, string $timezone, bool $prorateInitial): array
    {
        if ($prorateInitial) {
            $fullStart = $this->anchor->previousBoundary($periodEnd, $anchorDay, $timezone, false);
            $fullSeconds = $fullStart->diffInSeconds($periodEnd);
            $entitledSeconds = $periodStart->diffInSeconds($periodEnd);
            if ($fullSeconds <= 0 || $entitledSeconds <= 0 || $entitledSeconds > $fullSeconds) {
                throw new LogicException('SUBSCRIPTION_INITIAL_PERIOD_INVALID: Initial invoice period is not a valid anchored partial cycle.');
            }
            $amount = intdiv(($version->price_minor * $entitledSeconds) + intdiv($fullSeconds, 2), $fullSeconds);
            $proration = [
                'policy' => 'anchored_cycle_seconds_half_up',
                'full_cycle_start' => $fullStart->toIso8601String(),
                'full_cycle_end' => $periodEnd->toIso8601String(),
                'entitled_seconds' => $entitledSeconds,
                'full_cycle_seconds' => $fullSeconds,
            ];
        } else {
            $amount = (int) $version->price_minor;
            $proration = [
                'policy' => 'full_calendar_month',
                'full_cycle_start' => $periodStart->toIso8601String(),
                'full_cycle_end' => $periodEnd->toIso8601String(),
                'entitled_seconds' => $periodStart->diffInSeconds($periodEnd),
                'full_cycle_seconds' => $periodStart->diffInSeconds($periodEnd),
            ];
        }
        return [(int) $amount, $proration];
    }

    private function assertMonthlyCoverage(string $businessId, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $cursor = $start;
        while ($cursor->lessThan($end)) {
            $contract = $this->contracts->resolveForBusinessAt($businessId, $cursor);
            if ($contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                throw new LogicException('SUBSCRIPTION_INVOICE_MONTHLY_CONTRACT_REQUIRED: Invoice period must be covered by a monthly contract.');
            }
            if ($contract->effective_until === null || $contract->effective_until->greaterThanOrEqualTo($end)) {
                return;
            }
            $cursor = CarbonImmutable::instance($contract->effective_until);
        }
    }
}
