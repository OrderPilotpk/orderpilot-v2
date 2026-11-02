<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionPaymentAllocation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class TrialExtensionService
{
    public function __construct(
        private readonly BillingContractResolver $contracts,
        private readonly SubscriptionBillingReadService $billingRead,
        private readonly BusinessServiceAccessPolicy $accessPolicy,
        private readonly CalendarBillingAnchor $anchor,
        private readonly SubscriptionInvoiceService $invoiceService,
        private readonly SubscriptionAuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function preview(Business $business, string $newExpiryDate): array
    {
        $now = CarbonImmutable::now();
        $subscription = $this->currentSubscription($business);
        $contract = $this->contracts->resolveForBusinessAt($business->id, $now);
        $timezone = $business->timezone ?: 'UTC';
        $reason = null;
        $proposedExpiry = null;
        try {
            $localNow = $now->setTimezone($timezone);
            $proposedExpiry = CarbonImmutable::createFromFormat('!Y-m-d', $newExpiryDate, $timezone)->endOfDay();
            if (! $proposedExpiry || $proposedExpiry->format('Y-m-d') !== $newExpiryDate) {
                $reason = 'Enter a valid date in the business local timezone.';
            } elseif ($proposedExpiry->lessThanOrEqualTo($localNow)) {
                $reason = 'The new trial expiry must be in the future in the business local timezone.';
            }
        } catch (\Throwable) {
            $reason = 'The business timezone or requested expiry date is invalid.';
        }

        if ($reason === null && $contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            $reason = 'Trial extensions are available only for businesses on Monthly Subscription.';
        } elseif ($reason === null && (! $subscription || $subscription->status !== 'trialing' || ! $subscription->trial_ends_at)) {
            $reason = 'This business does not have a current Monthly trial that can be extended.';
        } elseif ($reason === null && CarbonImmutable::instance($subscription->trial_ends_at)->lessThanOrEqualTo($now)) {
            $reason = 'This trial has already expired and cannot be extended.';
        } elseif ($reason === null && $proposedExpiry && CarbonImmutable::instance($subscription->trial_ends_at)->setTimezone($timezone)->greaterThanOrEqualTo($proposedExpiry)) {
            $reason = 'The new expiry must be later than the current trial expiry.';
        }

        $invoices = $subscription
            ? SubscriptionInvoice::query()->where('business_id', $business->id)->where('subscription_id', $subscription->id)->orderBy('due_at')->get()
            : collect();
        $payments = SubscriptionPayment::query()->where('business_id', $business->id)
            ->whereIn('status', [SubscriptionPayment::STATUS_PENDING, SubscriptionPayment::STATUS_VERIFIED])
            ->orderBy('id')->get();
        $coverageInvoices = collect();
        $coverageAllocations = collect();
        if ($subscription?->trial_ends_at && $proposedExpiry) {
            $coverageInvoices = SubscriptionInvoice::query()->where('business_id', $business->id)
                ->where('period_start', '<', $proposedExpiry->utc())
                ->where('period_end', '>', $subscription->trial_ends_at)
                ->orderBy('period_start')->get();
            $coverageAllocations = SubscriptionPaymentAllocation::query()->whereIn('subscription_invoice_id', $coverageInvoices->pluck('id'))->orderBy('id')->get();
        }
        $status = $this->billingRead->resolveBillingStatus($business, $now);
        $access = $this->accessPolicy->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER, $now);
        $policy = null;
        $nextPeriod = null;
        $nextAnchorDay = $subscription?->billing_anchor_day;
        $oldTerms = null;
        $replacementTerms = null;
        $currentInvoice = null;
        $currentInvoiceReplaceable = false;
        if ($subscription && $proposedExpiry && $contract?->billing_model === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            try {
                $policy = $this->resolvePolicyVersion($subscription);
                $anchorDay = $policy === BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR
                    ? $proposedExpiry->day
                    : (int) $subscription->billing_anchor_day;
                $nextAnchorDay = $anchorDay;
                $nextPeriod = $this->anchor->nextBoundary($proposedExpiry->utc(), $anchorDay, $timezone, $policy === BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR);
                $newSubscription = clone $subscription;
                $newSubscription->billing_anchor_day = $anchorDay;
                $replacementTerms = $this->invoiceService->previewInitialTerms($newSubscription, $proposedExpiry->utc(), $nextPeriod, $policy);
                if ($subscription->current_period_start && $subscription->current_period_end) {
                    $oldTerms = $this->invoiceService->previewInitialTerms($subscription, CarbonImmutable::instance($subscription->current_period_start), CarbonImmutable::instance($subscription->current_period_end), $policy);
                }
                $this->invoiceService->assertMonthlyCoverageForTrialExtension($business->id, CarbonImmutable::instance($subscription->trial_started_at), $nextPeriod);
            } catch (\Throwable) {
                $reason ??= 'The pinned billing policy or monthly contract coverage cannot be verified safely.';
            }
        }

        $finalized = $invoices->where('invoice_status', 'finalized')->values();
        if ($finalized->count() > 1) {
            $reason ??= 'More than one finalized invoice exists for this subscription. Reconcile later billing periods before extending the trial.';
        } elseif ($finalized->count() === 1 && $subscription) {
            $candidate = $finalized->first();
            $matchesCurrentBoundary = $subscription->current_period_start && $subscription->current_period_end
                && CarbonImmutable::instance($candidate->period_start)->equalTo($subscription->current_period_start)
                && CarbonImmutable::instance($candidate->period_end)->equalTo($subscription->current_period_end)
                && $candidate->due_at && CarbonImmutable::instance($candidate->due_at)->equalTo($subscription->trial_ends_at)
                && $candidate->plan_version_id === $subscription->plan_version_id;
            if (! $matchesCurrentBoundary) {
                $reason ??= 'The finalized invoice does not match the current trial boundary and pinned plan version.';
            } else {
                $currentInvoice = $candidate;
                $allocationTotal = (int) SubscriptionPaymentAllocation::query()->where('subscription_invoice_id', $candidate->id)->sum('amount_minor');
                $unpaidConsistently = (int) $candidate->settled_minor === 0
                    && (int) $candidate->outstanding_minor === (int) $candidate->final_payable_minor
                    && $candidate->collection_status === 'unpaid'
                    && $allocationTotal === 0;
                $currentInvoiceReplaceable = $unpaidConsistently;
                if (! $unpaidConsistently) {
                    $reason ??= 'The initial invoice has a settlement, allocation, or balance mismatch and cannot be safely replaced.';
                }
                if ($oldTerms && ((int) $candidate->amount_minor !== $oldTerms['amount_minor']
                    || (int) $candidate->final_payable_minor !== $oldTerms['amount_minor']
                    || (int) $candidate->adjustments_minor !== 0
                    || $candidate->currency !== $oldTerms['currency']
                    || ($candidate->plan_snapshot['version'] ?? null) !== $subscription->planVersion?->version
                    || (int) ($candidate->plan_snapshot['price_minor'] ?? -1) !== $oldTerms['plan_price_minor'])) {
                    $reason ??= 'The original invoice does not reconcile with the pinned plan version and historical billing policy.';
                }
            }
        } elseif ($invoices->isNotEmpty()) {
            $reason ??= 'No authoritative finalized initial invoice was found for the existing invoice history.';
        }

        if ($payments->isNotEmpty()) {
            $reason ??= 'A payment claim is pending verification or verified. Resolve the existing claim before changing the trial.';
        }
        if ($coverageInvoices->contains(fn (SubscriptionInvoice $invoice) => $invoice->id !== $currentInvoice?->id && (int) $invoice->settled_minor > 0)
            || $coverageAllocations->isNotEmpty()) {
            $reason ??= 'The requested dates overlap service coverage with settled funds or immutable payment allocations.';
        }
        if ($coverageInvoices->contains(fn (SubscriptionInvoice $invoice) => $invoice->id !== $currentInvoice?->id && $invoice->invoice_status === 'finalized')) {
            $reason ??= 'Another finalized invoice conflicts with the proposed trial period. Reconcile that invoice before extending.';
        }

        $allocations = SubscriptionPaymentAllocation::query()->whereIn('subscription_invoice_id', $invoices->pluck('id'))->orderBy('id')->get();
        $snapshot = $this->stateSnapshot($business, $subscription, $contract, $invoices, $payments, $allocations);
        $policyExplanation = match ($policy) {
            BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR => 'V1 keeps the signup billing anchor and prorates the pinned monthly price by eligible seconds in the anchored calendar cycle.',
            BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR => 'V2 uses the trial expiry day as the monthly anchor and charges the pinned full monthly price for a full calendar period.',
            default => null,
        };
        $conflictingInvoice = $currentInvoice ? $coverageInvoices->first(fn (SubscriptionInvoice $invoice) => $invoice->id !== $currentInvoice->id && $invoice->invoice_status === 'finalized') : $coverageInvoices->first(fn (SubscriptionInvoice $invoice) => $invoice->invoice_status === 'finalized');

        return [
            'business_id' => $business->id,
            'subscription_id' => $subscription?->id,
            'current_trial_started_at' => $subscription?->trial_started_at?->toIso8601String(),
            'current_trial_ends_at' => $subscription?->trial_ends_at?->toIso8601String(),
            'proposed_trial_ends_at' => $proposedExpiry?->utc()->toIso8601String(),
            'proposed_trial_ends_on' => $newExpiryDate,
            'business_timezone' => $timezone,
            'billing_model' => $contract?->billing_model ?? 'unclassified',
            'billing_status' => ['state' => $status->state, 'label' => $status->stateLabel],
            'access_status' => ['allowed' => $access['allowed'], 'reason' => $access['reason_code']],
            'access_impact' => [
                'trial_eligible_through' => $proposedExpiry?->utc()->toIso8601String(),
                'business_is_active' => (bool) $business->is_active,
                'business_status_will_change' => false,
                'explanation' => $business->is_active
                    ? 'Confirmation extends the trial eligibility window; existing security, financial, and billing access rules still apply.'
                    : 'The trial date may be extended, but this business remains suspended. Trial extension does not restore business access.',
            ],
            'amount_due_now_minor' => $status->dueTodayMinor,
            'upcoming_amount_minor' => $status->upcomingMinor,
            'currency' => $status->currency,
            'invoice_impact' => [
                'current_invoice' => $currentInvoice ? [
                    'id' => $currentInvoice->id,
                    'invoice_number' => $currentInvoice->invoice_number,
                    'invoice_status' => $currentInvoice->invoice_status,
                    'amount_minor' => (int) $currentInvoice->final_payable_minor,
                    'currency' => $currentInvoice->currency,
                    'due_at' => $currentInvoice->due_at?->toIso8601String(),
                    'period_start' => $currentInvoice->period_start?->toIso8601String(),
                    'period_end' => $currentInvoice->period_end?->toIso8601String(),
                    'settled_minor' => (int) $currentInvoice->settled_minor,
                    'outstanding_minor' => (int) $currentInvoice->outstanding_minor,
                ] : null,
                'replacement_invoice' => $replacementTerms ? [
                    'amount_minor' => $replacementTerms['amount_minor'],
                    'currency' => $replacementTerms['currency'],
                    'due_at' => $proposedExpiry?->utc()->toIso8601String(),
                    'period_start' => $proposedExpiry?->utc()->toIso8601String(),
                    'period_end' => $nextPeriod?->toIso8601String(),
                    'plan_version_id' => $replacementTerms['plan_version_id'],
                    'policy_version' => $policy,
                    'policy_explanation' => $policyExplanation,
                    'proration' => $replacementTerms['proration'],
                ] : null,
                'conflicting_invoice' => $conflictingInvoice ? ['id' => $conflictingInvoice->id, 'invoice_number' => $conflictingInvoice->invoice_number, 'due_at' => $conflictingInvoice->due_at?->toIso8601String()] : null,
                'overlaps_existing_paid_coverage' => $coverageInvoices->contains(fn (SubscriptionInvoice $invoice) => (int) $invoice->settled_minor > 0) || $coverageAllocations->isNotEmpty(),
                'invoices_will_be_modified' => $reason === null && $currentInvoice !== null,
                'impact' => $currentInvoice
                    ? ($reason === null && $currentInvoiceReplaceable
                        ? 'On confirmation, the unpaid invoice snapshot stays in history as superseded and one replacement invoice becomes collectible.'
                        : 'The existing invoice and its collectible balance remain unchanged while this preview is blocked.')
                    : ($reason === null
                        ? 'No current invoice exists; confirmation will issue the first invoice for the revised paid period.'
                        : 'No current invoice will be issued while this preview is blocked.'),
            ],
            'proposed_paid_period_start' => $proposedExpiry?->utc()->toIso8601String(),
            'proposed_paid_period_end' => $nextPeriod?->toIso8601String(),
            'proposed_billing_anchor_day' => $nextAnchorDay,
            'financially_safe' => $reason === null,
            'blocking_reason' => $reason,
            'state_version' => hash('sha256', json_encode($snapshot + ['coverage_invoices' => $coverageInvoices->map(fn (SubscriptionInvoice $invoice) => $invoice->only(['id', 'subscription_id', 'period_start', 'period_end', 'settled_minor', 'outstanding_minor', 'final_payable_minor', 'invoice_status', 'collection_status', 'updated_at']))->values()->all()], JSON_THROW_ON_ERROR)),
        ];
    }

    /** @return array<string, mixed> */
    public function confirm(Business $business, string $newExpiryDate, string $reason, string $idempotencyKey, string $stateVersion, string $actorId): array
    {
        if (trim($reason) === '') {
            throw new LogicException('TRIAL_EXTENSION_REASON_REQUIRED: A reason is required.');
        }
        $reason = trim($reason);
        if (! Str::isUuid($idempotencyKey)) {
            throw new LogicException('TRIAL_EXTENSION_IDEMPOTENCY_KEY_INVALID: A valid UUID idempotency key is required.');
        }

        return DB::transaction(function () use ($business, $newExpiryDate, $reason, $idempotencyKey, $stateVersion, $actorId): array {
            // Payment submission and verification serialize on their payment row; acquire those before invoices.
            SubscriptionPayment::query()->where('business_id', $business->id)
                ->whereIn('status', [SubscriptionPayment::STATUS_PENDING, SubscriptionPayment::STATUS_VERIFIED])
                ->orderBy('id')->lockForUpdate()->get();
            $subscription = BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', 'current')->lockForUpdate()->orderByDesc('created_at')->first();
            if (! $subscription) {
                throw new LogicException('TRIAL_EXTENSION_SUBSCRIPTION_NOT_FOUND: No current monthly subscription was found.');
            }
            $lockedBusiness = Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            // Requery under the business lock so a just-committed payment submission cannot become a phantom claim.
            SubscriptionPayment::query()->where('business_id', $business->id)
                ->whereIn('status', [SubscriptionPayment::STATUS_PENDING, SubscriptionPayment::STATUS_VERIFIED])
                ->orderBy('id')->lockForUpdate()->get();

            $prior = SubscriptionAuditRecord::query()->where('business_id', $business->id)
                ->where('business_subscription_id', $subscription->id)->where('event_type', 'subscription_trial_extended')
                ->where('metadata->idempotency_key', $idempotencyKey)->first();
            if ($prior) {
                $metadata = $prior->metadata ?? [];
                if (($metadata['requested_expiry_date'] ?? null) !== $newExpiryDate || ($metadata['reason'] ?? null) !== $reason) {
                    throw new LogicException('TRIAL_EXTENSION_IDEMPOTENCY_CONFLICT: This idempotency key was already used for a different request.');
                }
                return ['idempotent_replay' => true, 'subscription_id' => $subscription->id, 'trial_ends_at' => $prior->new_values['trial_ends_at'] ?? null];
            }

            $invoices = SubscriptionInvoice::query()->where('business_id', $business->id)->orderBy('id')->lockForUpdate()->get();
            SubscriptionPaymentAllocation::query()->whereIn('subscription_invoice_id', $invoices->pluck('id'))->orderBy('id')->lockForUpdate()->get();
            $contract = $this->contracts->resolveForBusinessAt($business->id, CarbonImmutable::now());
            $preview = $this->preview($lockedBusiness, $newExpiryDate);
            $currentSnapshotHash = $preview['state_version'];
            if (! hash_equals($stateVersion, $currentSnapshotHash)) {
                throw new LogicException('TRIAL_EXTENSION_STALE_PREVIEW: Billing, access, or trial state changed. Preview the action again.');
            }
            if (! $preview['financially_safe']) {
                throw new LogicException('TRIAL_EXTENSION_BLOCKED: '.$preview['blocking_reason']);
            }
            if (! $subscription->trial_ends_at || $subscription->status !== 'trialing' || $contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                throw new LogicException('TRIAL_EXTENSION_STATE_INVALID: Only a current Monthly trial can be extended.');
            }

            $old = [
                'trial_started_at' => $subscription->trial_started_at?->toIso8601String(),
                'trial_ends_at' => $subscription->trial_ends_at->toIso8601String(),
                'current_period_start' => $subscription->current_period_start?->toIso8601String(),
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'status' => $subscription->status,
            ];
            $newExpiry = CarbonImmutable::parse($preview['proposed_trial_ends_at']);
            $newPeriodEnd = CarbonImmutable::parse($preview['proposed_paid_period_end']);
            $subscription->update([
                'trial_ends_at' => $newExpiry,
                'current_period_start' => $newExpiry,
                'current_period_end' => $newPeriodEnd,
                'billing_anchor_day' => (int) $preview['proposed_billing_anchor_day'],
            ]);
            $policy = $preview['invoice_impact']['replacement_invoice']['policy_version'];
            $originalInvoiceId = $preview['invoice_impact']['current_invoice']['id'] ?? null;
            $issuedAt = CarbonImmutable::now();
            $replacementInvoice = $originalInvoiceId
                ? $this->invoiceService->supersedeInitialForTrialExtension(
                    $subscription->fresh(),
                    SubscriptionInvoice::query()->where('business_id', $business->id)->findOrFail($originalInvoiceId),
                    $issuedAt,
                    $actorId,
                    $reason,
                    $idempotencyKey,
                    $policy,
                )
                : $this->invoiceService->issueInitial($subscription->fresh(), $issuedAt, $actorId, $policy);
            $new = [
                'trial_started_at' => $subscription->trial_started_at?->toIso8601String(),
                'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                'current_period_start' => $subscription->current_period_start?->toIso8601String(),
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'status' => $subscription->status,
                'original_invoice_id' => $originalInvoiceId,
                'replacement_invoice_id' => $replacementInvoice->id,
            ];
            $this->audit->record($business->id, $subscription->id, 'subscription_trial_extended', $actorId, $old, $new, [
                'idempotency_key' => $idempotencyKey,
                'requested_expiry_date' => $newExpiryDate,
                'reason' => $reason,
                'policy_version' => $policy,
                'original_invoice_id' => $originalInvoiceId,
                'replacement_invoice_id' => $replacementInvoice->id,
                'old_invoice_amount_minor' => $preview['invoice_impact']['current_invoice']['amount_minor'] ?? null,
                'replacement_invoice_amount_minor' => (int) $replacementInvoice->final_payable_minor,
                'old_invoice_due_at' => $preview['invoice_impact']['current_invoice']['due_at'] ?? null,
                'replacement_invoice_due_at' => $replacementInvoice->due_at?->toIso8601String(),
            ]);

            return [
                'idempotent_replay' => false,
                'subscription_id' => $subscription->id,
                'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                'original_invoice_id' => $originalInvoiceId,
                'replacement_invoice_id' => $replacementInvoice->id,
                'replacement_amount_minor' => (int) $replacementInvoice->final_payable_minor,
                'replacement_due_at' => $replacementInvoice->due_at?->toIso8601String(),
            ];
        }, 3);
    }

    private function currentSubscription(Business $business): ?BusinessSubscription
    {
        return BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', 'current')->orderByDesc('created_at')->first();
    }

    /** @return array<string, mixed> */
    private function stateSnapshot(Business $business, ?BusinessSubscription $subscription, ?BusinessBillingContract $contract, iterable $invoices, iterable $payments, iterable $allocations): array
    {
        return [
            'business_id' => $business->id,
            'business_active' => (bool) $business->is_active,
            'business_metadata' => $business->metadata,
            'business_updated_at' => $business->updated_at?->toIso8601String(),
            'timezone' => $business->timezone ?: 'UTC',
            'subscription' => $subscription?->only(['id', 'status', 'trial_started_at', 'trial_ends_at', 'current_period_start', 'current_period_end', 'billing_anchor_day', 'plan_version_id', 'updated_at']),
            'contract' => $contract?->only(['id', 'billing_model', 'effective_from', 'effective_until', 'updated_at']),
            'invoices' => collect($invoices)->map(fn (SubscriptionInvoice $invoice) => $invoice->only(['id', 'plan_version_id', 'invoice_status', 'collection_status', 'period_start', 'period_end', 'due_at', 'amount_minor', 'adjustments_minor', 'final_payable_minor', 'settled_minor', 'outstanding_minor', 'currency', 'plan_snapshot', 'updated_at']))->values()->all(),
            'payment_claims' => collect($payments)->map(fn (SubscriptionPayment $payment) => $payment->only(['id', 'status', 'amount_minor', 'currency', 'updated_at']))->values()->all(),
            'allocations' => collect($allocations)->map(fn (SubscriptionPaymentAllocation $allocation) => $allocation->only(['id', 'subscription_payment_id', 'subscription_invoice_id', 'amount_minor']))->values()->all(),
        ];
    }

    private function resolvePolicyVersion(BusinessSubscription $subscription): string
    {
        if (! $subscription->invoices()->exists()) {
            $started = SubscriptionAuditRecord::query()
                ->where('business_id', $subscription->business_id)
                ->where('business_subscription_id', $subscription->id)
                ->where('event_type', 'subscription_trial_started')
                ->orderBy('created_at')
                ->first();
            $policy = $started?->metadata['policy_version'] ?? null;
            if (in_array($policy, [BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR, BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR], true)) {
                return $policy;
            }
            throw new LogicException('SUBSCRIPTION_BILLING_POLICY_AMBIGUOUS: The trial policy is not recorded and cannot be safely resolved.');
        }

        return $this->invoiceService->resolvePolicyVersion($subscription);
    }
}
