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
    protected $signature = 'commercial:reconcile-order-billing {--business= : Restrict to a business UUID} {--since= : Explicitly recover completed orders without entries from this timestamp} {--lookback=72 : Bounded recovery window in hours for completed orders without billing entry} {--limit=100 : Maximum entries/orders to process}';

    protected $description = 'Retry recoverable pending commercial order billing entries and recover completed orders without billing entry within a bounded lookback window.';

    public function handle(CommercialOrderBillingService $billing, BillingContractResolver $contracts): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $pendingQuery = OrderBillingEntry::withoutGlobalScopes()
            ->where('billing_status', OrderBillingEntry::STATUS_PENDING)
            ->where('exclusion_reason', 'missing_pricing')
            ->orderBy('created_at')
            ->limit($limit);
        if ($this->option('business')) {
            $pendingQuery->where('business_id', (string) $this->option('business'));
        }

        $pendingOrderIds = $pendingQuery->pluck('restaurant_order_id')->all();

        $since = $this->option('since')
            ? Carbon::parse((string) $this->option('since'))
            : now()->subHours((int) ($this->option('lookback') ?? 72));

        $missingQuery = RestaurantOrder::withoutGlobalScopes()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $since)
            ->whereDoesntHave('billingEntry')
            ->when($this->option('business'), fn ($q) => $q->where('business_id', (string) $this->option('business')))
            ->orderBy('completed_at')
            ->limit($limit);

        $missingOrderIds = $missingQuery->pluck('id')->all();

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

        return self::SUCCESS;
    }
}
