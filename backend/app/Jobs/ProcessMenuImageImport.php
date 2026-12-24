<?php

namespace App\Jobs;

use App\Domain\Restaurant\MenuImageImport\MenuImageImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Reads the pictures of one menu image import with the AI. One attempt only: a retry would pay for a second AI call. */
class ProcessMenuImageImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Below the queue's retry_after (180 s), so a slow read is never handed to a second worker; the Bedrock call itself stops at 150 s. */
    public int $timeout = 170;

    public bool $failOnTimeout = true;

    public function __construct(public string $importId) {}

    public function handle(MenuImageImportService $service): void
    {
        $service->run($this->importId);
    }

    public function failed(?Throwable $e): void
    {
        app(MenuImageImportService::class)->markFailed($this->importId);
    }
}
