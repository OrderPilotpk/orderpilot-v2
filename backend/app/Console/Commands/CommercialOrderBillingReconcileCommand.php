<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CommercialOrderBillingReconcileCommand extends Command
{
    protected $signature = 'commercial:reconcile-order-billing {--business= : Restrict to a business UUID} {--since= : Explicitly recover completed orders without entries from this timestamp} {--limit=100 : Maximum entries/orders to process}';

    protected $description = 'Retry recoverable pending commercial order billing entries without charging orders that have no billing entry.';

    public function handle(CommercialOrderBillingService $billing): int
    {
        $query = OrderBillingEntry::withoutGlobalScopes()
            ->where('billing_status', OrderBillingEntry::STATUS_PENDING)
            ->where('exclusion_reason', 'missing_pricing')
            ->orderBy('created_at')
            ->limit(max(1, (int) $this->option('limit')));
        if ($this->option('business')) {
            $query->where('business_id', (string) $this->option('business'));
        }

        $orderIds = $query->pluck('restaurant_order_id')->all();
        if ($this->option('since')) {
            $missing = RestaurantOrder::withoutGlobalScopes()
                ->where('status', 'completed')
                ->whereNotNull('completed_at')
                ->where('completed_at', '>=', Carbon::parse((string) $this->option('since')))
                ->whereDoesntHave('billingEntry')
                ->when($this->option('business'), fn ($q) => $q->where('business_id', (string) $this->option('business')))
                ->orderBy('completed_at')
                ->limit(max(1, (int) $this->option('limit')))
                ->pluck('id')
                ->all();
            $orderIds = array_values(array_unique([...$orderIds, ...$missing]));
        }
        $orderIds = array_slice($orderIds, 0, max(1, (int) $this->option('limit')));

        $processed = 0;
        foreach ($orderIds as $orderId) {
            try {
                $billing->process((string) $orderId);
                $processed++;
            } catch (\Throwable $exception) {
                Log::error('Commercial billing reconciliation failed for pending entry.', [
                    'order_id' => $orderId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->info("Processed {$processed} pending commercial billing entries.");
        return self::SUCCESS;
    }
}
