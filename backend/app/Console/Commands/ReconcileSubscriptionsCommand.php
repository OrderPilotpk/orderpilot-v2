<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionLocks;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionTransitionRecorder;
use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Records subscription state changes (spec §8.5). The state is always derived from coverage periods and the clock; this job only
 * remembers each change once, so it can run late, twice or concurrently without changing what any restaurant may do. A no-op while the
 * monthly servicing control is off.
 */
class ReconcileSubscriptionsCommand extends Command
{
    protected $signature = 'subscriptions:reconcile';

    protected $description = 'Record subscription state transitions (grace, expired, reactivated, cancelled) once per change. No-op while monthly servicing is off.';

    public function handle(SubscriptionTransitionRecorder $recorder): int
    {
        if (! (bool) config('commercial_billing.monthly.servicing_enabled', false)) {
            $this->info('Monthly servicing is off: nothing to reconcile.');

            return self::SUCCESS;
        }
        $now = CarbonImmutable::now();
        $recorded = 0;
        $failed = 0;
        BusinessSubscription::query()->where('current_guard', BusinessSubscription::GUARD_CURRENT)->select('id')->orderBy('id')->chunkById(100, function ($rows) use ($recorder, $now, &$recorded, &$failed): void {
            foreach ($rows as $row) {
                try {
                    DB::transaction(function () use ($row, $recorder, $now, &$recorded): void {
                        [, $subscription] = SubscriptionLocks::lock((string) $row->id);   // business -> subscription, then re-read under the lock
                        if ($recorder->record($subscription, $now, 'reconcile') !== null) {
                            $recorded++;
                        }
                    });
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                }
            }
        });
        $this->info("Subscription transitions recorded: {$recorded}; failures: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
