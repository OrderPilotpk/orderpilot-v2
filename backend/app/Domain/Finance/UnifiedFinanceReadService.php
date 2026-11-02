<?php

namespace App\Domain\Finance;

use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessSubscription;
use App\Models\CommercialPayment;
use App\Models\OrderBillingEntry;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class UnifiedFinanceReadService
{
    /** @param array<string, mixed> $filters */
    public function overview(array $filters = []): array
    {
        $timezone = config('app.timezone', 'UTC');
        $now = CarbonImmutable::now($timezone)->utc();
        $start = ! empty($filters['period_start']) ? CarbonImmutable::parse($filters['period_start'], $timezone)->utc() : $now->startOfMonth();
        $end = ! empty($filters['period_end']) ? CarbonImmutable::parse($filters['period_end'], $timezone)->utc() : $start->addMonth();
        $model = $filters['model'] ?? 'all';
        $selectedCurrency = ! empty($filters['currency']) ? strtoupper(trim((string) $filters['currency'])) : 'PKR';
        $businessId = ! empty($filters['business_id']) ? (string) $filters['business_id'] : null;

        // ------------------------------------------------------------------
        // PPO LEDGER PROJECTIONS
        // ------------------------------------------------------------------
        $ppoStatements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('period_start', '>=', $start)
            ->where('period_end', '<=', $end)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId));

        $ppoFinalized = (clone $ppoStatements)->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED);

        // All-time valid finalized PPO statements with outstanding balance (as-of balance)
        $ppoFinalizedWithOutstanding = BusinessBillingStatement::withoutGlobalScopes()
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->where('outstanding_minor', '>', 0)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId));

        $ppoOverdueQuery = (clone $ppoFinalizedWithOutstanding)
            ->whereNotNull('due_at')
            ->where('due_at', '<', $now);

        // PPO Accrued fees (Unfinalized order-ledger accrual - NEVER added to Finalized Billed)
        $chargedEntries = OrderBillingEntry::withoutGlobalScopes()
            ->whereHas('order', function ($query) use ($start, $end, $businessId): void {
                $query->where('completed_at', '>=', $start)->where('completed_at', '<', $end)
                    ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId));
            })
            ->where('billing_status', OrderBillingEntry::STATUS_CHARGED);

        $ppoAccruedGrossFeeMinor = (int) (clone $chargedEntries)->sum('fee_amount_minor');
        $ppoBillableOrdersCount = (int) (clone $chargedEntries)->count();
        $ppoEligibleSalesMinor = (int) (clone $chargedEntries)->sum('eligible_value_minor');

        $ppoPendingPaymentsCount = CommercialPayment::withoutGlobalScopes()
            ->where('status', 'pending_verification')
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->count();

        $activeBilledPpoBusinesses = Business::query()
            ->where('commercial_billing_status', 'active')
            ->whereHas('commercialPricingVersions')
            ->when($businessId !== null, fn ($q) => $q->where('id', $businessId))
            ->count();

        // ------------------------------------------------------------------
        // MONTHLY SUBSCRIPTION LEDGER PROJECTIONS
        // ------------------------------------------------------------------
        $monthlyInvoicesInPeriod = SubscriptionInvoice::query()
            ->where('invoice_status', 'finalized')
            ->where(function ($query) use ($start, $end): void {
                $query->where(function ($q) use ($start, $end): void {
                    $q->whereNotNull('finalized_at')->where('finalized_at', '>=', $start)->where('finalized_at', '<', $end);
                })->orWhere(function ($q) use ($start, $end): void {
                    $q->whereNull('finalized_at')->whereNotNull('issued_at')->where('issued_at', '>=', $start)->where('issued_at', '<', $end);
                });
            })
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId));

        // Monthly collections in period: verified payments minus reversals
        $monthlyVerifiedPaymentsInPeriod = SubscriptionPayment::query()
            ->where('status', SubscriptionPayment::STATUS_VERIFIED)
            ->where('verified_at', '>=', $start)
            ->where('verified_at', '<', $end)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId));

        $monthlyReversedPaymentsInPeriod = SubscriptionPayment::query()
            ->where('status', SubscriptionPayment::STATUS_REVERSED)
            ->where('reversed_at', '>=', $start)
            ->where('reversed_at', '<', $end)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId));

        // All-time Monthly Receivables (excludes void and superseded) (as-of balance)
        $monthlyFinalizedWithOutstanding = SubscriptionInvoice::query()
            ->where('invoice_status', 'finalized')
            ->where('outstanding_minor', '>', 0)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId));

        // Overdue Monthly Receivables: finalized, outstanding > 0, past due date
        $monthlyOverdueQuery = (clone $monthlyFinalizedWithOutstanding)
            ->whereNotNull('due_at')
            ->where('due_at', '<', $now);

        // Subscription lifecycle
        $monthlyBusinessIds = BusinessBillingContract::withoutGlobalScopes()
            ->where('billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION)
            ->where('effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $now))
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->pluck('business_id');

        $subscriptions = BusinessSubscription::query()
            ->whereNotNull('current_guard')
            ->whereIn('business_id', $monthlyBusinessIds)
            ->with('planVersion')
            ->get();

        $statusCounts = $subscriptions->groupBy('status')->map->count()->all();
        $activePaidSubscriptions = (int) ($statusCounts['active'] ?? 0);
        $monthlyRunRateMinor = (int) $subscriptions->where('status', 'active')->sum(fn ($s) => $s->planVersion?->price_minor ?? 0);
        $monthlyPendingPaymentsCount = SubscriptionPayment::query()
            ->where('status', SubscriptionPayment::STATUS_PENDING)
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->count();

        // ------------------------------------------------------------------
        // MULTI-CURRENCY COMPUTATION ENGINE (V3 Section 8.1 & 8.2)
        // Computes authoritative KPIs isolated per currency. Currencies are NEVER combined.
        // ------------------------------------------------------------------
        $computeCurrencyBundle = function (string $cur) use (
            $model,
            $ppoFinalized,
            $ppoStatements,
            $ppoFinalizedWithOutstanding,
            $ppoOverdueQuery,
            $monthlyInvoicesInPeriod,
            $monthlyVerifiedPaymentsInPeriod,
            $monthlyReversedPaymentsInPeriod,
            $monthlyFinalizedWithOutstanding,
            $monthlyOverdueQuery
        ): array {
            $ppoBilled = (int) (clone $ppoFinalized)->where('currency', $cur)->sum('final_payable_minor');
            $ppoCollected = (int) (clone $ppoStatements)->where('currency', $cur)->sum('settled_minor');
            $ppoDue = (int) (clone $ppoFinalizedWithOutstanding)->where('currency', $cur)->sum('outstanding_minor');
            $ppoDueCount = (int) (clone $ppoFinalizedWithOutstanding)->where('currency', $cur)->count();
            $ppoOverdue = (int) (clone $ppoOverdueQuery)->where('currency', $cur)->sum('outstanding_minor');
            $ppoOverdueCount = (int) (clone $ppoOverdueQuery)->where('currency', $cur)->count();

            $monthlyBilled = (int) (clone $monthlyInvoicesInPeriod)->where('currency', $cur)->sum('final_payable_minor');
            $monthlyBilledCount = (int) (clone $monthlyInvoicesInPeriod)->where('currency', $cur)->count();
            $monthlyVerified = (int) (clone $monthlyVerifiedPaymentsInPeriod)->where('currency', $cur)->sum('amount_minor');
            $monthlyReversed = (int) (clone $monthlyReversedPaymentsInPeriod)->where('currency', $cur)->sum('amount_minor');
            $monthlyCollected = max(0, $monthlyVerified - $monthlyReversed);
            $monthlyDue = (int) (clone $monthlyFinalizedWithOutstanding)->where('currency', $cur)->sum('outstanding_minor');
            $monthlyDueCount = (int) (clone $monthlyFinalizedWithOutstanding)->where('currency', $cur)->count();
            $monthlyOverdue = (int) (clone $monthlyOverdueQuery)->where('currency', $cur)->sum('outstanding_minor');
            $monthlyOverdueCount = (int) (clone $monthlyOverdueQuery)->where('currency', $cur)->count();

            $totalBilled = $model === 'ppo' ? $ppoBilled : ($model === 'monthly' ? $monthlyBilled : $ppoBilled + $monthlyBilled);
            $totalCollected = $model === 'ppo' ? $ppoCollected : ($model === 'monthly' ? $monthlyCollected : $ppoCollected + $monthlyCollected);
            $totalDue = $model === 'ppo' ? $ppoDue : ($model === 'monthly' ? $monthlyDue : $ppoDue + $monthlyDue);
            $totalOverdue = $model === 'ppo' ? $ppoOverdue : ($model === 'monthly' ? $monthlyOverdue : $ppoOverdue + $monthlyOverdue);
            $dueCount = $model === 'ppo' ? $ppoDueCount : ($model === 'monthly' ? $monthlyDueCount : $ppoDueCount + $monthlyDueCount);
            $overdueCount = $model === 'ppo' ? $ppoOverdueCount : ($model === 'monthly' ? $monthlyOverdueCount : $ppoOverdueCount + $monthlyOverdueCount);

            return [
                'currency' => $cur,
                'finalized_billed' => [
                    'minor' => $totalBilled,
                    'formatted' => $this->money($totalBilled, $cur),
                    'date_basis' => 'statement_invoice_period',
                    'accounting_type' => 'period_activity',
                    'breakdown' => [
                        'ppo_minor' => $ppoBilled,
                        'ppo_formatted' => $this->money($ppoBilled, $cur),
                        'monthly_minor' => $monthlyBilled,
                        'monthly_formatted' => $this->money($monthlyBilled, $cur),
                        'monthly_invoices_count' => $monthlyBilledCount,
                    ],
                ],
                'verified_collected' => [
                    'minor' => $totalCollected,
                    'formatted' => $this->money($totalCollected, $cur),
                    'date_basis' => 'verified_at',
                    'accounting_type' => 'period_activity',
                    'breakdown' => [
                        'ppo_minor' => $ppoCollected,
                        'ppo_formatted' => $this->money($ppoCollected, $cur),
                        'monthly_minor' => $monthlyCollected,
                        'monthly_formatted' => $this->money($monthlyCollected, $cur),
                    ],
                ],
                'outstanding' => [
                    'minor' => $totalDue,
                    'formatted' => $this->money($totalDue, $cur),
                    'count' => $dueCount,
                    'items_count' => $dueCount,
                    'date_basis' => 'current_balance',
                    'accounting_type' => 'as_of_balance',
                    'breakdown' => [
                        'ppo_minor' => $ppoDue,
                        'ppo_formatted' => $this->money($ppoDue, $cur),
                        'ppo_items_count' => $ppoDueCount,
                        'monthly_minor' => $monthlyDue,
                        'monthly_formatted' => $this->money($monthlyDue, $cur),
                        'monthly_items_count' => $monthlyDueCount,
                    ],
                ],
                'overdue' => [
                    'minor' => $totalOverdue,
                    'formatted' => $this->money($totalOverdue, $cur),
                    'count' => $overdueCount,
                    'items_count' => $overdueCount,
                    'date_basis' => 'past_due_date',
                    'accounting_type' => 'as_of_balance',
                    'breakdown' => [
                        'ppo_minor' => $ppoOverdue,
                        'ppo_formatted' => $this->money($ppoOverdue, $cur),
                        'ppo_items_count' => $ppoOverdueCount,
                        'monthly_minor' => $monthlyOverdue,
                        'monthly_formatted' => $this->money($monthlyOverdue, $cur),
                        'monthly_items_count' => $monthlyOverdueCount,
                    ],
                ],
                'counts' => [
                    'ppo_due_count' => $ppoDueCount,
                    'ppo_overdue_count' => $ppoOverdueCount,
                    'monthly_due_count' => $monthlyDueCount,
                    'monthly_overdue_count' => $monthlyOverdueCount,
                ],
            ];
        };

        // Discover all currencies present across both ledgers
        $allCurrencies = collect([
            $selectedCurrency,
            'PKR',
        ])->merge(
            (clone $ppoStatements)->pluck('currency')
        )->merge(
            (clone $ppoFinalizedWithOutstanding)->pluck('currency')
        )->merge(
            (clone $monthlyInvoicesInPeriod)->pluck('currency')
        )->merge(
            (clone $monthlyFinalizedWithOutstanding)->pluck('currency')
        )->merge(
            (clone $monthlyVerifiedPaymentsInPeriod)->pluck('currency')
        )->filter()->map(fn ($c) => strtoupper(trim((string) $c)))->unique()->values();

        $byCurrency = [];
        foreach ($allCurrencies as $c) {
            $byCurrency[$c] = $computeCurrencyBundle($c);
        }

        $primaryBundle = $byCurrency[$selectedCurrency] ?? $computeCurrencyBundle($selectedCurrency);

        // Build comprehensive non-PKR summary (never omitted, completely visible)
        $nonPkrSummaries = [];
        foreach ($allCurrencies as $c) {
            if ($c === 'PKR') {
                continue;
            }
            $cBundle = $byCurrency[$c];
            if (
                $cBundle['finalized_billed']['minor'] > 0 ||
                $cBundle['verified_collected']['minor'] > 0 ||
                $cBundle['outstanding']['minor'] > 0 ||
                $cBundle['overdue']['minor'] > 0
            ) {
                $nonPkrSummaries[] = [
                    'currency' => $c,
                    'source' => $model,
                    'billed_minor' => $cBundle['finalized_billed']['minor'],
                    'billed_formatted' => $cBundle['finalized_billed']['formatted'],
                    'collected_minor' => $cBundle['verified_collected']['minor'],
                    'collected_formatted' => $cBundle['verified_collected']['formatted'],
                    'outstanding_minor' => $cBundle['outstanding']['minor'],
                    'outstanding_formatted' => $cBundle['outstanding']['formatted'],
                    'overdue_minor' => $cBundle['overdue']['minor'],
                    'overdue_formatted' => $cBundle['overdue']['formatted'],
                    'invoice_count' => $cBundle['outstanding']['count'],
                    'accounting_notes' => 'Foreign currency ledger isolated; never merged into PKR totals.',
                ];
            }
        }

        $totalPendingCount = $model === 'ppo' ? $ppoPendingPaymentsCount : ($model === 'monthly' ? $monthlyPendingPaymentsCount : $ppoPendingPaymentsCount + $monthlyPendingPaymentsCount);
        $ppoPeriodPayableMinor = (int) (clone $ppoStatements)->where('currency', $selectedCurrency)->sum('final_payable_minor');
        $ppoCollectedMinor = $primaryBundle['verified_collected']['breakdown']['ppo_minor'];

        return [
            'period' => [
                'start' => $start->toIso8601String(),
                'end' => $end->toIso8601String(),
                'semantics' => '[start,end)',
            ],
            'model' => $model,
            'currency' => $selectedCurrency,

            // PRIMARY FINANCIAL KPIS (V3 Section 8.2) - Explicit currency & accounting type
            'finalized_billed' => $primaryBundle['finalized_billed'],
            'verified_collected' => $primaryBundle['verified_collected'],
            'outstanding' => $primaryBundle['outstanding'],
            'overdue' => $primaryBundle['overdue'],

            // MULTI-CURRENCY GROUPING (V3 Section 8.1)
            'by_currency' => $byCurrency,
            'non_pkr_receivables' => $nonPkrSummaries,

            // SEPARATELY LABELLED SECONDARY / OPERATIONAL METRICS (V3 Section 8.2)
            'ppo_accrued_fees' => [
                'minor' => $ppoAccruedGrossFeeMinor,
                'formatted' => $this->money($ppoAccruedGrossFeeMinor, $selectedCurrency),
                'billable_orders' => $ppoBillableOrdersCount,
                'unfinalized_order_count' => $ppoBillableOrdersCount,
                'eligible_order_value_minor' => $ppoEligibleSalesMinor,
                'eligible_sales' => [
                    'minor' => $ppoEligibleSalesMinor,
                    'formatted' => $this->money($ppoEligibleSalesMinor, $selectedCurrency),
                ],
                'note' => 'Unfinalized order fee estimate; never included in Finalized Billed or collected cash.',
            ],
            'monthly_active_paid' => [
                'count' => $activePaidSubscriptions,
                'active_paid_subscriptions' => $activePaidSubscriptions,
                'effective_monthly_businesses' => $monthlyBusinessIds->unique()->count(),
                'current_subscriptions' => array_sum($statusCounts),
                'subscriptions_by_status' => $statusCounts,
                'note' => 'Verified covered subscriptions; operational count, not revenue.',
            ],
            'monthly_run_rate' => [
                'minor' => $monthlyRunRateMinor,
                'formatted' => $this->money($monthlyRunRateMinor, $selectedCurrency),
                'note' => 'Active contracted plan-price operational forecast; not collected revenue.',
            ],

            // OPERATIONAL ATTENTION QUEUE
            'attention_queue' => [
                'total' => $primaryBundle['overdue']['count'] + $totalPendingCount,
                'pending_payments_count' => $totalPendingCount,
                'overdue_invoices_count' => $primaryBundle['counts']['monthly_overdue_count'],
                'overdue_statements_count' => $primaryBundle['counts']['ppo_overdue_count'],
                'overdue_bills' => [
                    'total_count' => $primaryBundle['overdue']['count'],
                    'ppo_count' => $primaryBundle['counts']['ppo_overdue_count'],
                    'monthly_count' => $primaryBundle['counts']['monthly_overdue_count'],
                    'total_minor' => $primaryBundle['overdue']['minor'],
                    'total_formatted' => $primaryBundle['overdue']['formatted'],
                ],
                'pending_claims' => [
                    'total_count' => $totalPendingCount,
                    'ppo_count' => $ppoPendingPaymentsCount,
                    'monthly_count' => $monthlyPendingPaymentsCount,
                ],
            ],

            // PPO SPECIFIC PERIOD CONTEXT
            'ppo_context' => [
                'active_billed_businesses' => $activeBilledPpoBusinesses,
                'period_payable' => [
                    'minor' => $ppoPeriodPayableMinor,
                    'formatted' => $this->money($ppoPeriodPayableMinor, $selectedCurrency),
                ],
                'settlement_rate_pct' => $ppoPeriodPayableMinor > 0 ? min(100, (int) round(($ppoCollectedMinor / $ppoPeriodPayableMinor) * 100)) : 100,
            ],
        ];
    }

    /** @param array<string, mixed> $filters */
    public function payments(array $filters = []): LengthAwarePaginator
    {
        $model = $filters['model'] ?? 'all';
        $status = $filters['status'] ?? 'pending_verification';
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        $ppoQuery = DB::table('commercial_payments')
            ->select([
                'id',
                DB::raw("'pay_per_order' as billing_model"),
                'business_id',
                'amount_minor',
                'currency',
                'payment_method',
                'external_reference',
                'status',
                'submitted_at',
            ]);

        $monthlyQuery = DB::table('subscription_payments')
            ->select([
                'id',
                DB::raw("'monthly_subscription' as billing_model"),
                'business_id',
                'amount_minor',
                'currency',
                'payment_method',
                'external_reference',
                'status',
                'submitted_at',
            ]);

        $applyBaseFilters = function ($query, string $table) use ($filters, $status): void {
            if ($status && $status !== 'all') {
                $query->where("{$table}.status", $status);
            }
            if (! empty($filters['business_id'])) {
                $query->where("{$table}.business_id", $filters['business_id']);
            }
            if (! empty($filters['currency'])) {
                $query->where("{$table}.currency", strtoupper(trim((string) $filters['currency'])));
            }
            if (! empty($filters['payment_method'])) {
                $query->where("{$table}.payment_method", $filters['payment_method']);
            }
            if (! empty($filters['submitted_from'])) {
                $query->where("{$table}.submitted_at", '>=', $filters['submitted_from']);
            }
            if (! empty($filters['submitted_to'])) {
                $query->where("{$table}.submitted_at", '<=', $filters['submitted_to']);
            }
            if (! empty($filters['search'])) {
                $term = '%'.strtolower(trim((string) $filters['search'])).'%';
                $query->where(function ($nested) use ($table, $term): void {
                    $nested->whereRaw("LOWER({$table}.external_reference) LIKE ?", [$term])
                        ->orWhereExists(function ($sub) use ($table, $term): void {
                            $sub->select(DB::raw(1))
                                ->from('businesses')
                                ->whereColumn('businesses.id', "{$table}.business_id")
                                ->whereRaw('LOWER(businesses.name) LIKE ?', [$term]);
                        });
                });
            }
        };

        if ($model === 'pay_per_order' || $model === 'ppo') {
            $applyBaseFilters($ppoQuery, 'commercial_payments');
            $total = $ppoQuery->count();
            // Strictly deterministic sort: submitted_at DESC, id DESC
            $items = $ppoQuery->orderByDesc('submitted_at')->orderByDesc('commercial_payments.id')->offset(($page - 1) * $perPage)->limit($perPage)->get();
        } elseif ($model === 'monthly_subscription' || $model === 'monthly') {
            $applyBaseFilters($monthlyQuery, 'subscription_payments');
            $total = $monthlyQuery->count();
            // Strictly deterministic sort: submitted_at DESC, id DESC
            $items = $monthlyQuery->orderByDesc('submitted_at')->orderByDesc('subscription_payments.id')->offset(($page - 1) * $perPage)->limit($perPage)->get();
        } else {
            // Model 'all': TRUE UNION ALL database query for exact chronological ordering across both ledgers
            $applyBaseFilters($ppoQuery, 'commercial_payments');
            $applyBaseFilters($monthlyQuery, 'subscription_payments');

            $unionQuery = $ppoQuery->unionAll($monthlyQuery);
            $total = DB::query()->fromSub($unionQuery, 'combined_payments')->count();
            // Strictly deterministic sort: submitted_at DESC, billing_model DESC, id DESC
            $items = DB::query()->fromSub($unionQuery, 'combined_payments')
                ->orderByDesc('submitted_at')
                ->orderByDesc('billing_model')
                ->orderByDesc('id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();
        }

        // Hydrate businesses and proof attachments for the page items
        $ppoIds = $items->where('billing_model', 'pay_per_order')->pluck('id')->all();
        $monthlyIds = $items->where('billing_model', 'monthly_subscription')->pluck('id')->all();

        $ppoModels = $ppoIds !== [] ? CommercialPayment::withoutGlobalScopes()->with(['business', 'proof'])->whereIn('id', $ppoIds)->get()->keyBy('id') : collect();
        $monthlyModels = $monthlyIds !== [] ? SubscriptionPayment::query()->with(['business', 'proof'])->whereIn('id', $monthlyIds)->get()->keyBy('id') : collect();

        // Safe projection: never expose internal disk paths, proof storage tokens, or private metadata
        $rows = $items->map(function ($item) use ($ppoModels, $monthlyModels): array {
            $isPpo = $item->billing_model === 'pay_per_order';
            /** @var CommercialPayment|SubscriptionPayment|null $model */
            $model = $isPpo ? $ppoModels->get($item->id) : $monthlyModels->get($item->id);

            return [
                'id' => $item->id,
                'billing_model' => $item->billing_model,
                'amount_minor' => (int) $item->amount_minor,
                'amount_formatted' => $this->money((int) $item->amount_minor, $item->currency),
                'currency' => $item->currency,
                'payment_method' => $item->payment_method,
                'external_reference' => $item->external_reference,
                'status' => $item->status,
                'submitted_at' => $item->submitted_at,
                'has_proof' => $model?->proof !== null,
                'business' => $model?->business ? [
                    'id' => $model->business->id,
                    'name' => $model->business->name,
                    'slug' => $model->business->slug ?? null,
                ] : null,
            ];
        })->values();

        return new ConcreteLengthAwarePaginator($rows, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
        ]);
    }

    private function money(int $minor, string $currency = 'PKR'): string
    {
        $formatted = number_format($minor / 100, $minor % 100 ? 2 : 0);
        return "{$currency} {$formatted}";
    }
}
