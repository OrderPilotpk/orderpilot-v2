<?php

namespace App\Domain\CommercialBilling;
use App\Support\LikeSearch;

use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialPaymentAllocation;
use App\Models\CommercialStatementDocument;
use App\Models\OrderBillingEntry;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class CommercialReadService
{
    public function __construct(
        private readonly CommercialPricingVersionService $pricing,
        private readonly CommercialAccountExposureService $exposureService,
    ) {}

    /** @return array<string, mixed> */
    public function overview(Business $business): array
    {
        [$start, $end] = $this->currentPeriod($business);
        $entries = $this->periodEntries($business->id, $start, $end)->get();
        $charged = $entries->where('billing_status', OrderBillingEntry::STATUS_CHARGED);
        $startUtc = $start->copy()->utc();
        $endUtc = $end->copy()->utc();
        $adjustments = (int) BillingAdjustment::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where(function ($query) use ($entries, $startUtc, $endUtc) {
                $query->whereIn('order_billing_entry_id', $entries->pluck('id')->all());
                $query->orWhereHas('statement', fn ($statement) => $statement
                    ->where('statement_status', BusinessBillingStatement::STATUS_OPEN)
                    ->where('period_start', '>=', $startUtc)
                    ->where('period_end', '<=', $endUtc));
            })->sum('amount_minor');
        $gross = (int) $charged->sum(fn (OrderBillingEntry $entry): int => (int) $entry->fee_amount_minor);
        $estimated = max(0, $gross + $adjustments);
        $currentPricing = $this->pricing->resolve($business->id, $end->copy()->subSecond());

        return [
            'period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'label' => $start->format('F Y')],
            'orders_handled' => $entries->count(),
            'eligible_order_value' => $this->money((int) $charged->sum(fn (OrderBillingEntry $entry): int => (int) $entry->eligible_value_minor), $business->currency),
            'current_fee_rate' => $currentPricing ? [
                'configured' => true,
                'basis_points' => (int) $currentPricing->rate_basis_points,
                'percent' => $this->percent((int) $currentPricing->rate_basis_points),
                'effective_from' => $currentPricing->effective_from?->toIso8601String(),
            ] : ['configured' => false, 'basis_points' => null, 'percent' => null, 'effective_from' => null],
            'estimated_charges' => $this->money($estimated, $business->currency),
            // During the free trial nothing is charged, so the rate is not shown; fees start after the trial.
            'free_trial' => $this->freeTrial($business),
            'pricing_explanation' => $business->isTrialActive()
                ? 'You are on a free trial, so OrderPilot charges no fee during it. Pay As You Go pricing starts after your trial ends.'
                : ($currentPricing
                ? 'Pay As You Go — your current OrderPilot fee is '.$this->percent((int) $currentPricing->rate_basis_points).' of eligible completed order value. OrderPilot-managed automation and platform services are included; no separate technical usage charge is added.'
                : 'Pay As You Go pricing is not configured yet. No fee rate or estimated charge is fabricated.'),
            'current_week' => $this->currentWeekSummary($business),
            'receivables' => $this->receivablesSummary($business),
            'account_protection' => $this->exposureService->getAccountProtectionOverview($business),
        ];
    }

    /** @return array{active: bool, ends_at: ?string, days_remaining: ?int} */
    private function freeTrial(Business $business): array
    {
        $active = $business->isTrialActive();
        $endsAt = $business->trial_ends_at;
        $days = null;
        if ($active && $endsAt) {
            // Whole days left, rounded up, so the last partial day still reads "1 day".
            $days = max(1, (int) ceil(now()->diffInSeconds($endsAt, false) / 86400));
        }

        return ['active' => $active, 'ends_at' => $endsAt?->toIso8601String(), 'days_remaining' => $days];
    }

    /** @return array<string, mixed> */
    public function currentWeekSummary(Business $business): array
    {
        [$start, $end] = $this->currentWeekPeriod($business);
        $entries = $this->periodEntries($business->id, $start, $end)->get();
        $charged = $entries->where('billing_status', OrderBillingEntry::STATUS_CHARGED);
        $startUtc = $start->copy()->utc();
        $endUtc = $end->copy()->utc();

        $chargedEntryIds = $charged->pluck('id')->all();

        $adjustments = (int) BillingAdjustment::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where(function ($query) use ($chargedEntryIds, $startUtc, $endUtc) {
                $query->whereIn('order_billing_entry_id', $chargedEntryIds);
                $query->orWhereHas('statement', fn ($statement) => $statement
                    ->where('statement_status', BusinessBillingStatement::STATUS_OPEN)
                    ->where('period_start', '>=', $startUtc)
                    ->where('period_end', '<=', $endUtc));
            })->sum('amount_minor');

        $billableOrders = $charged->count();
        $billableSalesMinor = (int) $charged->sum(fn (OrderBillingEntry $entry): int => (int) $entry->eligible_value_minor);
        $grossFeeMinor = (int) $charged->sum(fn (OrderBillingEntry $entry): int => (int) $entry->fee_amount_minor);
        $estimatedFeeMinor = max(0, $grossFeeMinor + $adjustments);

        return [
            'period' => [
                'start' => $start->toIso8601String(),
                'end' => $end->toIso8601String(),
                'semantics' => '[start,end)',
            ],
            'billable_orders' => $billableOrders,
            'billable_sales' => $this->money($billableSalesMinor, $business->currency),
            'gross_fee' => $this->money($grossFeeMinor, $business->currency),
            'adjustments' => $this->money($adjustments, $business->currency),
            'estimated_fee' => $this->money($estimatedFeeMinor, $business->currency),
        ];
    }

    /** @return array<string, mixed> */
    public function receivablesSummary(Business $business): array
    {
        $finalizedOutstanding = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('statement_status', BusinessBillingStatement::STATUS_FINALIZED)
            ->where('outstanding_minor', '>', 0)
            ->get();

        $now = Carbon::now();
        $amountDueMinor = (int) $finalizedOutstanding->sum('outstanding_minor');
        $outstandingBillCount = $finalizedOutstanding->count();

        $overdueStatements = $finalizedOutstanding->filter(function (BusinessBillingStatement $statement) use ($now): bool {
            return $statement->due_at !== null && $statement->due_at->lessThan($now);
        });
        $overdueMinor = (int) $overdueStatements->sum('outstanding_minor');
        $overdueBillCount = $overdueStatements->count();

        $nonOverdueStatements = $finalizedOutstanding->filter(function (BusinessBillingStatement $statement) use ($now): bool {
            return $statement->due_at !== null && $statement->due_at->greaterThanOrEqualTo($now);
        });
        $nextDueAt = $nonOverdueStatements->sortBy('due_at')->first()?->due_at?->toIso8601String();

        return [
            'amount_due' => $this->money($amountDueMinor, $business->currency),
            'overdue' => $this->money($overdueMinor, $business->currency),
            'outstanding_bill_count' => $outstandingBillCount,
            'overdue_bill_count' => $overdueBillCount,
            'next_due_at' => $nextDueAt,
        ];
    }

    public function orders(Business $business, array $filters = []): LengthAwarePaginator
    {
        [$defaultStart, $defaultEnd] = $this->currentPeriod($business);
        $start = $this->date($filters['period_start'] ?? null, $defaultStart);
        $end = $this->date($filters['period_end'] ?? null, $defaultEnd);
        $query = $this->periodEntries($business->id, $start, $end)->with(['order.customer', 'order.items']);
        if (! empty($filters['billing_status'])) {
            $query->where('billing_status', $filters['billing_status']);
        }
        if (! empty($filters['source'])) {
            $query->where('source_snapshot', $filters['source']);
        }
        if (! empty($filters['pricing_version_id'])) {
            $query->where('pricing_version_id', $filters['pricing_version_id']);
        }
        if (! empty($filters['search'])) {
            $term = LikeSearch::contains(strtolower($filters['search']));
            $query->where(function ($q) use ($term) {
                $q->whereRaw("LOWER(order_number_snapshot) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('order.customer', fn ($customer) => $customer->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(phone) LIKE ? ESCAPE '!'", [$term]));
            });
        }

        $paginator = $query->orderByDesc('created_at')->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));
        $refunds = $this->commissionRefundsFor((string) $business->id, $paginator->getCollection()->pluck('restaurant_order_id')->all());
        $paginator->setCollection($paginator->getCollection()->map(fn (OrderBillingEntry $entry) => $this->orderRow($entry, false, $refunds[(string) $entry->restaurant_order_id] ?? null)));

        return $paginator;
    }

    /** @return array<string, mixed> */
    public function order(Business $business, string $entryId): array
    {
        $entry = OrderBillingEntry::withoutGlobalScopes()
            ->with(['order.customer', 'order.items'])
            ->where('business_id', $business->id)
            ->whereKey($entryId)
            ->firstOrFail();

        return $this->orderRow($entry, true, $this->commissionRefundsFor((string) $business->id, [(string) $entry->restaurant_order_id])[(string) $entry->restaurant_order_id] ?? null);
    }

    /** @param array<string, mixed> $filters */
    public function statements(Business $business, array $filters = []): LengthAwarePaginator
    {
        $query = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id);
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
            $query->where('period_start', '>=', $filters['period_start']);
        }
        if (! empty($filters['period_end'])) {
            $query->where('period_end', '<=', $filters['period_end']);
        }
        if (! empty($filters['outstanding_only'])) {
            $query->where('outstanding_minor', '>', 0);
        }
        $paginator = $query->orderByDesc('period_start')->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));
        $paginator->setCollection($paginator->getCollection()->map(fn (BusinessBillingStatement $statement) => $this->statementRow($statement)));

        return $paginator;
    }

    /** @return array<string, mixed> */
    public function statement(Business $business, string $statementId): array
    {
        $statement = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereKey($statementId)
            ->firstOrFail();
        $snapshotIds = array_values(array_filter($statement->entry_snapshot ?? [], 'is_string'));
        $entryIds = $statement->statement_status === BusinessBillingStatement::STATUS_FINALIZED
            ? $statement->items()->orderBy('created_at')->pluck('order_billing_entry_id')->all()
            : $snapshotIds;
        $entries = $entryIds === [] ? collect() : OrderBillingEntry::withoutGlobalScopes()
            ->with(['order.customer'])
            ->where('business_id', $business->id)
            ->whereIn('id', $entryIds)
            ->get()
            ->sortBy(function (OrderBillingEntry $entry) use ($entryIds, $snapshotIds): int {
                $snapshotPosition = array_search($entry->id, $snapshotIds, true);

                return $snapshotPosition === false ? (int) array_search($entry->id, $entryIds, true) : $snapshotPosition;
            })
            ->values()
            ->map(fn (OrderBillingEntry $entry) => $this->orderRow($entry));

        $paymentAllocations = CommercialPaymentAllocation::withoutGlobalScopes()
            ->with('payment')
            ->where('business_id', $business->id)
            ->where('business_billing_statement_id', $statement->id)
            ->orderBy('created_at')
            ->get()
            ->map(fn (CommercialPaymentAllocation $allocation): array => [
                'id' => $allocation->id,
                'payment_id' => $allocation->commercial_payment_id,
                'amount' => $this->money((int) $allocation->amount_minor, $statement->currency),
                'payment_status' => $allocation->payment?->status,
                'payment_method' => $allocation->payment?->payment_method,
                'external_reference' => $allocation->payment?->external_reference,
                'verified_at' => $allocation->payment?->verified_at?->toIso8601String(),
                'created_at' => $allocation->created_at?->toIso8601String(),
            ])
            ->values();

        $document = CommercialStatementDocument::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('business_billing_statement_id', $statement->id)
            ->where('document_type', CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF)
            ->first();

        $pdfMeta = $document ? [
            'status' => $document->status,
            'generated_at' => $document->generated_at?->toIso8601String(),
            'available' => $document->status === CommercialStatementDocument::STATUS_READY,
        ] : null;

        return array_merge($this->statementRow($statement), [
            'included_orders' => $entries,
            'payment_allocations' => $paymentAllocations,
            'receiving_accounts_snapshot' => $statement->statement_status === BusinessBillingStatement::STATUS_FINALIZED
                ? $statement->receiving_accounts_snapshot
                : null,
            'pdf' => $pdfMeta,
        ]);
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    public function currentPeriod(Business $business): array
    {
        $now = Carbon::now($business->timezone ?: config('app.timezone', 'UTC'));

        return [$now->copy()->startOfMonth(), $now->copy()->startOfMonth()->addMonth()];
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    public function currentWeekPeriod(Business $business): array
    {
        $now = Carbon::now($business->timezone ?: config('app.timezone', 'UTC'));
        $start = $now->copy()->startOfWeek(CarbonInterface::MONDAY);
        $end = $start->copy()->addWeek();

        return [$start, $end];
    }

    private function periodEntries(string $businessId, CarbonInterface $start, CarbonInterface $end)
    {
        // Convert business-local period boundaries to UTC before binding them to
        // database timestamp columns. SQLite/PostgreSQL drivers may otherwise
        // strip the offset and exclude orders created around a month boundary.
        $startUtc = $start->copy()->utc();
        $endUtc = $end->copy()->utc();

        return OrderBillingEntry::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->whereHas('order', function ($query) use ($businessId, $startUtc, $endUtc) {
                $query->where('business_id', $businessId)
                    ->where('completed_at', '>=', $startUtc)
                    ->where('completed_at', '<', $endUtc);
            });
    }

    /**
     * The SuperAdmin commission refunds (D6) of these orders, derived from the append-only wallet ledger: a `reversal` row of
     * the order's `debit`. The order billing entry is immutable and keeps the gross fee it charged, so a refund is never
     * expressed by changing it; read models show it next to the gross instead. One query for the whole page.
     *
     * @param  list<string|null>  $orderIds
     * @return array<string, array{reversal_transaction_id: string, refunded_minor: int, refunded_at: ?string}>
     */
    private function commissionRefundsFor(string $businessId, array $orderIds): array
    {
        $orderIds = array_values(array_filter(array_map(fn ($id) => $id === null ? null : (string) $id, $orderIds)));
        if ($orderIds === []) {
            return [];
        }

        return DB::table('wallet_transactions as r')
            ->join('wallet_transactions as d', 'd.id', '=', 'r.reverses_transaction_id')
            ->where('r.business_id', $businessId)->where('d.business_id', $businessId)
            ->where('r.type', WalletTransaction::TYPE_REVERSAL)->where('d.type', WalletTransaction::TYPE_DEBIT)
            ->where('d.source_type', WalletService::SOURCE_ORDER)->whereIn('d.source_id', $orderIds)
            ->get(['d.source_id', 'r.id', 'r.amount_minor', 'r.created_at'])
            ->mapWithKeys(fn ($row) => [(string) $row->source_id => [
                'reversal_transaction_id' => (string) $row->id,
                'refunded_minor' => (int) $row->amount_minor,
                'refunded_at' => $row->created_at === null ? null : Carbon::parse($row->created_at)->toIso8601String(),
            ]])->all();
    }

    /**
     * @param  array{reversal_transaction_id: string, refunded_minor: int, refunded_at: ?string}|null  $refund
     * @return array<string, mixed>
     */
    private function orderRow(OrderBillingEntry $entry, bool $detail = false, ?array $refund = null): array
    {
        $order = $entry->order;
        $row = [
            'id' => $entry->id,
            'order_number' => $entry->order_number_snapshot,
            'date' => $order?->completed_at?->toIso8601String() ?? $entry->created_at?->toIso8601String(),
            'source' => $entry->source_snapshot,
            'source_label' => CommercialSourceNormalizer::label($entry->source_snapshot),
            'eligible_value' => $this->money((int) $entry->eligible_value_minor, $entry->currency),
            'applied_rate' => $entry->rate_snapshot_basis_points === null ? null : [
                'basis_points' => (int) $entry->rate_snapshot_basis_points,
                'percent' => $this->percent((int) $entry->rate_snapshot_basis_points),
            ],
            'fee' => $this->money((int) $entry->fee_amount_minor, $entry->currency),
            'billing_status' => $entry->billing_status,
            'exclusion_reason' => $entry->exclusion_reason,
            'currency' => $entry->currency,
            // `fee` and `billing_status` are the immutable gross; a commission refund is shown here and in net_fee.
            'commission_refund' => $refund === null ? null : [
                'refunded' => $this->money($refund['refunded_minor'], $entry->currency),
                'refunded_at' => $refund['refunded_at'],
                'reversal_transaction_id' => $refund['reversal_transaction_id'],
            ],
            'net_fee' => $this->money(max(0, (int) $entry->fee_amount_minor - (int) ($refund['refunded_minor'] ?? 0)), $entry->currency),
        ];
        if (! $detail) {
            return $row;
        }
        $row['order'] = [
            'id' => $order?->id,
            'order_number' => $order?->order_number,
            'customer' => $order?->customer ? [
                'name' => $order->customer->name,
                'phone' => $order->customer->phone,
                'email' => $order->customer->email,
            ] : null,
            'customer_name' => $order?->customer?->name,
            'completed_at' => $order?->completed_at?->toIso8601String(),
            'status' => $order?->status,
            'source' => $order?->source,
            'fulfillment_type' => $order?->fulfillment_type,
            'payment_method' => $order?->payment_method,
            'payment_status' => $order?->payment_status,
            'delivery_address' => $order?->delivery_address,
            'area' => $order?->area,
            'table_number' => $order?->table_number,
            'items' => $order?->items?->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->item_name_snapshot,
                'quantity' => (int) $item->quantity,
                'unit_price' => $this->money(CommercialMoney::toMinor($item->getRawOriginal('unit_price') ?? '0'), $entry->currency),
                'variant_price_adjustment' => $this->money(CommercialMoney::toMinor($item->getRawOriginal('variant_price_adjustment') ?? '0'), $entry->currency),
                'variant' => $item->variant_name_snapshot,
                'add_ons' => $item->add_ons_snapshot,
                'deal' => $item->deal_snapshot,
                'line_total' => $this->money(CommercialMoney::toMinor($item->getRawOriginal('line_total') ?? '0'), $entry->currency),
            ])->values()->all() ?? [],
            'delivery_fee' => $this->money(CommercialMoney::toMinor($order?->getRawOriginal('delivery_fee') ?? '0'), $entry->currency),
            'total' => $this->money((int) $entry->order_value_minor, $entry->currency),
        ];
        $row['calculation'] = $entry->calculation_breakdown;
        $row['commercial'] = [
            'pricing_version_id' => $entry->pricing_version_id,
            'pricing_version' => $entry->pricingVersion?->version,
            'billing_model' => $entry->billing_model_snapshot,
            'order_value' => $this->money((int) $entry->order_value_minor, $entry->currency),
            'eligible_value' => $this->money((int) $entry->eligible_value_minor, $entry->currency),
            'fee' => $this->money((int) $entry->fee_amount_minor, $entry->currency),
            'currency' => $entry->currency,
            'billing_status' => $entry->billing_status,
            'exclusion_reason' => $entry->exclusion_reason,
            'calculated_at' => $entry->calculated_at?->toIso8601String(),
            'finalized_at' => $entry->finalized_at?->toIso8601String(),
        ];

        return $row;
    }

    /** @return array<string, mixed> */
    private function statementRow(BusinessBillingStatement $statement): array
    {
        return [
            'id' => $statement->id,
            'statement_number' => $statement->statement_number,
            'period' => ['start' => $statement->period_start?->toIso8601String(), 'end' => $statement->period_end?->toIso8601String()],
            'billable_orders' => (int) $statement->billable_orders,
            'included_order_count' => (int) $statement->billable_orders,
            'eligible_order_value' => $this->money((int) $statement->eligible_order_value_minor, $statement->currency),
            'gross_fee' => $this->money((int) $statement->gross_fee_minor, $statement->currency),
            'adjustments' => $this->money((int) $statement->adjustments_minor, $statement->currency),
            'final_payable' => $this->money((int) $statement->final_payable_minor, $statement->currency),
            'settled' => $this->money((int) $statement->settled_minor, $statement->currency),
            'outstanding' => $this->money((int) $statement->outstanding_minor, $statement->currency),
            'statement_status' => $statement->statement_status,
            'collection_status' => $statement->collection_status,
            'finalized_at' => $statement->finalized_at?->toIso8601String(),
            'due_at' => $statement->due_at?->toIso8601String(),
            'currency' => $statement->currency,
        ];
    }

    /** @return array{minor: int, formatted: string, currency: string} */
    private function money(int $minor, ?string $currency): array
    {
        $currency = strtoupper($currency ?: 'PKR');
        $negative = $minor < 0;
        $absolute = abs($minor);
        $formatted = CommercialMoney::decimal($absolute);
        $formatted = ($negative ? '-' : '').($currency === 'PKR' ? 'Rs. ' : $currency.' ').$formatted;

        return ['minor' => $minor, 'formatted' => $formatted, 'currency' => $currency];
    }

    private function percent(int $basisPoints): string
    {
        return intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT).'%';
    }

    private function date(?string $value, CarbonInterface $fallback): CarbonInterface
    {
        return $value ? Carbon::parse($value) : $fallback;
    }
}
