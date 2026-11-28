<?php

namespace App\Jobs;

use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One delivery attempt of one PAYG notice, queued by the sweeper (plan 3.8). The delivery state machine owns retries and backoff
 * (`next_attempt_at`, attempts, lease), so the framework never retries this job itself: `tries` is 1 and a crashed worker is
 * recovered by lease expiry + the next sweep. Duplicate or late jobs are harmless: the guarded claim lets only one proceed and
 * the relevance/mode checks run again at the worker.
 */
class SendPaygNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $deliveryId) {}

    public function handle(PaygNotificationDeliveryService $service): void
    {
        $service->process($this->deliveryId);
    }
}
