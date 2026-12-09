<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Listens to every SubscriptionLifecycleEvent and records it in the outbox. Runs only after the surrounding transaction commits
 * (ShouldHandleEventsAfterCommit) and swallows every failure into the log: a notice problem can never undo or fail a financial change.
 */
final class RecordSubscriptionNoticeListener implements ShouldHandleEventsAfterCommit
{
    public function handle(SubscriptionLifecycleEvent $event): void
    {
        try {
            app(SubscriptionNoticeRecorder::class)->record($event);
        } catch (Throwable $e) {
            Log::error('subscription notice recording failed', [
                'kind' => $event->kind, 'business_id' => $event->businessId, 'dedupe_key' => $event->dedupeKey,
                'exception' => get_class($e), 'message' => $e->getMessage(),
            ]);
        }
    }
}
