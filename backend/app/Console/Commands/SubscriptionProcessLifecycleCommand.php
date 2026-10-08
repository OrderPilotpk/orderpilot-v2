<?php

namespace App\Console\Commands;

use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Models\BusinessSubscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class SubscriptionProcessLifecycleCommand extends Command
{
    protected $signature = 'subscription:process-lifecycle {--limit=500 : Maximum subscriptions to evaluate}';

    protected $description = 'Evaluate Monthly subscription trial, grace, suspension, recovery, and cancellation transitions.';

    public function handle(SubscriptionLifecycleService $lifecycle): int
    {
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $processed = 0;
        BusinessSubscription::query()->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)->orderBy('id')->chunkById(100, function ($subscriptions) use ($lifecycle, $limit, &$processed): bool {
            foreach ($subscriptions as $subscription) {
                if ($processed >= $limit) {
                    return false;
                }
                try {
                    $lifecycle->evaluate($subscription->id, now());
                    $processed++;
                } catch (\Throwable $exception) {
                    Log::warning('Monthly subscription lifecycle evaluation failed.', ['subscription_id' => $subscription->id, 'exception' => $exception->getMessage()]);
                    $this->warn("Failed {$subscription->id}");
                }
            }

            return $processed < $limit;
        });
        $this->info("Monthly subscription lifecycle processed={$processed}.");

        return self::SUCCESS;
    }
}
