<?php

namespace App\Console\Commands;

use App\Domain\Billing\BillingContractResolver;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Models\BusinessBillingContract;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CommercialOrderBillingReconcileCommand extends Command
{
    protected $signature = 'commercial:reconcile-order-billing {--business= : Restrict to a business UUID} {--since= : Explicitly recover completed orders without entries from this timestamp} {--lookback=2160 : Recovery window in hours (default 90 days) for completed orders without billing entry} {--limit=500 : Maximum entries/orders to process per run} {--grace=10 : Minutes a completed order is left to the normal billing job before it is recovered} {--stale=60 : Minutes after which an order still without an entry is reported as an error}';

    protected $description = 'Retry recoverable pending commercial order billing entries and recover every completed order that has no billing entry (oldest first), reporting any that stay unbilled.';

    public function handle(CommercialOrderBillingService $billing, BillingContractResolver $contracts): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $pendingQuery = OrderBillingEntry::withoutGlobalScopes()
            ->join('restaurant_orders', 'restaurant_orders.id', '=', 'order_billing_entries.restaurant_order_id')
            ->where('order_billing_entries.billing_status', OrderBillingEntry::STATUS_PENDING)
            ->where('order_billing_entries.exclusion_reason', 'missing_pricing')
            ->whereNotNull('restaurant_orders.completed_at')
            ->whereExists(fn ($query) => $this->historicalPpoContract($query, 'order_billing_entries.business_id', 'restaurant_orders.completed_at'))
            ->orderBy('order_billing_entries.created_at')
            ->limit($limit);
        if ($this->option('business')) {
            $pendingQuery->where('order_billing_entries.business_id', (string) $this->option('business'));
        }

        $pendingOrderIds = $pendingQuery->pluck('order_billing_entries.restaurant_order_id')->all();

        $since = $this->option('since')
            ? Carbon::parse((string) $this->option('since'))
            : now()->subHours(max(1, (int) ($this->option('lookback') ?? 2160)));

        // Orders that completed a moment ago still belong to the normal billing job. Everything older is
        // recovered oldest first, so a missed job (an outage of days, not hours) is caught up and nothing is
        // silently left behind; a backlog larger than --limit drains over the following runs.
        $grace = now()->subMinutes(max(0, (int) $this->option('grace')));
        $missingOrders = fn () => RestaurantOrder::withoutGlobalScopes()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $since)
            ->where('completed_at', '<=', $grace)
            ->whereDoesntHave('billingEntry')
            ->whereExists(fn ($query) => $this->historicalPpoContract($query, 'restaurant_orders.business_id', 'restaurant_orders.completed_at'))
            ->when($this->option('business'), fn ($q) => $q->where('business_id', (string) $this->option('business')));

        $missingOrderIds = $missingOrders()->orderBy('completed_at')->limit($limit)->pluck('id')->all();

        $orderIds = array_values(array_unique([...$pendingOrderIds, ...$missingOrderIds]));
        $orderIds = array_slice($orderIds, 0, $limit);

        $orders = RestaurantOrder::withoutGlobalScopes()
            ->whereIn('id', $orderIds)
            ->get(['id', 'business_id', 'completed_at'])
            ->keyBy('id');

        $processed = 0;
        $skipped = 0;
        foreach ($orderIds as $orderId) {
            try {
                $order = $orders->get($orderId);
                if ($order === null || $order->completed_at === null
                    || $contracts->resolveForBusinessAt($order->business_id, $order->completed_at)?->billing_model !== BusinessBillingContract::MODEL_PAY_PER_ORDER) {
                    $skipped++;

                    continue;
                }
                $billing->process((string) $orderId);
                $processed++;
            } catch (\Throwable $exception) {
                Log::error('Commercial billing reconciliation failed for pending entry.', [
                    'order_id' => $orderId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->info("Processed {$processed} pending commercial billing entries; skipped {$skipped} outside historical PPO contracts.");

        // Alert: a completed order that still has no entry after the stale window means billing cannot
        // process it (or the backlog is larger than one run). Logged as an error and the command fails, so
        // the scheduler run shows up as failed instead of the fee being lost quietly.
        $staleBefore = now()->subMinutes(max(1, (int) $this->option('stale')));
        $stale = $missingOrders()->where('completed_at', '<=', $staleBefore);
        $staleCount = (clone $stale)->count();
        if ($staleCount > 0) {
            Log::error('Commercial billing: completed orders still have no billing entry.', [
                'count' => $staleCount,
                'stale_after_minutes' => (int) $this->option('stale'),
                'sample_order_ids' => (clone $stale)->orderBy('completed_at')->limit(10)->pluck('id')->all(),
            ]);
            $this->error("{$staleCount} completed order(s) still have no billing entry after {$this->option('stale')} minutes.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function historicalPpoContract($query, string $businessColumn, string $completedAtColumn): void
    {
        $query->selectRaw('1')
            ->from('business_billing_contracts')
            ->whereColumn('business_billing_contracts.business_id', $businessColumn)
            ->where('business_billing_contracts.billing_model', BusinessBillingContract::MODEL_PAY_PER_ORDER)
            ->whereColumn('business_billing_contracts.effective_from', '<=', $completedAtColumn)
            ->where(function ($periodQuery) use ($completedAtColumn): void {
                $periodQuery->whereNull('business_billing_contracts.effective_until')
                    ->orWhereColumn('business_billing_contracts.effective_until', '>', $completedAtColumn);
            });
    }
}
