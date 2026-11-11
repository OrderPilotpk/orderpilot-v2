<?php

namespace App\Domain\Billing;

use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\CommercialCutoffReconciliationService;
use App\Domain\CommercialBilling\CommercialFinancialBarrier;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\SubscriptionBilling\NoTrialSubscriptionInitializer;
use App\Domain\SubscriptionBilling\SubscriptionAuditService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAllocation;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** SuperAdmin model-switch orchestration; all writes use the PPO business-row barrier. */
final class BillingModelSwitchService
{
    public function __construct(
        private readonly BillingContractResolver $contracts,
        private readonly BillingContractService $contractWriter,
        private readonly CommercialCutoffReconciliationService $cutoffs,
        private readonly CommercialFinancialBarrier $barrier,
        private readonly CommercialPricingVersionService $pricing,
        private readonly NoTrialSubscriptionInitializer $noTrial,
        private readonly SubscriptionAuditService $subscriptionAudit,
        private readonly CommercialAuditService $audit,
    ) {}

    public function preview(Business $business, string $targetModel, ?string $planVersionId = null): array
    {
        $now = CarbonImmutable::now();
        $current = $this->contracts->resolveForBusinessAt($business->id, $now);
        $blockers = [];
        if (! in_array($targetModel, BusinessBillingContract::BILLING_MODELS, true) || $current === null || $current->billing_model === $targetModel) {
            $blockers[] = 'Choose the other model for a business with an effective billing contract.';
        }
        if (! $business->is_active) $blockers[] = 'Security-suspended businesses require separate review.';
        if ($current && $current->effective_until !== null) $blockers[] = 'The current contract must have an open end.';
        if ($current && BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->where('effective_from', '>', $now)->exists()) {
            $blockers[] = 'A future billing contract already exists.';
        }

        $detail = [];
        if ($current?->billing_model === BusinessBillingContract::MODEL_PAY_PER_ORDER && $targetModel === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            $rate = $this->pricing->resolve($business->id, $now);
            if (! $rate) $blockers[] = 'An effective PPO pricing version is required to review the cutoff.';
            $version = $planVersionId ? SubscriptionPlanVersion::query()->with('plan')->find($planVersionId) : null;
            if (! $version || ! $version->plan?->is_active || ! $version->plan?->is_public || $version->effective_from?->greaterThan($now)
                || ($version->effective_until && $version->effective_until->lessThanOrEqualTo($now))) {
                $blockers[] = 'Select a published Monthly plan version effective now.';
            }
            if (BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', 'current')->exists()) {
                $blockers[] = 'An existing current subscription must be resolved before switching.';
            }
            $weekStart = $now->setTimezone($business->timezone ?: 'UTC')->startOfWeek(CarbonInterface::MONDAY)->utc();
            try {
                $ppo = $this->cutoffs->preview($business, $weekStart, $now);
                if ($ppo['blocking_reason_codes'] !== []) $blockers[] = implode(' ', $ppo['blocking_reasons']);
            } catch (LogicException $exception) {
                $ppo = null;
                $blockers[] = $exception->getMessage();
            }
            if (BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)
                ->where('statement_status', BusinessBillingStatement::STATUS_OPEN)->where('period_start', '<', $weekStart)->exists()) {
                $blockers[] = 'Older PPO statements must be finalized before switching.';
            }
            $olderOrders = RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->where('status', 'completed')
                ->where('completed_at', '>=', $current->effective_from)->where('completed_at', '<', $weekStart)->pluck('id');
            if ($olderOrders->isNotEmpty()) {
                $olderEntries = OrderBillingEntry::withoutGlobalScopes()->where('business_id', $business->id)
                    ->whereIn('restaurant_order_id', $olderOrders)->get(['id', 'restaurant_order_id', 'billing_status']);
                $claimed = BusinessBillingStatementItem::withoutGlobalScopes()->whereIn('order_billing_entry_id', $olderEntries->pluck('id'))->pluck('order_billing_entry_id')->all();
                if ($olderOrders->count() !== $olderEntries->count() || $olderEntries->contains(fn ($entry) =>
                    ! in_array($entry->billing_status, [OrderBillingEntry::STATUS_CHARGED, OrderBillingEntry::STATUS_EXCLUDED], true)
                    || ($entry->billing_status === OrderBillingEntry::STATUS_CHARGED && ! in_array($entry->id, $claimed, true)))) {
                    $blockers[] = 'Earlier completed PPO orders require billing reconciliation and finalized statements.';
                }
            }
            $detail = [
                'effective_at' => null, 'effective_rule' => 'At confirmation, after the current PPO segment closes',
                'plan_version' => $version ? ['id' => $version->id, 'plan_id' => $version->plan_id, 'name' => $version->plan?->name, 'price_minor' => (int) $version->price_minor, 'currency' => $version->currency] : null,
                'ppo_pricing' => $rate ? ['id' => $rate->id, 'rate_basis_points' => (int) $rate->rate_basis_points, 'currency' => $rate->currency] : null,
                'ppo_cutoff' => $ppo,
                'ppo_outstanding' => $ppo['existing_finalized_balances'] ?? [],
                'monthly_outstanding' => [],
            ];
            $fingerprint = [$current?->id, $current?->updated_at?->toIso8601String(), $weekStart->toIso8601String(), $version?->id, $rate?->id, $rate?->updated_at?->toIso8601String(),
                $ppo['candidate_order_ids'] ?? [], $ppo['missing_entry_order_ids'] ?? [], $ppo['unresolved_entry_order_ids'] ?? [],
                $ppo['proposed_statement_payable_minor'] ?? null, $ppo['existing_statements'] ?? []];
        } elseif ($current?->billing_model === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION && $targetModel === BusinessBillingContract::MODEL_PAY_PER_ORDER) {
            $sub = BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', 'current')->first();
            $boundary = $sub?->current_period_end ? CarbonImmutable::instance($sub->current_period_end) : null;
            $invoices = $sub ? SubscriptionInvoice::query()->where('subscription_id', $sub->id)->orderBy('id')->get() : collect();
            $claims = SubscriptionPayment::query()->where('business_id', $business->id)->where('status', SubscriptionPayment::STATUS_PENDING)->orderBy('id')->get();
            $verifiedByInvoice = $invoices->isEmpty() ? collect() : SubscriptionPaymentAllocation::query()
                ->join('subscription_payments', 'subscription_payments.id', '=', 'subscription_payment_allocations.subscription_payment_id')
                ->whereIn('subscription_invoice_id', $invoices->pluck('id'))->where('subscription_payment_allocations.business_id', $business->id)
                ->where('subscription_payments.business_id', $business->id)->where('subscription_payments.status', SubscriptionPayment::STATUS_VERIFIED)
                ->selectRaw('subscription_invoice_id, SUM(subscription_payment_allocations.amount_minor) AS verified_minor')
                ->groupBy('subscription_invoice_id')->pluck('verified_minor', 'subscription_invoice_id');
            $pendingPlan = $sub ? SubscriptionPlanChange::query()->where('subscription_id', $sub->id)->where('pending_guard', 'pending')->exists() : false;
            $rate = $boundary ? $this->pricing->resolve($business->id, $boundary) : null;
            $paidCurrent = $sub && $boundary && $invoices->contains(fn ($invoice) => $invoice->invoice_status === 'finalized'
                && $invoice->period_start?->equalTo($sub->current_period_start) && $invoice->period_end?->equalTo($boundary)
                && $invoice->collection_status === 'paid' && (int) $invoice->outstanding_minor === 0
                && (int) $invoice->settled_minor > 0 && (int) $invoice->settled_minor >= (int) $invoice->final_payable_minor
                && (int) ($verifiedByInvoice->get($invoice->id) ?? 0) === (int) $invoice->settled_minor);
            if (! $sub || $sub->status !== BusinessSubscription::STATUS_ACTIVE || ! $boundary || $boundary->lessThanOrEqualTo($now) || $sub->cancel_at_period_end || ! $paidCurrent) {
                $blockers[] = 'Switching to PPO requires an active, fully paid Monthly term with a future end boundary.';
            }
            if ($pendingPlan) $blockers[] = 'Cancel the pending Monthly plan change first.';
            if ($claims->isNotEmpty()) $blockers[] = 'Resolve pending Monthly payment claims first.';
            if ($invoices->contains(fn ($invoice) => $boundary && $invoice->invoice_status === 'finalized' && $invoice->period_start?->greaterThanOrEqualTo($boundary))) {
                $blockers[] = 'A finalized renewal invoice exists beyond the switch boundary.';
            }
            if (! $rate || $rate->effective_until !== null) $blockers[] = 'Configure an open-ended PPO pricing version effective at the boundary.';
            $detail = [
                'effective_at' => $boundary?->toIso8601String(), 'effective_rule' => 'At the end of the verified paid Monthly term',
                'plan_version' => $sub?->plan_version_id,
                'ppo_pricing' => $rate ? ['id' => $rate->id, 'rate_basis_points' => (int) $rate->rate_basis_points, 'currency' => $rate->currency] : null,
                'monthly_outstanding' => $invoices->where('invoice_status', 'finalized')->where('outstanding_minor', '>', 0)->map(fn ($invoice) => ['invoice_id' => $invoice->id, 'currency' => $invoice->currency, 'outstanding_minor' => (int) $invoice->outstanding_minor])->values()->all(),
                'ppo_outstanding' => BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)->where('outstanding_minor', '>', 0)->get(['id', 'currency', 'outstanding_minor'])->map(fn ($statement) => ['statement_id' => $statement->id, 'currency' => $statement->currency, 'outstanding_minor' => (int) $statement->outstanding_minor])->all(),
            ];
            $fingerprint = [$current?->id, $current?->updated_at?->toIso8601String(), $sub?->id, $sub?->updated_at?->toIso8601String(), $boundary?->toIso8601String(),
                $invoices->map(fn ($invoice) => $invoice->only(['id', 'invoice_status', 'collection_status', 'settled_minor', 'outstanding_minor', 'period_start', 'period_end', 'updated_at']))->all(), $verifiedByInvoice->all(),
                $claims->pluck('id')->all(), $pendingPlan, $rate?->id, $rate?->updated_at?->toIso8601String()];
        } else {
            $fingerprint = [$current?->id, $targetModel, $planVersionId];
        }

        return ['business_id' => $business->id, 'current_model' => $current?->billing_model, 'target_model' => $targetModel,
            'business_timezone' => $business->timezone ?: 'UTC', 'financially_safe' => $blockers === [], 'blocking_reasons' => $blockers,
            'state_version' => hash('sha256', json_encode($fingerprint, JSON_THROW_ON_ERROR))] + $detail;
    }

    public function confirm(Business $business, string $targetModel, ?string $planVersionId, string $reason, string $idempotencyKey, string $stateVersion, string $actorId): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500 || ! Str::isUuid($idempotencyKey)) throw new LogicException('BILLING_SWITCH_INPUT_INVALID: Reason and UUID idempotency key are required.');
        return DB::transaction(function () use ($business, $targetModel, $planVersionId, $reason, $idempotencyKey, $stateVersion, $actorId): array {
            $this->barrier->assertReadCommitted();
            $locked = $this->barrier->lockBusiness($business->id);
            $prior = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'billing_model_switch')
                ->where('idempotency_key', $idempotencyKey)->first();
            if ($prior) {
                if (CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)
                    ->where('action', 'billing_model_switch_cancelled')->where('auditable_id', $prior->new_values['new_contract_id'] ?? '')->exists()) {
                    throw new LogicException('BILLING_SWITCH_CANCELLED: Payment reversal invalidated the scheduled switch. Request a new preview after restoring paid coverage.');
                }
                if (($prior->new_values['target_model'] ?? null) !== $targetModel || ($prior->new_values['plan_version_id'] ?? null) !== $planVersionId || $prior->reason !== $reason) {
                    throw new LogicException('BILLING_SWITCH_IDEMPOTENCY_CONFLICT: Key belongs to a different request.');
                }
                return $prior->new_values;
            }
            $modelBeforeSwitch = $this->contracts->resolveForBusinessAt($business->id, CarbonImmutable::now())?->billing_model;
            if ($modelBeforeSwitch === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                // Business first, then payment and invoice, matching payment decisions.
                SubscriptionPayment::query()->where('business_id', $business->id)->orderBy('id')->lockForUpdate()->get();
                SubscriptionInvoice::query()->where('business_id', $business->id)->orderBy('id')->lockForUpdate()->get();
            }
            $preview = $this->preview($locked, $targetModel, $planVersionId);
            if (! hash_equals($preview['state_version'], $stateVersion)) throw new LogicException('BILLING_SWITCH_STALE_PREVIEW: Refresh the financial preview.');
            if (! $preview['financially_safe']) throw new LogicException('BILLING_SWITCH_BLOCKED: '.implode(' ', $preview['blocking_reasons']));
            $current = $this->contracts->resolveForBusinessAt($business->id, CarbonImmutable::now());
            if (! $current || $current->effective_until !== null) throw new LogicException('BILLING_SWITCH_CONTRACT_BOUNDARY_UNSAFE: Current contract must be open-ended.');

            if ($targetModel === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                $cutoff = CarbonImmutable::now();
                $weekStart = $cutoff->setTimezone($locked->timezone ?: 'UTC')->startOfWeek(CarbonInterface::MONDAY)->utc();
                $statement = $this->cutoffs->closeInternally($locked, $weekStart, $cutoff, $actorId, $reason);
                $current->update(['effective_until' => $cutoff]);
                $new = $this->contractWriter->create($business->id, $targetModel, $cutoff, $reason, null, $actorId);
                $sub = $this->noTrial->initialize($business->id, (string) $planVersionId, $cutoff, $actorId);
                $result = ['business_id' => $business->id, 'target_model' => $targetModel, 'plan_version_id' => $planVersionId,
                    'effective_at' => $cutoff->toIso8601String(), 'old_contract_id' => $current->id, 'new_contract_id' => $new->id,
                    'ppo_closing_statement_id' => $statement->id, 'subscription_id' => $sub->id,
                    'initial_invoice_id' => $sub->invoices()->orderBy('period_start')->value('id')];
            } else {
                $boundary = CarbonImmutable::parse($preview['effective_at']);
                $sub = BusinessSubscription::query()->where('business_id', $business->id)->where('current_guard', 'current')->lockForUpdate()->firstOrFail();
                $sub->update(['cancel_at_period_end' => true]);
                $this->subscriptionAudit->record($business->id, $sub->id, 'cancellation_scheduled', $actorId,
                    ['cancel_at_period_end' => false], ['cancel_at_period_end' => true], ['billing_model_switch_at' => $boundary->toIso8601String()]);
                $current->update(['effective_until' => $boundary]);
                $new = $this->contractWriter->create($business->id, $targetModel, $boundary, $reason, null, $actorId);
                $result = ['business_id' => $business->id, 'target_model' => $targetModel, 'plan_version_id' => null,
                    'effective_at' => $boundary->toIso8601String(), 'old_contract_id' => $current->id, 'new_contract_id' => $new->id,
                    'ppo_pricing_version_id' => $preview['ppo_pricing']['id'], 'subscription_id' => $sub->id];
            }
            $this->audit->record($business->id, 'billing_model_switch', $new, 'user', $actorId, $reason, null,
                ['model' => $current->billing_model, 'contract_id' => $current->id], $result, $idempotencyKey);
            event(new \App\Domain\Billing\Events\BillingModelSwitchedEvent($business->id, $new, $current->billing_model, now(), $actorId));
            return $result;
        }, 3);
    }

    /** Called under the business lock in the payment-reversal transaction. */
    public function cancelUnfundedScheduledSwitch(SubscriptionInvoice $invoice, string $actorId, string $reason): void
    {
        if ((int) $invoice->outstanding_minor === 0) return;
        $sub = BusinessSubscription::query()->whereKey($invoice->subscription_id)->lockForUpdate()->first();
        if (! $sub || $sub->business_id !== $invoice->business_id || ! $sub->cancel_at_period_end || ! $sub->current_period_end) return;
        $boundary = CarbonImmutable::instance($sub->current_period_end);
        if ($boundary->lessThanOrEqualTo(CarbonImmutable::now()) || ! $invoice->period_start?->equalTo($sub->current_period_start)
            || ! $invoice->period_end?->equalTo($boundary)) return;

        $contracts = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $invoice->business_id)
            ->where('effective_from', '<=', $boundary)->orderBy('effective_from')->lockForUpdate()->get();
        $monthly = $contracts->first(fn ($contract) => $contract->billing_model === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION
            && $contract->effective_until?->equalTo($boundary));
        $future = $contracts->first(fn ($contract) => $contract->billing_model === BusinessBillingContract::MODEL_PAY_PER_ORDER
            && $contract->effective_from->equalTo($boundary) && $contract->effective_until === null);
        if (! $monthly || ! $future) return; // Ordinary cancellation is managed by the lifecycle service.
        $switch = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $invoice->business_id)
            ->where('action', 'billing_model_switch')->where('auditable_id', $future->id)->first();
        if (! $switch) throw new LogicException('BILLING_SWITCH_REVERSAL_UNSAFE: Pending contract has no switch audit.');

        $future->delete();
        $monthly->update(['effective_until' => null]);
        $sub->update(['cancel_at_period_end' => false]);
        $this->subscriptionAudit->record($invoice->business_id, $sub->id, 'cancellation_unscheduled', $actorId,
            ['cancel_at_period_end' => true], ['cancel_at_period_end' => false], ['reason' => 'Payment reversal reopened the paid-term invoice.']);
        $this->audit->record($invoice->business_id, 'billing_model_switch_cancelled', $future, 'user', $actorId, $reason, null,
            ['effective_at' => $boundary->toIso8601String(), 'invoice_id' => $invoice->id, 'outstanding_minor' => 0],
            ['effective_at' => null, 'invoice_id' => $invoice->id, 'outstanding_minor' => (int) $invoice->outstanding_minor]);
    }
}
