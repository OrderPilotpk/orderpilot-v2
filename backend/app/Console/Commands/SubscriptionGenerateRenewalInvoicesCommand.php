<?php

namespace App\Console\Commands;

use App\Domain\SubscriptionBilling\CalendarBillingAnchor;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class SubscriptionGenerateRenewalInvoicesCommand extends Command
{
    protected $signature = 'subscription:generate-renewal-invoices {--limit=500 : Maximum subscriptions to evaluate}';

    protected $description = 'Issue idempotent Monthly renewal invoices in the five-day advance window.';

    public function handle(SubscriptionInvoiceService $invoices, CalendarBillingAnchor $anchor): int
    {
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $processed = 0;
        $issued = 0;
        $now = CarbonImmutable::now();
        BusinessSubscription::query()->whereIn('status', ['trialing', 'active', 'grace_period', 'suspended'])->orderBy('id')->chunkById(100, function ($subscriptions) use ($invoices, $anchor, $limit, $now, &$processed, &$issued): bool {
            foreach ($subscriptions as $subscription) {
                if ($processed >= $limit) {
                    return false;
                }
                $processed++;
                try {
                    if ($subscription->current_period_end === null || $now->lessThan(CarbonImmutable::instance($subscription->current_period_end)->subDays(5))) {
                        continue;
                    }
                    $business = $subscription->business()->firstOrFail();
                    $end = $anchor->nextBoundary(CarbonImmutable::instance($subscription->current_period_end), (int) $subscription->billing_anchor_day, $business->timezone ?: 'UTC');
                    $invoices->issueRenewal($subscription, $now, $end);
                    $issued++;
                } catch (\Throwable $exception) {
                    Log::warning('Monthly renewal invoice issue failed.', ['subscription_id' => $subscription->id, 'exception' => $exception->getMessage()]);
                    $this->warn("Failed {$subscription->id}");
                }
            }

            return $processed < $limit;
        });
        $this->info("Monthly renewal invoices processed={$processed}, issued_or_reused={$issued}.");

        return self::SUCCESS;
    }
}
