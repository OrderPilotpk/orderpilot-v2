<?php

namespace App\Domain\CommercialBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\CommercialBillingCollection;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentAllocation;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Previews, reconciles, and internally closes a PPO cutoff segment.
 * The close operation is intentionally not exposed as a SuperAdmin route; D2.04C
 * must invoke it in the same transaction as the billing-contract switch.
 *
 * Lock order is Business first, then ordered RestaurantOrder rows, then ordered
 * OrderBillingEntry rows, and finally the statement. The Business row is the shared
 * barrier used by completion, billing workers, statement generation, and finalization.
 */
final class CommercialCutoffReconciliationService
{
    public function __construct(
        private readonly BillingContractResolver $contracts,
        private readonly CommercialOrderBillingService $orders,
        private readonly CommercialStatementService $statements,
        private readonly CommercialFinancialBarrier $barrier,
        private readonly CommercialAuditService $audit,
    ) {}

    public function preview(Business $business, CarbonInterface $periodStart, CarbonInterface $cutoff): array
    {
        [$start, $end, $weeklyStart, $weeklyEnd, $timezone] = $this->period($business, $periodStart, $cutoff);
        $contract = $this->contracts->resolveForBusinessAt($business->id, CarbonImmutable::now());
        $candidateOrders = $this->eligibleOrders($business->id, $start, $end)
            ->orderBy('completed_at')->orderBy('id')
            ->get(['id', 'business_id', 'status', 'order_number', 'completed_at']);
        $candidateIds = $candidateOrders->pluck('id');

        $allEntries = $candidateIds->isEmpty()
            ? collect()
            : OrderBillingEntry::withoutGlobalScopes()->whereIn('restaurant_order_id', $candidateIds)->orderBy('id')->get()
                ->groupBy('restaurant_order_id');
        $entryForOrder = $candidateOrders->mapWithKeys(fn (RestaurantOrder $order) => [
            $order->id => $allEntries->get($order->id, collect())->firstWhere('business_id', $business->id),
        ]);
        $missing = $candidateOrders->filter(fn (RestaurantOrder $order) => $entryForOrder->get($order->id) === null)->values();
        $pending = $candidateOrders->filter(function (RestaurantOrder $order) use ($entryForOrder): bool {
            $entry = $entryForOrder->get($order->id);
            return $entry !== null && ! in_array($entry->billing_status, [OrderBillingEntry::STATUS_CHARGED, OrderBillingEntry::STATUS_EXCLUDED], true);
        })->values();
        $crossTenantEntries = $candidateOrders->filter(fn (RestaurantOrder $order) =>
            $allEntries->get($order->id, collect())->contains(fn (OrderBillingEntry $entry) => (string) $entry->business_id !== (string) $business->id)
        )->pluck('id')->values();
        $duplicateEntryOrders = $candidateOrders->filter(fn (RestaurantOrder $order) => $allEntries->get($order->id, collect())->count() > 1)->pluck('id')->values();

        $entryIds = $entryForOrder->filter()->pluck('id');
        $memberships = $entryIds->isEmpty()
            ? collect()
            : BusinessBillingStatementItem::withoutGlobalScopes()->whereIn('order_billing_entry_id', $entryIds)->orderBy('order_billing_entry_id')->get()
                ->groupBy('order_billing_entry_id');
        $alreadyClaimed = $memberships->keys()->values();

        $unresolvedTimestamps = RestaurantOrder::withoutGlobalScopes()
            ->where('business_id', $business->id)->where('status', 'completed')->whereNull('completed_at')
            ->orderBy('id')->limit(100)->pluck('id');
        $inconsistentTimedOrders = RestaurantOrder::withoutGlobalScopes()
            ->where('business_id', $business->id)->where('status', '!=', 'completed')
            ->whereNotNull('completed_at')->where('completed_at', '>=', $start)->where('completed_at', '<', $end)
            ->orderBy('completed_at')->orderBy('id')->limit(100)->pluck('id');

        $statements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('period_start', '<', $end)->where('period_end', '>', $start)
            ->orderBy('period_start')->orderBy('id')->get();
        $allStatements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)->orderBy('period_start')->orderBy('id')->get();
        $statementIds = $allStatements->pluck('id');
        $legacyCollections = $statementIds->isEmpty() ? collect() : CommercialBillingCollection::withoutGlobalScopes()
            ->whereIn('business_billing_statement_id', $statementIds)
            ->selectRaw('business_billing_statement_id, SUM(amount_minor) as amount_minor, COUNT(*) as row_count')
            ->groupBy('business_billing_statement_id')->get()->keyBy('business_billing_statement_id');
        $verifiedAllocations = $this->allocationTotals($statementIds, CommercialPayment::STATUS_VERIFIED);
        $pendingAllocations = $this->allocationTotals($statementIds, CommercialPayment::STATUS_PENDING);

        $exposure = $allStatements->map(function (BusinessBillingStatement $statement) use ($legacyCollections, $verifiedAllocations, $pendingAllocations): array {
            $legacy = (int) ($legacyCollections->get($statement->id)?->amount_minor ?? 0);
            $verified = (int) ($verifiedAllocations->get($statement->id)?->amount_minor ?? 0);
            $pending = (int) ($pendingAllocations->get($statement->id)?->amount_minor ?? 0);
            $ledgerSettled = $legacy + $verified;
            $ledgerOutstanding = max(0, (int) $statement->final_payable_minor - $ledgerSettled);
            return [
                'id' => $statement->id,
                'period_start' => $statement->period_start->toIso8601String(),
                'period_end_exclusive' => $statement->period_end->toIso8601String(),
                'status' => $statement->statement_status,
                'currency' => $statement->currency,
                'gross_fee_minor' => (int) $statement->gross_fee_minor,
                'adjustments_minor' => (int) $statement->adjustments_minor,
                'final_payable_minor' => (int) $statement->final_payable_minor,
                'verified_legacy_collections_minor' => $legacy,
                'verified_payment_allocations_minor' => $verified,
                'pending_payment_allocations_minor' => $pending,
                'ledger_settled_minor' => $ledgerSettled,
                'ledger_outstanding_minor' => $ledgerOutstanding,
                'stored_settled_minor' => (int) $statement->settled_minor,
                'stored_outstanding_minor' => (int) $statement->outstanding_minor,
                'settlement_snapshot_matches_ledger' => $statement->statement_status !== BusinessBillingStatement::STATUS_FINALIZED
                    || ((int) $statement->settled_minor === $ledgerSettled && (int) $statement->outstanding_minor === $ledgerOutstanding),
            ];
        })->values();
        $finalizedBalances = $exposure->where('status', BusinessBillingStatement::STATUS_FINALIZED)
            ->groupBy('currency')->map(fn ($rows) => [
                'currency' => $rows->first()['currency'],
                'receivable_minor' => (int) $rows->sum('final_payable_minor'),
                'settled_minor' => (int) $rows->sum('ledger_settled_minor'),
                'outstanding_minor' => (int) $rows->sum('ledger_outstanding_minor'),
            ])->values();

        $overlappingFinalized = $statements->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)->values();
        $openStatements = $statements->where('statement_status', BusinessBillingStatement::STATUS_OPEN)->values();
        $conflictingOpen = $openStatements->reject(fn (BusinessBillingStatement $statement) =>
            $statement->period_start->equalTo($start) && $statement->period_end->equalTo($end)
        )->values();
        $entryMemberships = $memberships->map(fn ($rows) => $rows->map(fn (BusinessBillingStatementItem $item) => [
            'statement_id' => $item->business_billing_statement_id,
            'order_billing_entry_id' => $item->order_billing_entry_id,
        ])->all())->all();

        $chargedEntries = $entryForOrder->filter(fn (?OrderBillingEntry $entry) => $entry?->billing_status === OrderBillingEntry::STATUS_CHARGED);
        $unbilledEntries = $chargedEntries->reject(fn (OrderBillingEntry $entry) => $memberships->has($entry->id));
        $proposedGross = (int) $unbilledEntries->sum(fn (OrderBillingEntry $entry) => (int) $entry->fee_amount_minor);
        $targetOpenStatement = $openStatements->first(fn (BusinessBillingStatement $statement) =>
            $statement->period_start->equalTo($start) && $statement->period_end->equalTo($end)
        );
        $adjustmentsQuery = BillingAdjustment::withoutGlobalScopes()->where('business_id', $business->id)
            ->where(function ($query) use ($targetOpenStatement, $unbilledEntries): void {
                if ($targetOpenStatement) $query->where('business_billing_statement_id', $targetOpenStatement->id);
                if ($unbilledEntries->isNotEmpty()) {
                    $method = $targetOpenStatement ? 'orWhereIn' : 'whereIn';
                    $query->{$method}('order_billing_entry_id', $unbilledEntries->pluck('id'));
                }
                if (! $targetOpenStatement && $unbilledEntries->isEmpty()) $query->whereRaw('1 = 0');
            });
        $proposedAdjustments = (int) $adjustmentsQuery->sum('amount_minor');

        $blockers = [];
        if ($contract?->billing_model !== BusinessBillingContract::MODEL_PAY_PER_ORDER) $blockers['current_model_not_ppo'] = 'Business is not currently on PPO.';
        if (CarbonImmutable::now()->lessThan($end)) $blockers['cutoff_not_elapsed'] = 'The proposed cutoff has not passed yet.';
        if ($missing->isNotEmpty()) $blockers['missing_billing_entries'] = 'Completed PPO orders have no billing entry; reconciliation is required.';
        if ($pending->isNotEmpty()) $blockers['unresolved_billing_entries'] = 'Completed PPO orders have pending or invalid billing entries.';
        if ($unresolvedTimestamps->isNotEmpty()) $blockers['completion_timestamp_missing'] = 'Completed orders without an authoritative completion timestamp must be resolved first.';
        if ($inconsistentTimedOrders->isNotEmpty()) $blockers['completion_state_inconsistent'] = 'Orders in the cutoff interval have a completion timestamp but are not in completed state.';
        if ($crossTenantEntries->isNotEmpty()) $blockers['cross_tenant_billing_entry'] = 'A candidate order has a billing entry owned by another business.';
        if ($duplicateEntryOrders->isNotEmpty()) $blockers['duplicate_billing_entries'] = 'A candidate order has more than one billing entry.';
        if ($overlappingFinalized->isNotEmpty()) $blockers['finalized_statement_overlap'] = 'A finalized statement overlaps this segment; finalized financial history cannot be rewritten.';
        if ($conflictingOpen->isNotEmpty()) $blockers['open_statement_overlap'] = 'A differently bounded open statement overlaps this segment.';
        if ($alreadyClaimed->isNotEmpty()) $blockers['entry_already_in_statement'] = 'One or more candidate billing entries already belong to a statement.';
        if ($targetOpenStatement && ($targetOpenStatement->settled_minor > 0 || $verifiedAllocations->has($targetOpenStatement->id) || $legacyCollections->has($targetOpenStatement->id))) {
            $blockers['open_statement_has_collections'] = 'The matching open statement already has collection history and cannot be safely reused.';
        }

        $canDetermineProposed = $missing->isEmpty() && $pending->isEmpty() && $crossTenantEntries->isEmpty()
            && $duplicateEntryOrders->isEmpty() && $unresolvedTimestamps->isEmpty() && $inconsistentTimedOrders->isEmpty()
            && $alreadyClaimed->isEmpty();
        return [
            'business_id' => $business->id,
            'current_contract_id' => $contract?->id,
            'current_billing_model' => $contract?->billing_model,
            'business_timezone' => $timezone,
            'period_start' => $start->toIso8601String(),
            'cutoff_exclusive' => $end->toIso8601String(),
            'statement_week_start' => $weeklyStart->toIso8601String(),
            'statement_week_end_exclusive' => $weeklyEnd->toIso8601String(),
            'cutoff_segment' => ['start' => $start->toIso8601String(), 'end_exclusive' => $end->toIso8601String()],
            'eligible_candidate_count' => $candidateOrders->count(),
            'candidate_order_ids' => $candidateIds->all(),
            'recorded_charged_count' => $chargedEntries->count(),
            'recorded_excluded_count' => $entryForOrder->filter(fn (?OrderBillingEntry $entry) => $entry?->billing_status === OrderBillingEntry::STATUS_EXCLUDED)->count(),
            'missing_entry_order_ids' => $missing->pluck('id')->all(),
            'unresolved_entry_order_ids' => $pending->pluck('id')->all(),
            'unresolved_completion_timestamp_order_ids' => $unresolvedTimestamps->all(),
            'inconsistent_completion_order_ids' => $inconsistentTimedOrders->all(),
            'cross_tenant_entry_order_ids' => $crossTenantEntries->all(),
            'duplicate_entry_order_ids' => $duplicateEntryOrders->all(),
            'entry_memberships' => $entryMemberships,
            'open_statements' => $openStatements->map(fn (BusinessBillingStatement $statement) => $this->statementSummary($statement))->all(),
            'overlapping_finalized_statements' => $overlappingFinalized->map(fn (BusinessBillingStatement $statement) => $this->statementSummary($statement))->all(),
            'existing_statements' => $exposure->all(),
            'existing_finalized_balances' => $finalizedBalances->all(),
            'unbilled_fee_amount_minor' => $canDetermineProposed ? $proposedGross : null,
            'proposed_statement_adjustment_minor' => $canDetermineProposed ? $proposedAdjustments : null,
            'proposed_statement_payable_minor' => $canDetermineProposed ? $proposedGross + $proposedAdjustments : null,
            'closure_barrier_available' => true,
            'preview_is_advisory' => true,
            'closable' => $blockers === [],
            'blocking_reasons' => array_values($blockers),
            'blocking_reason_codes' => array_keys($blockers),
        ];
    }

    /** Reconcile under the same business barrier. This operation never finalizes a statement. */
    public function reconcile(Business $business, CarbonInterface $periodStart, CarbonInterface $cutoff, string $actorId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') throw new LogicException('PPO_CUTOFF_REASON_REQUIRED: Reconciliation reason is required.');
        return DB::transaction(function () use ($business, $periodStart, $cutoff, $actorId, $reason): array {
            $this->barrier->assertReadCommitted();
            $lockedBusiness = $this->barrier->lockBusiness((string) $business->id);
            return $this->reconcileWithinBarrier($lockedBusiness, $periodStart, $cutoff, $actorId, $reason);
        }, 3);
    }

    /** Internal only. D2.04C must invoke this in its atomic contract-switch transaction. */
    public function closeInternally(Business $business, CarbonInterface $periodStart, CarbonInterface $cutoff, string $actorId, string $reason): BusinessBillingStatement
    {
        $reason = trim($reason);
        if ($reason === '') throw new LogicException('PPO_CUTOFF_REASON_REQUIRED: A closure reason is required.');
        [$start, $end] = $this->period($business, $periodStart, $cutoff);

        return DB::transaction(function () use ($business, $start, $end, $actorId, $reason): BusinessBillingStatement {
            $this->barrier->assertReadCommitted();
            $lockedBusiness = $this->barrier->lockBusiness((string) $business->id);
            $existingFinalized = BusinessBillingStatement::withoutGlobalScopes()
                ->where('business_id', $business->id)->where('period_start', $start)->where('period_end', $end)
                ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)->first();
            if ($existingFinalized) {
                $this->assertExistingClosureComplete($lockedBusiness, $existingFinalized, $start, $end);
                return $existingFinalized;
            }

            $before = $this->preview($lockedBusiness, $start, $end);
            $transient = ['missing_billing_entries', 'unresolved_billing_entries'];
            $structuralCodes = array_values(array_diff($before['blocking_reason_codes'], $transient));
            if ($structuralCodes !== []) {
                throw new LogicException('PPO_CUTOFF_NOT_CLOSABLE: '.implode(' ', $this->messagesForCodes($before, $structuralCodes)));
            }

            $reconciled = $this->reconcileWithinBarrier($lockedBusiness, $start, $end, $actorId, $reason);
            $after = $reconciled['after'];
            if (! $after['closable']) {
                throw new LogicException('PPO_CUTOFF_RECONCILIATION_INCOMPLETE: '.implode(' ', $after['blocking_reasons']));
            }

            $statement = $this->statements->generateDraft($business->id, $start, $end, $actorId);
            $statement = $this->statements->finalize($statement, $actorId, $reason);
            $this->audit->record($business->id, 'ppo_cutoff_closed', $statement, 'user', $actorId, $reason, null,
                ['period_start' => $start->toIso8601String()],
                ['cutoff_exclusive' => $end->toIso8601String(), 'final_payable_minor' => (int) $statement->final_payable_minor, 'outstanding_minor' => (int) $statement->outstanding_minor]);
            return $statement;
        }, 3);
    }

    private function reconcileWithinBarrier(Business $business, CarbonInterface $periodStart, CarbonInterface $cutoff, string $actorId, string $reason): array
    {
        $before = $this->preview($business, $periodStart, $cutoff);
        if ($before['current_billing_model'] !== BusinessBillingContract::MODEL_PAY_PER_ORDER) {
            throw new LogicException('PPO_CUTOFF_NOT_PPO: Only a currently effective PPO business can be reconciled.');
        }
        if (in_array('cutoff_not_elapsed', $before['blocking_reason_codes'], true)) {
            throw new LogicException('PPO_CUTOFF_NOT_ELAPSED: Reconciliation requires a cutoff that has passed.');
        }

        $processed = 0;
        $ids = RestaurantOrder::withoutGlobalScopes()->whereIn('id', $before['candidate_order_ids'])
            ->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $this->orders->process((string) $id);
            $processed++;
        }
        $after = $this->preview($business->fresh(), $periodStart, $cutoff);
        $this->audit->record($business->id, 'ppo_cutoff_reconciled', 'ppo_cutoff', 'user', $actorId, $reason, null,
            ['processed_orders' => 0, 'missing_entry_order_ids' => $before['missing_entry_order_ids'], 'unresolved_entry_order_ids' => $before['unresolved_entry_order_ids']],
            ['processed_orders' => $processed, 'missing_entry_order_ids' => $after['missing_entry_order_ids'], 'unresolved_entry_order_ids' => $after['unresolved_entry_order_ids'], 'cutoff_exclusive' => $after['cutoff_exclusive']]);
        return ['processed_orders' => $processed, 'before' => $before, 'after' => $after, 'statement_finalized' => false, 'contract_changed' => false];
    }

    private function assertExistingClosureComplete(Business $business, BusinessBillingStatement $statement, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $preview = $this->preview($business, $start, $end);
        $allowed = ['current_model_not_ppo', 'finalized_statement_overlap', 'entry_already_in_statement'];
        if (array_diff($preview['blocking_reason_codes'], $allowed) !== []) {
            throw new LogicException('PPO_CUTOFF_ALREADY_FINALIZED_INCOMPLETE: Existing finalized statement does not have a complete current billing disposition.');
        }
        $entryIds = OrderBillingEntry::withoutGlobalScopes()
            ->where('business_id', $business->id)->whereIn('restaurant_order_id', $preview['candidate_order_ids'])
            ->where('billing_status', OrderBillingEntry::STATUS_CHARGED)->orderBy('id')->pluck('id')->all();
        $memberIds = BusinessBillingStatementItem::withoutGlobalScopes()
            ->where('business_billing_statement_id', $statement->id)->orderBy('order_billing_entry_id')->pluck('order_billing_entry_id')->all();
        sort($entryIds);
        sort($memberIds);
        if ($entryIds !== $memberIds) {
            throw new LogicException('PPO_CUTOFF_ALREADY_FINALIZED_INCOMPLETE: Existing statement membership does not match all charged orders; historical records were left unchanged.');
        }
    }

    private function period(Business $business, CarbonInterface $periodStart, CarbonInterface $cutoff): array
    {
        $start = CarbonImmutable::instance($periodStart)->utc();
        $end = CarbonImmutable::instance($cutoff)->utc();
        if ($end->lessThanOrEqualTo($start)) throw new LogicException('PPO_CUTOFF_PERIOD_INVALID: Cutoff must follow the statement period start.');
        $timezone = $business->timezone ?: 'UTC';
        $localStart = $start->setTimezone($timezone);
        $weekLocalStart = $localStart->startOfWeek(CarbonInterface::MONDAY);
        $weeklyStart = $weekLocalStart->utc();
        $weeklyEnd = $weekLocalStart->addWeek()->utc();
        if (! $start->equalTo($weeklyStart)) throw new LogicException('PPO_CUTOFF_PERIOD_START_INVALID: Period start must be the business-local Monday boundary.');
        if ($end->greaterThan($weeklyEnd)) throw new LogicException('PPO_CUTOFF_PERIOD_SPANS_WEEKS: Close one existing business-local weekly segment at a time.');
        return [$start, $end, $weeklyStart, $weeklyEnd, $timezone];
    }

    private function eligibleOrders(string $businessId, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return RestaurantOrder::withoutGlobalScopes()
            ->where('business_id', $businessId)->where('status', 'completed')
            ->whereNotNull('completed_at')->where('completed_at', '>=', $start)->where('completed_at', '<', $end)
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('business_billing_contracts')
                    ->whereColumn('business_billing_contracts.business_id', 'restaurant_orders.business_id')
                    ->where('business_billing_contracts.billing_model', BusinessBillingContract::MODEL_PAY_PER_ORDER)
                    ->whereColumn('business_billing_contracts.effective_from', '<=', 'restaurant_orders.completed_at')
                    ->where(function ($periodQuery): void {
                        $periodQuery->whereNull('business_billing_contracts.effective_until')
                            ->orWhereColumn('business_billing_contracts.effective_until', '>', 'restaurant_orders.completed_at');
                    });
            });
    }

    private function allocationTotals($statementIds, string $paymentStatus)
    {
        if ($statementIds->isEmpty()) return collect();
        return CommercialPaymentAllocation::withoutGlobalScopes()
            ->whereIn('business_billing_statement_id', $statementIds)
            ->whereHas('payment', fn ($query) => $query->where('status', $paymentStatus))
            ->selectRaw('business_billing_statement_id, SUM(amount_minor) as amount_minor, COUNT(*) as row_count')
            ->groupBy('business_billing_statement_id')->get()->keyBy('business_billing_statement_id');
    }

    private function statementSummary(BusinessBillingStatement $statement): array
    {
        return [
            'id' => $statement->id,
            'period_start' => $statement->period_start->toIso8601String(),
            'period_end_exclusive' => $statement->period_end->toIso8601String(),
            'status' => $statement->statement_status,
            'currency' => $statement->currency,
            'gross_fee_minor' => (int) $statement->gross_fee_minor,
            'adjustments_minor' => (int) $statement->adjustments_minor,
            'final_payable_minor' => (int) $statement->final_payable_minor,
            'settled_minor' => (int) $statement->settled_minor,
            'outstanding_minor' => (int) $statement->outstanding_minor,
        ];
    }

    private function messagesForCodes(array $preview, array $codes): array
    {
        return collect($preview['blocking_reason_codes'])->zip($preview['blocking_reasons'])
            ->filter(fn ($pair) => in_array($pair[0], $codes, true))->pluck(1)->all();
    }
}
