<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\CommercialStatementPdfService;
use App\Jobs\GenerateCommercialStatementPdf;
use App\Models\CommercialStatementDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RecoverCommercialStatementPdfsCommand extends Command
{
    protected $signature = 'commercial:recover-statement-pdfs
                            {--threshold-minutes=2 : Age in minutes of queued documents eligible for recovery}
                            {--limit=50 : Maximum number of documents to recover per batch}';

    protected $description = 'Dispatches background generation jobs for stranded queued or stale generating commercial statement PDFs';

    public function handle(): int
    {
        $thresholdMinutes = max(0, (int) $this->option('threshold-minutes'));
        $limit = max(1, min(500, (int) $this->option('limit')));
        $queuedCutoff = now()->subMinutes($thresholdMinutes);
        $staleGeneratingCutoff = now()->subSeconds(CommercialStatementPdfService::STALE_GENERATING_TIMEOUT_SECONDS);

        $documents = CommercialStatementDocument::withoutGlobalScopes()
            ->where('document_type', CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF)
            ->where(function ($query) use ($queuedCutoff, $staleGeneratingCutoff) {
                $query->where(function ($q) use ($queuedCutoff) {
                    $q->where('status', CommercialStatementDocument::STATUS_QUEUED)
                        ->where('requested_at', '<=', $queuedCutoff);
                })->orWhere(function ($q) use ($staleGeneratingCutoff) {
                    $q->where('status', CommercialStatementDocument::STATUS_GENERATING)
                        ->where('updated_at', '<=', $staleGeneratingCutoff);
                });
            })
            ->orderBy('requested_at', 'asc')
            ->orderBy('id', 'asc')
            ->limit($limit)
            ->get();

        $queuedDispatched = 0;
        $staleGeneratingDispatched = 0;
        $failedDispatches = 0;

        foreach ($documents as $document) {
            try {
                dispatch(new GenerateCommercialStatementPdf($document->id));

                if ($document->status === CommercialStatementDocument::STATUS_QUEUED) {
                    $queuedDispatched++;
                } elseif ($document->status === CommercialStatementDocument::STATUS_GENERATING) {
                    $staleGeneratingDispatched++;
                }
            } catch (\Throwable $e) {
                Log::error('COMMERCIAL_PDF_RECOVERY_DISPATCH_FAILED', [
                    'document_id' => $document->id,
                    'status' => $document->status,
                    'error' => $e->getMessage(),
                ]);
                $failedDispatches++;
            }
        }

        $this->info(sprintf(
            'Recovered statement PDFs: %d queued dispatched, %d stale generating dispatched, %d failed dispatches.',
            $queuedDispatched,
            $staleGeneratingDispatched,
            $failedDispatches
        ));

        return self::SUCCESS;
    }
}
