<?php

namespace App\Domain\CommercialBilling;
use App\Support\LikeSearch;

use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialBillingCollection;
use App\Models\OrderBillingEntry;
use App\Models\BusinessWallet;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Domain\CommercialBilling\Wallet\WalletService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CommercialAdminReadService
{
    public function __construct(
        private readonly CommercialReadService $read,
        private readonly CommercialAccountExposureService $exposureService,
    ) {}

    public function overview(array $filters = []): array
    {
        $timezone = config('app.timezone', 'UTC');
        $start = ! empty($filters['period_start']) ? Carbon::parse($filters['period_start'])->utc() : Carbon::now($timezone)->startOfMonth()->utc();
        $end = ! empty($filters['period_end']) ? Carbon::parse($filters['period_end'])->utc() : $start->copy()->addMonth();
        $entries = OrderBillingEntry::withoutGlobalScopes()->whereHas('order', fn ($query) => $query->where('completed_at', '>=', $start)->where('completed_at', '<', $end));
        $statements = BusinessBillingStatement::withoutGlobalScopes()->where('period_start', '>=', $start)->where('period_end', '<=', $end);

        $chargedEntries = (clone $entries)->where('billing_status', OrderBillingEntry::STATUS_CHARGED);

        $finalizedWithOutstanding = BusinessBillingStatement::withoutGlobalScopes()
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->where('outstanding_minor', '>', 0);

        $amountDueMinor = (int) (clone $finalizedWithOutstanding)->sum('outstanding_minor');
        $outstandingCount = (int) (clone $finalizedWithOutstanding)->count();

        $now = Carbon::now();
        $overdueQuery = (clone $finalizedWithOutstanding)
            ->whereNotNull('due_at')
            ->where('due_at', '<', $now);

        $overdueMinor = (int) (clone $overdueQuery)->sum('outstanding_minor');
        $overdueCount = (int) (clone $overdueQuery)->count();

        return [
            'period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'semantics' => '[start,end)'],
            'active_billed_businesses' => Business::query()->where('commercial_billing_status', 'active')->whereHas('commercialPricingVersions')->count(),

            // ORDER-LEDGER ACCRUAL
            'billable_orders' => (int) (clone $chargedEntries)->count(),
            'eligible_order_value' => $this->money((int) (clone $chargedEntries)->sum('eligible_value_minor')),
            'accrued_gross_fee' => $this->money($grossFee = (int) (clone $chargedEntries)->sum('fee_amount_minor')),
            // Order billing entries are immutable, so a refunded wallet commission stays in the gross. Refunds posted in the
            // period (SuperAdmin commission refunds, D6) are reported here and deducted for the net.
            'refunded_fee' => $this->money($refundedFee = $this->walletLedgerNets($start, $end)['commission_refunds_minor']),
            'accrued_net_fee' => $this->money($grossFee - $refundedFee),

            // STATEMENT/COLLECTION ACCOUNTING
            'statemented_payable' => $this->money((int) (clone $statements)->sum('final_payable_minor')),
            'finalized_payable' => $this->money((int) (clone $statements)->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)->sum('final_payable_minor')),
            'adjustments' => $this->money((int) (clone $statements)->sum('adjustments_minor')),
            'gross_revenue' => $this->money((int) (clone $statements)->sum('gross_fee_minor')),
            'net_revenue' => $this->money((int) (clone $statements)->sum('final_payable_minor')),
            'collected' => $this->money((int) (clone $statements)->sum('settled_minor')),
            'outstanding' => $this->money((int) (clone $statements)->sum('outstanding_minor')),
            'receivables' => [
                'amount_due' => $this->money($amountDueMinor),
                'overdue' => $this->money($overdueMinor),
                'outstanding_statement_count' => $outstandingCount,
                'overdue_statement_count' => $overdueCount,
            ],
            'prepaid_wallet' => $this->prepaidWalletSummary($start, $end),
            'currency' => 'PKR',
        ];
    }

    /**
     * Read-only prepaid wallet summary, kept separate from the weekly-statement figures above (never added to them).
     *
     * Period amounts come from the append-only wallet ledger, dated by the moment each row was posted, over the same
     * UTC [start,end) window as the rest of the overview. A reversal counts in the period it was posted, not the period
     * of the row it undoes, so a later reversal shows as a negative in its own period. Nothing is clamped to zero.
     *  - net_topups_received: verified top-up credits minus reversed credits (restaurant money received, NOT revenue).
     *  - net_commissions_collected: completed-order wallet debits minus reversed debits (PAYG commission collected).
     * Reservations, releases and reservation adjustments move held funds only and are never counted.
     * The balance figures are the current state of all wallets and ignore the period.
     *
     * @return array<string, mixed>
     */
    private function prepaidWalletSummary(Carbon $start, Carbon $end): array
    {
        ['net_topups_minor' => $netTopUps, 'net_commissions_minor' => $netCommissions, 'commission_refunds_minor' => $refunds] = $this->walletLedgerNets($start, $end);

        $totals = BusinessWallet::withoutGlobalScopes()
            ->selectRaw('COUNT(*) as wallets, COALESCE(SUM(balance_minor), 0) as balance, COALESCE(SUM(reserved_minor), 0) as reserved')
            ->first();
        $balance = (int) ($totals->balance ?? 0);
        $reserved = (int) ($totals->reserved ?? 0);

        return [
            'net_topups_received' => $this->money($netTopUps),
            'net_commissions_collected' => $this->money($netCommissions),
            'commissions_refunded' => $this->money($refunds), // already deducted from net_commissions_collected
            'current_balance' => $this->money($balance),
            'current_reserved' => $this->money($reserved),
            'current_available' => $this->money($balance - $reserved),
            'wallet_count' => (int) ($totals->wallets ?? 0),
        ];
    }

    /**
     * Read-only prepaid wallet period totals for ONE restaurant, with exactly the ledger rules of the platform summary
     * (see prepaidWalletSummary): UTC [start,end) by posting time, reversals in the period they were posted, pending and
     * rejected top-ups never counted (they never reach the ledger). Top-ups are restaurant funds, not revenue; commissions
     * are fees already included in accrued fees, so neither is to be added to accrual figures. Default period: this month.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function restaurantWalletPeriodSummary(Business $business, array $filters = []): array
    {
        $timezone = config('app.timezone', 'UTC');
        $start = ! empty($filters['period_start']) ? Carbon::parse($filters['period_start'])->utc() : Carbon::now($timezone)->startOfMonth()->utc();
        $end = ! empty($filters['period_end']) ? Carbon::parse($filters['period_end'])->utc() : $start->copy()->addMonth();
        ['net_topups_minor' => $netTopUps, 'net_commissions_minor' => $netCommissions] = $this->walletLedgerNets($start, $end, (string) $business->id);

        return [
            'business_id' => (string) $business->id,
            'period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'semantics' => '[start,end)'],
            'currency' => WalletService::CURRENCY,
            'net_topups_received' => $this->money($netTopUps, WalletService::CURRENCY),
            // Net of commission refunds (D6): a refund posted in the period is deducted here, in that period.
            'net_commissions_collected' => $this->money($netCommissions, WalletService::CURRENCY),
        ];
    }

    /**
     * Net wallet ledger flows posted in [start,end), for every wallet or only one restaurant's.
     *  - net top-ups: top-up credits minus reversals of top-up credits.
     *  - net commissions: order debits minus reversals of order debits.
     * A reversal row is dated by its own posting time; the row it undoes tells which flow it belongs to.
     *
     *  - commission refunds: the reversals of order debits on their own (SuperAdmin commission refunds, D6).
     *
     * @return array{net_topups_minor: int, net_commissions_minor: int, commission_refunds_minor: int}
     */
    private function walletLedgerNets(Carbon $start, Carbon $end, ?string $businessId = null): array
    {
        $inPeriod = fn (string $column) => fn ($query) => $query->where($column, '>=', $start)->where($column, '<', $end);

        $sumLedger = fn (string $type, string $sourceType): int => (int) WalletTransaction::withoutGlobalScopes()
            ->when($businessId !== null, fn ($query) => $query->where('business_id', $businessId))
            ->where('type', $type)->where('source_type', $sourceType)
            ->where($inPeriod('created_at'))->sum('amount_minor');

        $sumReversals = fn (string $originalType, string $sourceType): int => (int) DB::table('wallet_transactions as r')
            ->join('wallet_transactions as o', 'o.id', '=', 'r.reverses_transaction_id')
            ->when($businessId !== null, fn ($query) => $query->where('r.business_id', $businessId)->where('o.business_id', $businessId))
            ->where('r.type', WalletTransaction::TYPE_REVERSAL)->where('o.type', $originalType)->where('o.source_type', $sourceType)
            ->where($inPeriod('r.created_at'))->sum('r.amount_minor');

        $commissionRefunds = $sumReversals(WalletTransaction::TYPE_DEBIT, WalletService::SOURCE_ORDER);

        return [
            'net_topups_minor' => $sumLedger(WalletTransaction::TYPE_CREDIT, WalletService::SOURCE_TOPUP)
                - $sumReversals(WalletTransaction::TYPE_CREDIT, WalletService::SOURCE_TOPUP),
            'net_commissions_minor' => $sumLedger(WalletTransaction::TYPE_DEBIT, WalletService::SOURCE_ORDER) - $commissionRefunds,
            'commission_refunds_minor' => $commissionRefunds,
        ];
    }

    /** @param array<string, mixed> $filters */
    public function businesses(array $filters = []): LengthAwarePaginator
    {
        $timezone = config('app.timezone', 'UTC');
        $startUtc = ! empty($filters['period_start']) ? Carbon::parse($filters['period_start'], $timezone)->utc() : null;
        $endUtc = ! empty($filters['period_end']) ? Carbon::parse($filters['period_end'], $timezone)->utc() : null;

        $entryPeriod = function ($query) use ($startUtc, $endUtc): void {
            if ($startUtc !== null) {
                $query->whereHas('order', fn ($order) => $order->where('completed_at', '>=', $startUtc));
            }
            if ($endUtc !== null) {
                $query->whereHas('order', fn ($order) => $order->where('completed_at', '<', $endUtc));
            }
        };
        $statementPeriod = function ($query) use ($startUtc, $endUtc): void {
            if ($startUtc !== null) {
                $query->where('period_start', '>=', $startUtc);
            }
            if ($endUtc !== null) {
                $query->where('period_end', '<=', $endUtc);
            }
        };
        $query = Business::query()
            ->with(['commercialPricingVersions' => fn ($q) => $q->where('effective_from', '<=', now())->where(fn ($p) => $p->whereNull('effective_until')->orWhere('effective_until', '>', now()))])
            ->withCount(['commercialBillingEntries as billable_orders_count' => fn ($q) => $entryPeriod($q->where('billing_status', OrderBillingEntry::STATUS_CHARGED))])
            ->withSum(['commercialBillingEntries as eligible_value_sum' => fn ($q) => $entryPeriod($q->where('billing_status', OrderBillingEntry::STATUS_CHARGED))], 'eligible_value_minor')
            ->withSum(['commercialBillingEntries as accrued_fee_sum' => fn ($q) => $entryPeriod($q->where('billing_status', OrderBillingEntry::STATUS_CHARGED))], 'fee_amount_minor')
            ->withSum(['commercialStatements as outstanding_sum' => $statementPeriod], 'outstanding_minor')
            ->withSum(['commercialStatements as collected_sum' => $statementPeriod], 'settled_minor')
            ->withSum(['commercialStatements as finalized_payable_sum' => fn ($q) => $statementPeriod($q->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED))], 'final_payable_minor')
            ->withSum(['commercialStatements as open_charges_sum' => fn ($q) => $statementPeriod($q->where('statement_status', BusinessBillingStatement::STATUS_OPEN))], 'final_payable_minor')
            ->withSum(['commercialStatements as receivables_amount_due_sum' => function ($q): void {
                $q->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                    ->where('outstanding_minor', '>', 0);
            }], 'outstanding_minor')
            ->withCount(['commercialStatements as receivables_outstanding_count' => function ($q): void {
                $q->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                    ->where('outstanding_minor', '>', 0);
            }])
            ->withSum(['commercialStatements as receivables_overdue_sum' => function ($q): void {
                $q->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                    ->where('outstanding_minor', '>', 0)
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now());
            }], 'outstanding_minor')
            ->withCount(['commercialStatements as receivables_overdue_count' => function ($q): void {
                $q->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                    ->where('outstanding_minor', '>', 0)
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now());
            }]);
        if (! empty($filters['search'])) {
            $term = LikeSearch::contains(strtolower($filters['search']));
            $query->where(fn ($q) => $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(slug) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(phone) LIKE ? ESCAPE '!'", [$term]));
        }
        if (! empty($filters['billing_status'])) {
            $query->where('commercial_billing_status', $filters['billing_status']);
        }
        if (($filters['pricing'] ?? null) === 'configured') {
            $query->whereHas('commercialPricingVersions');
        }
        if (($filters['pricing'] ?? null) === 'missing') {
            $query->whereDoesntHave('commercialPricingVersions');
        }
        if (! empty($filters['outstanding_only'])) {
            $query->whereHas('commercialStatements', function ($q) use ($statementPeriod) {
                $statementPeriod($q);
                $q->where('outstanding_minor', '>', 0);
            });
        }
        if (! empty($filters['amount_due_only'])) {
            $query->whereHas('commercialStatements', function ($q): void {
                $q->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                    ->where('outstanding_minor', '>', 0);
            });
        }
        if (! empty($filters['overdue_only'])) {
            $query->whereHas('commercialStatements', function ($q): void {
                $q->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
                    ->where('outstanding_minor', '>', 0)
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now());
            });
        }
        if (isset($filters['rate_min']) || isset($filters['rate_max'])) {
            $query->whereHas('commercialPricingVersions', function ($q) use ($filters) {
                $q->where('effective_from', '<=', now())->where(fn ($p) => $p->whereNull('effective_until')->orWhere('effective_until', '>', now()));
                if (isset($filters['rate_min'])) {
                    $q->where('rate_basis_points', '>=', $filters['rate_min']);
                }
                if (isset($filters['rate_max'])) {
                    $q->where('rate_basis_points', '<=', $filters['rate_max']);
                }
            });
        }
        $sortMap = [
            'name' => 'name',
            'accrued_fee' => 'accrued_fee_sum',
            'outstanding' => 'outstanding_sum',
            'amount_due' => 'receivables_amount_due_sum',
            'overdue' => 'receivables_overdue_sum',
            'billable_orders' => 'billable_orders_count',
            'eligible_value' => 'eligible_value_sum',
        ];
        $sort = $sortMap[$filters['sort'] ?? 'name'] ?? 'name';
        $direction = strtolower((string) ($filters['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        if ($sort === 'name') {
            $query->orderBy('name', $direction);
        } else {
            // A business with no matching rows has a NULL sum, which means zero. PostgreSQL sorts NULL as the LARGEST value
            // (SQLite as the smallest), so say it explicitly: NULL (zero) is the smallest, on both. $sort comes from the map above.
            $query->orderByRaw($query->getQuery()->getGrammar()->wrap($sort).' '.$direction.' nulls '.($direction === 'desc' ? 'last' : 'first'))
                ->orderBy('name');
        }
        $paginator = $query->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));
        $paginator->setCollection($paginator->getCollection()->map(fn (Business $business): array => $this->businessSummary($business)));

        return $paginator;
    }

    public function business(Business $business): array
    {
        $now = Carbon::now($business->timezone ?: config('app.timezone', 'UTC'));
        $currentPricing = app(CommercialPricingVersionService::class)->resolve($business->id, $now);

        $accountLimit = $this->exposureService->getAccountLimitPayload($business);

        return [
            'business' => ['id' => $business->id, 'name' => $business->name, 'slug' => $business->slug, 'currency' => $business->currency],
            'billing_status' => $business->commercial_billing_status ?? 'active',
            'account_limit' => $accountLimit,
            'restriction' => $accountLimit['restriction'],
            'overview' => $this->read->overview($business),
            'current_pricing_version' => $this->formatPricingVersion($currentPricing),
            'pricing_versions' => $this->pricingVersions($business),
        ];
    }

    public function formatPricingVersion(?BusinessBillingPricingVersion $version): ?array
    {
        if ($version === null) {
            return null;
        }

        return [
            'id' => $version->id,
            'version' => (int) $version->version,
            'billing_model' => $version->billing_model,
            'rate_basis_points' => (int) $version->rate_basis_points,
            'percent' => $this->percent((int) $version->rate_basis_points),
            'minimum_fee_minor' => $version->minimum_fee_minor,
            'maximum_fee_minor' => $version->maximum_fee_minor,
            'billable_sources' => $version->billable_sources,
            'eligible_value_components' => $version->eligible_value_components,
            'discount_treatment' => $version->discount_treatment,
            'charge_trigger' => $version->charge_trigger,
            'billing_cycle' => $version->billing_cycle,
            'currency' => $version->currency,
            'effective_from' => $version->effective_from?->toIso8601String(),
            'effective_until' => $version->effective_until?->toIso8601String(),
            'created_by' => $version->created_by,
            'created_at' => $version->created_at?->toIso8601String(),
            'used' => $version->billingEntries()->exists(),
        ];
    }

    public function pricingVersions(Business $business): Collection
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->orderByDesc('version')
            ->get()
            ->map(fn (BusinessBillingPricingVersion $version): array => $this->formatPricingVersion($version));
    }

    public function orders(Business $business, array $filters = []): LengthAwarePaginator
    {
        return $this->read->orders($business, $filters);
    }

    /** @return array<string, mixed> */
    public function order(Business $business, string $entryId): array
    {
        return $this->read->order($business, $entryId);
    }

    public function statements(Business $business, array $filters = []): LengthAwarePaginator
    {
        return $this->read->statements($business, $filters);
    }

    /** @param array<string, mixed> $filters */
    public function allStatements(array $filters = []): LengthAwarePaginator
    {
        $query = BusinessBillingStatement::withoutGlobalScopes()->with('business');
        if (! empty($filters['business_id'])) {
            $query->where('business_id', $filters['business_id']);
        }
        $this->applyStatementFilters($query, $filters);
        $page = $query->orderByDesc('period_start')->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));
        $page->setCollection($page->getCollection()->map(fn (BusinessBillingStatement $statement): array => [
            'id' => $statement->id, 'statement_number' => $statement->statement_number,
            'business' => ['id' => $statement->business?->id, 'name' => $statement->business?->name],
            'period' => ['start' => $statement->period_start?->toIso8601String(), 'end' => $statement->period_end?->toIso8601String()],
            'statement_status' => $statement->statement_status, 'collection_status' => $statement->collection_status,
            'billable_orders' => (int) $statement->billable_orders, 'included_order_count' => (int) $statement->billable_orders,
            'due_at' => $statement->due_at?->toIso8601String(),
            'final_payable' => $this->money((int) $statement->final_payable_minor, $statement->currency),
            'outstanding' => $this->money((int) $statement->outstanding_minor, $statement->currency),
        ]));

        return $page;
    }

    public function statement(Business $business, string $statementId): array
    {
        $statement = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->whereKey($statementId)->firstOrFail();
        $row = $this->read->statement($business, $statementId);
        $row['collections'] = CommercialBillingCollection::withoutGlobalScopes()->where('business_billing_statement_id', $statement->id)->orderBy('created_at')->get()->map(fn (CommercialBillingCollection $collection): array => [
            'id' => $collection->id,
            'amount' => $this->money((int) $collection->amount_minor, $collection->currency),
            'status' => $collection->status,
            'reference' => $collection->reference,
            'notes' => $collection->notes,
            'collected_at' => $collection->collected_at?->toIso8601String(),
            'recorded_by_id' => $collection->recorded_by_id,
            'reversal_of_id' => $collection->reversal_of_id,
        ])->values();
        $row['adjustment_history'] = BillingAdjustment::withoutGlobalScopes()->where('business_billing_statement_id', $statement->id)->orderBy('created_at')->get()->map(fn (BillingAdjustment $adjustment): array => [
            'id' => $adjustment->id,
            'type' => $adjustment->adjustment_type,
            'amount' => $this->money((int) $adjustment->amount_minor, $adjustment->currency),
            'reason' => $adjustment->reason,
            'reference' => $adjustment->reference,
            'created_at' => $adjustment->created_at?->toIso8601String(),
            'reversal_of_id' => $adjustment->reversal_of_id,
        ])->values();

        return $row;
    }

    public function adjustments(Business $business, int $perPage = 20): LengthAwarePaginator
    {
        $paginator = BillingAdjustment::withoutGlobalScopes()->where('business_id', $business->id)->latest()->paginate(min(100, max(1, $perPage)));
        $paginator->setCollection($paginator->getCollection()->map(fn (BillingAdjustment $adjustment): array => [
            'id' => $adjustment->id,
            'statement_id' => $adjustment->business_billing_statement_id,
            'order_billing_entry_id' => $adjustment->order_billing_entry_id,
            'type' => $adjustment->adjustment_type,
            'amount' => $this->money((int) $adjustment->amount_minor, $adjustment->currency),
            'reason' => $adjustment->reason,
            'reference' => $adjustment->reference,
            'recorded_by_id' => $adjustment->recorded_by_id,
            'created_at' => $adjustment->created_at?->toIso8601String(),
            'reversal_of_id' => $adjustment->reversal_of_id,
        ]));

        return $paginator;
    }

    public function audit(Business $business, int $perPage = 30): LengthAwarePaginator
    {
        $paginator = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->latest()->paginate(min(100, max(1, $perPage)));
        $actorIds = $paginator->getCollection()->where('actor_type', 'user')->pluck('actor_id')->filter()->unique();
        $actors = User::query()->whereIn('id', $actorIds)->get(['id', 'name', 'email'])->keyBy(fn (User $user) => (string) $user->id);
        $paginator->setCollection($paginator->getCollection()->map(fn (CommercialAuditRecord $record): array => [
            'id' => $record->id, 'action' => $record->action, 'actor_id' => $record->actor_id,
            'actor' => $actors->has((string) $record->actor_id) ? ['name' => $actors[(string) $record->actor_id]->name, 'email' => $actors[(string) $record->actor_id]->email] : null,
            'reason' => $record->reason, 'reference' => $record->reference, 'auditable_id' => $record->auditable_id,
            'before' => $record->old_values, 'after' => $record->new_values,
            'created_at' => $record->created_at?->toIso8601String(),
        ]));

        return $paginator;
    }

    private function businessSummary(Business $business): array
    {
        return [
            'id' => $business->id, 'name' => $business->name, 'slug' => $business->slug,
            'billing_status' => $business->commercial_billing_status ?? 'active',
            'current_rate' => $this->currentRate($business),
            'billable_orders' => (int) ($business->billable_orders_count ?? 0),
            'eligible_order_value' => $this->money((int) ($business->eligible_value_sum ?? 0), $business->currency),
            'accrued_gross_fee' => $this->money((int) ($business->accrued_fee_sum ?? 0), $business->currency),
            'estimated_open_charges' => $this->money((int) ($business->open_charges_sum ?? 0), $business->currency),
            'finalized_payable' => $this->money((int) ($business->finalized_payable_sum ?? 0), $business->currency),
            'collected' => $this->money((int) ($business->collected_sum ?? 0), $business->currency),
            'outstanding' => $this->money((int) ($business->outstanding_sum ?? 0), $business->currency),
            'receivables' => [
                'amount_due' => $this->money((int) ($business->receivables_amount_due_sum ?? 0), $business->currency),
                'overdue' => $this->money((int) ($business->receivables_overdue_sum ?? 0), $business->currency),
                'outstanding_statement_count' => (int) ($business->receivables_outstanding_count ?? 0),
                'overdue_statement_count' => (int) ($business->receivables_overdue_count ?? 0),
            ],
        ];
    }

    private function currentRate(Business $business): ?array
    {
        $version = $business->relationLoaded('commercialPricingVersions') ? $business->commercialPricingVersions->sortByDesc('version')->first() : app(CommercialPricingVersionService::class)->resolve($business->id, Carbon::now($business->timezone ?: config('app.timezone', 'UTC')));

        return $version ? ['version' => $version->version, 'basis_points' => $version->rate_basis_points, 'percent' => $this->percent((int) $version->rate_basis_points)] : null;
    }

    private function money(int $minor, ?string $currency = 'PKR'): array
    {
        $currency = strtoupper($currency ?: 'PKR');

        return ['minor' => $minor, 'formatted' => ($minor < 0 ? '-' : '').($currency === 'PKR' ? 'Rs. ' : $currency.' ').CommercialMoney::decimal(abs($minor)), 'currency' => $currency];
    }

    private function percent(int $basisPoints): string
    {
        return intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT).'%';
    }

    private function applyStatementFilters($query, array $filters): void
    {
        if (! empty($filters['search'])) {
            $query->whereRaw("LOWER(statement_number) LIKE ? ESCAPE '!'", [LikeSearch::contains(strtolower($filters['search']))]);
        }
        if (! empty($filters['status'])) {
            $query->where('statement_status', $filters['status']);
        }
        if (! empty($filters['collection_status'])) {
            $query->where('collection_status', $filters['collection_status']);
        }
        if (! empty($filters['period_start'])) {
            $query->where('period_start', '>=', Carbon::parse($filters['period_start'])->utc());
        }
        if (! empty($filters['period_end'])) {
            $query->where('period_end', '<=', Carbon::parse($filters['period_end'])->utc());
        }
        if (! empty($filters['outstanding_only'])) {
            $query->where('outstanding_minor', '>', 0);
        }
    }
}
