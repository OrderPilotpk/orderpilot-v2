<?php

namespace App\Console\Commands;

use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Models\BusinessSubscription;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SubscriptionProcessLifecycleCommand extends Command
{
    public const CURSOR_KEY = 'subscription:scheduler:lifecycle:cursor';
    private const LOCK_KEY = 'subscription:scheduler:lifecycle:lock';

    protected $signature = 'subscription:process-lifecycle {--limit=500 : Maximum subscriptions to evaluate}';

    protected $description = 'Evaluate Monthly subscription trial, grace, suspension, recovery, and cancellation transitions.';

    public function handle(SubscriptionLifecycleService $lifecycle): int
    {
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $lock = Cache::lock(self::LOCK_KEY, 1800);
        if (! $lock->get()) {
            $this->warn('Monthly subscription lifecycle processing is already running.');

            return self::SUCCESS;
        }

        try {
            return $this->process($lifecycle, $limit);
        } finally {
            $lock->release();
        }
    }

    private function process(SubscriptionLifecycleService $lifecycle, int $limit): int
    {
        $processed = 0;
        $errors = 0;
        foreach ($this->nextBatch($limit) as $subscription) {
            $processed++;
            Cache::forever(self::CURSOR_KEY, $subscription->id);
            try {
                $lifecycle->evaluate($subscription->id, now());
            } catch (\Throwable $exception) {
                $errors++;
                Log::warning('Monthly subscription lifecycle evaluation failed.', ['subscription_id' => $subscription->id, 'exception' => $exception->getMessage()]);
                $this->warn("Failed {$subscription->id}");
            }
        }
        $this->info("Monthly subscription lifecycle processed={$processed}, errors={$errors}.");

        return self::SUCCESS;
    }

    /** @return Collection<int, BusinessSubscription> */
    private function nextBatch(int $limit): Collection
    {
        $cursor = Cache::get(self::CURSOR_KEY);
        $query = fn () => BusinessSubscription::query()
            ->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)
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
