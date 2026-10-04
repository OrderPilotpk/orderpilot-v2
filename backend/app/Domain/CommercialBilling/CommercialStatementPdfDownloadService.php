<?php

namespace App\Domain\CommercialBilling;

use App\Jobs\GenerateCommercialStatementPdf;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialStatementDocument;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CommercialStatementPdfDownloadService
{
    /**
     * Downloads an authenticated, verified weekly statement PDF.
     * Returns an HTTP 200 PDF attachment on success, or a safe unavailable response.
     */
    public function download(BusinessBillingStatement $statement): Response|JsonResponse
    {
        // 1. Verify statement is finalized
        if ($statement->statement_status !== BusinessBillingStatement::STATUS_FINALIZED) {
            return $this->unavailableResponse();
        }

        // 2. Resolve document for statement and business
        $document = CommercialStatementDocument::withoutGlobalScopes()
            ->where('business_id', $statement->business_id)
            ->where('business_billing_statement_id', $statement->id)
            ->where('document_type', CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF)
            ->first();

        if ($document === null) {
            return $this->unavailableResponse();
        }

        // 3. Document status must be READY
        if ($document->status !== CommercialStatementDocument::STATUS_READY) {
            return $this->unavailableResponse();
        }

        // 4. Validate storage metadata
        $diskName = $document->storage_disk;
        $path = $document->storage_path;
        $sha256 = $document->content_sha256;

        if (empty($diskName) || empty($path) || empty($sha256)) {
            $this->recoverCorruptDocument($document, 'missing_metadata');

            return $this->unavailableResponse();
        }

        // 5. Ensure disk is configured and private (never public)
        if ($this->isPublicDisk($diskName)) {
            Log::error('COMMERCIAL_STATEMENT_PDF_PUBLIC_DISK_BLOCKED', [
                'document_id' => $document->id,
                'disk' => $diskName,
            ]);

            return $this->unavailableResponse();
        }

        // 6. Check backing object exists
        $storage = Storage::disk($diskName);
        if (! $storage->exists($path)) {
            $this->recoverCorruptDocument($document, 'missing_file');

            return $this->unavailableResponse();
        }

        // 7. Read bytes safely
        $bytes = $storage->get($path);
        if ($bytes === null || $bytes === '') {
            $this->recoverCorruptDocument($document, 'empty_file');

            return $this->unavailableResponse();
        }

        // 8. Verify PDF signature (%PDF-)
        if (! str_starts_with($bytes, '%PDF-')) {
            $this->recoverCorruptDocument($document, 'invalid_signature');

            return $this->unavailableResponse();
        }

        // 9. Verify SHA-256 matches stored content_sha256 using hash_equals
        $computedSha256 = hash('sha256', $bytes);
        if (! hash_equals((string) $sha256, $computedSha256)) {
            $this->recoverCorruptDocument($document, 'checksum_mismatch');

            return $this->unavailableResponse();
        }

        // 10. Generate safe filename
        $filename = $this->safeFilename($statement);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Length' => (string) strlen($bytes),
        ]);
    }

    /**
     * Checks if disk is public or has public visibility configured.
     */
    public function isPublicDisk(string $disk): bool
    {
        if ($disk === 'public') {
            return true;
        }

        $settings = (array) config('filesystems.disks.'.$disk, []);

        return ($settings['visibility'] ?? null) === 'public';
    }

    /**
     * Generates a safe filename for the statement PDF attachment.
     */
    public function safeFilename(BusinessBillingStatement $statement): string
    {
        $rawNumber = (string) $statement->statement_number;
        $sanitizedNumber = preg_replace('/[^A-Za-z0-9_-]/', '-', $rawNumber);
        $cleanNumber = trim((string) $sanitizedNumber, '-');
        if ($cleanNumber === '') {
            $cleanNumber = (string) $statement->id;
        }

        return sprintf('orderpilot-weekly-bill-%s.pdf', $cleanNumber);
    }

    /**
     * Recovers a corrupt or missing file for a READY document by transitioning to QUEUED
     * and dispatching background regeneration.
     */
    public function recoverCorruptDocument(CommercialStatementDocument $document, string $reason): void
    {
        $shouldDispatch = DB::transaction(function () use ($document, $reason): bool {
            $doc = CommercialStatementDocument::withoutGlobalScopes()
                ->lockForUpdate()
                ->find($document->id);

            if ($doc === null || $doc->status !== CommercialStatementDocument::STATUS_READY) {
                return false;
            }

            $doc->update([
                'status' => CommercialStatementDocument::STATUS_QUEUED,
                'requested_at' => now(),
            ]);

            Log::warning('COMMERCIAL_STATEMENT_PDF_RECOVERY_TRIGGERED', [
                'document_id' => $doc->id,
                'business_id' => $doc->business_id,
                'statement_id' => $doc->business_billing_statement_id,
                'reason' => $reason,
            ]);

            return true;
        });

        if ($shouldDispatch) {
            GenerateCommercialStatementPdf::dispatch($document->id);
        }
    }

    /**
     * Consistent generic safe unavailable response.
     */
    public function unavailableResponse(): JsonResponse
    {
        return ApiResponse::error(
            'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE',
            'Statement PDF is temporarily unavailable.',
            404
        );
    }
}
