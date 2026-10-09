<?php

namespace App\Console\Commands;

use App\Domain\SubscriptionBilling\CalendarBillingAnchor;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SubscriptionGenerateRenewalInvoicesCommand extends Command
{
    public const CURSOR_KEY = 'subscription:scheduler:renewal-invoices:cursor';
    private const LOCK_KEY = 'subscription:scheduler:renewal-invoices:lock';

    protected $signature = 'subscription:generate-renewal-invoices {--limit=500 : Maximum subscriptions to evaluate}';

    protected $description = 'Issue idempotent Monthly renewal invoices in the five-day advance window.';

    public function handle(SubscriptionInvoiceService $invoices, CalendarBillingAnchor $anchor): int
    {
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $lock = Cache::lock(self::LOCK_KEY, 1800);
        if (! $lock->get()) {
            $this->warn('Monthly renewal invoice generation is already running.');

            return self::SUCCESS;
        }

        try {
            return $this->process($invoices, $anchor, $limit);
        } finally {
            $lock->release();
        }
    }

    private function process(SubscriptionInvoiceService $invoices, CalendarBillingAnchor $anchor, int $limit): int
    {
        $processed = 0;
        $issued = 0;
        $existing = 0;
        $skipped = 0;
        $errors = 0;
        $now = CarbonImmutable::now();
        foreach ($this->nextBatch($limit) as $subscription) {
            $processed++;
            Cache::forever(self::CURSOR_KEY, $subscription->id);
            try {
                if ($subscription->current_period_end === null || $now->lessThan(CarbonImmutable::instance($subscription->current_period_end)->subDays(5)) || $subscription->cancel_at_period_end) {
                    $skipped++;
                    continue;
                }
                $business = $subscription->business()->firstOrFail();
                $start = CarbonImmutable::instance($subscription->current_period_end);
                $end = $anchor->nextBoundary($start, (int) $subscription->billing_anchor_day, $business->timezone ?: 'UTC');
                if ($subscription->invoices()->where('period_start', $start)->where('period_end', $end)->exists()) {
                    $existing++;
                    continue;
                }
                $invoice = $invoices->issueRenewal($subscription, $now, $end);
                $invoice->wasRecentlyCreated ? $issued++ : $existing++;
            } catch (\Throwable $exception) {
                $errors++;
                Log::warning('Monthly renewal invoice issue failed.', ['subscription_id' => $subscription->id, 'exception' => $exception->getMessage()]);
                $this->warn("Failed {$subscription->id}");
            }
        }
        $this->info("Monthly renewal invoices processed={$processed}, issued={$issued}, existing={$existing}, skipped={$skipped}, errors={$errors}.");

        return self::SUCCESS;
    }

    /** @return Collection<int, BusinessSubscription> */
    private function nextBatch(int $limit): Collection
    {
        $cursor = Cache::get(self::CURSOR_KEY);
        $query = fn () => BusinessSubscription::query()
            ->whereIn('status', ['trialing', 'active', 'grace_period', 'suspended'])
            ->orderBy('id');
        $after = $query()
            ->when(is_string($cursor) && $cursor !== '', fn ($builder) => $builder->where('id', '>', $cursor))
            ->limit($limit)
            ->get();
        if ($after->count() >= $limit || ! is_string($cursor) || $cursor === '') {
            return $after;
        }

        $before = $query()->where('id', '<=', $cursor)->limit($limit - $after->count())->get();

        return $after->concat($before);
    }
}
