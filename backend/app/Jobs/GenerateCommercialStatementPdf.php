<?php

namespace App\Jobs;

use App\Domain\CommercialBilling\CommercialStatementPdfService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class GenerateCommercialStatementPdf implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 120;

    public function __construct(public string $documentId) {}

    public function handle(CommercialStatementPdfService $service): void
    {
        $service->generate($this->documentId);
    }
}
