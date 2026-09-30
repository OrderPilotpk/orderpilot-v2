<?php

namespace App\Jobs;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use App\Services\SensitiveDataRedactor;

class CommercialOrderBillingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public readonly string $orderId) {}

    public function handle(CommercialOrderBillingService $billing): void
    {
        try {
            $billing->process($this->orderId);
        } catch (\Throwable $exception) {
            Log::error('Commercial order billing processing failed; order completion remains durable.', [
                'order_id' => $this->orderId,
                'error' => SensitiveDataRedactor::redact($exception->getMessage()),
            ]);
            throw $exception;
        }
    }
}
