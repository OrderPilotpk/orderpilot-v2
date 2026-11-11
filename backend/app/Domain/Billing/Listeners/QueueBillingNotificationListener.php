<?php

namespace App\Domain\Billing\Listeners;

use App\Domain\Billing\Events\BillingDomainEvent;
use App\Domain\Billing\Services\BillingNotificationOutboxService;
use Illuminate\Support\Facades\Log;

final class QueueBillingNotificationListener
{
    public function __construct(
        private readonly BillingNotificationOutboxService $outboxService,
    ) {}

    /**
     * Handle the billing domain event after the database transaction has committed.
     * Guaranteed to never abort the calling flow if notification enqueuing encounters an error.
     */
    public function handle(BillingDomainEvent $event): void
    {
        try {
            $this->outboxService->enqueue($event);
        } catch (\Throwable $e) {
            Log::error('BILLING_NOTIFICATION_LISTENER_FAILED', [
                'event_type' => $event->eventType,
                'business_id' => $event->businessId,
                'entity_id' => $event->entityId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}

