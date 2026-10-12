<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialStatementDocument;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class CommercialStatementPdfService
{
    /**
     * Maximum duration in seconds a document may stay in 'generating' before being considered stale.
     */
    public const STALE_GENERATING_TIMEOUT_SECONDS = 300;

    /**
     * Creates an immutable queued document record at statement finalization.
     * Reuses the exact receiving_accounts_snapshot written to the finalized statement.
     *
     * @param  Collection<int, mixed>  $entries
     */
    public function createQueuedDocument(
        BusinessBillingStatement $statement,
        Business $business,
        Collection $entries
    ): ?CommercialStatementDocument {
        $existing = CommercialStatementDocument::withoutGlobalScopes()
            ->where('business_billing_statement_id', $statement->id)
            ->where('document_type', CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF)
            ->first();

        if ($existing !== null) {
            return null;
        }

        $uniqueRates = $entries
            ->pluck('rate_snapshot_basis_points')
            ->filter(fn ($rate): bool => $rate !== null && is_numeric($rate))
            ->map(fn ($rate): int => (int) $rate)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $snapshot = [
            'statement' => [
                'id' => (string) $statement->id,
                'statement_number' => (string) $statement->statement_number,
                'period_start' => $statement->period_start?->toIso8601String(),
                'period_end' => $statement->period_end?->toIso8601String(),
                'finalized_at' => $statement->finalized_at?->toIso8601String(),
                'due_at' => $statement->due_at?->toIso8601String(),
                'currency' => (string) ($statement->currency ?: 'PKR'),
                'billable_orders' => (int) $statement->billable_orders,
                'eligible_order_value_minor' => (int) $statement->eligible_order_value_minor,
                'gross_fee_minor' => (int) $statement->gross_fee_minor,
                'adjustments_minor' => (int) $statement->adjustments_minor,
                'final_payable_minor' => (int) $statement->final_payable_minor,
            ],
            'business' => [
                'id' => (string) $business->id,
                'name' => (string) $business->name,
                'slug' => (string) $business->slug,
                'timezone' => $business->timezone ?: config('app.timezone', 'UTC'),
            ],
            'pricing' => [
                'unique_rates_basis_points' => $uniqueRates,
            ],
            'receiving_accounts' => $statement->receiving_accounts_snapshot ?? [],
        ];

        try {
            return CommercialStatementDocument::create([
                'business_id' => $statement->business_id,
                'business_billing_statement_id' => $statement->id,
                'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
                'status' => CommercialStatementDocument::STATUS_QUEUED,
                'snapshot' => $snapshot,
                'requested_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                return CommercialStatementDocument::withoutGlobalScopes()
                    ->where('business_billing_statement_id', $statement->id)
                    ->where('document_type', CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF)
                    ->first();
            }

            throw $exception;
        }
    }

    /**
     * Executes the idempotent PDF generation pipeline using an atomic claim guard.
     */
    public function generate(CommercialStatementDocument|string $documentOrId): ?CommercialStatementDocument
    {
        $documentId = $documentOrId instanceof CommercialStatementDocument ? $documentOrId->id : $documentOrId;
        $disk = $this->disk();

        $claim = DB::transaction(function () use ($documentId, $disk): ?array {
            $doc = CommercialStatementDocument::withoutGlobalScopes()
                ->lockForUpdate()
                ->find($documentId);

            if ($doc === null) {
                return null;
            }

            $path = $this->storagePath($doc->business_id, $doc->business_billing_statement_id);

            // 1. READY + file exists -> immediate no-op
            if ($doc->status === CommercialStatementDocument::STATUS_READY && Storage::disk($disk)->exists($path)) {
                return ['should_render' => false, 'document' => $doc];
            }

            // 2. GENERATING: if recent, another worker owns it -> no-op
            if ($doc->status === CommercialStatementDocument::STATUS_GENERATING) {
                $isStale = $doc->updated_at?->lessThan(now()->subSeconds(self::STALE_GENERATING_TIMEOUT_SECONDS)) ?? false;
                if (! $isStale) {
                    return ['should_render' => false, 'document' => $doc];
                }
            }

            // 3. Atomically claim QUEUED, FAILED, stale GENERATING, or READY with missing file
            $doc->update([
                'status' => CommercialStatementDocument::STATUS_GENERATING,
                'failed_at' => null,
                'last_error' => null,
            ]);

            return ['should_render' => true, 'document' => $doc->fresh()];
        });

        if ($claim === null || ! $claim['should_render']) {
            return $claim['document'] ?? null;
        }

        $document = $claim['document'];
        $path = $this->storagePath($document->business_id, $document->business_billing_statement_id);

        try {
            $pdfBytes = $this->renderFromSnapshot($document->snapshot);

            if (! Storage::disk($disk)->put($path, $pdfBytes, ['visibility' => 'private'])) {
                throw new RuntimeException('COMMERCIAL_STATEMENT_PDF_STORAGE_FAILED: Failed to write PDF bytes to disk.');
            }

            $sha256 = hash('sha256', $pdfBytes);

            $document->update([
                'status' => CommercialStatementDocument::STATUS_READY,
                'storage_disk' => $disk,
                'storage_path' => $path,
                'content_sha256' => $sha256,
                'generated_at' => now(),
                'failed_at' => null,
                'last_error' => null,
            ]);

            return $document->fresh();
        } catch (\Throwable $e) {
            $safeError = Str::limit(strip_tags($e->getMessage()), 500);

            $document->update([
                'status' => CommercialStatementDocument::STATUS_FAILED,
                'failed_at' => now(),
                'last_error' => $safeError,
            ]);

            Log::error('COMMERCIAL_STATEMENT_PDF_GENERATION_FAILED', [
                'document_id' => $document->id,
                'error' => $safeError,
            ]);

            throw $e;
        }
    }

    /**
     * Renders PDF bytes strictly from the immutable snapshot.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function renderFromSnapshot(array $snapshot): string
    {
        if (empty($snapshot['statement']) || ! is_array($snapshot['statement'])) {
            throw new InvalidArgumentException('COMMERCIAL_STATEMENT_PDF_INVALID_SNAPSHOT: Statement data is missing from snapshot.');
        }

        $viewData = $this->buildViewData($snapshot);
        $html = view('commercial_billing.statement_pdf', $viewData)->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Helvetica');
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $output = $dompdf->output();
        if ($output === null || $output === '') {
            throw new RuntimeException('COMMERCIAL_STATEMENT_PDF_EMPTY: Dompdf produced empty output.');
        }

        return $output;
    }

    /**
     * Builds pre-formatted presentation data from integer minor units in snapshot.
     * Dates are rendered strictly in the business timezone from the immutable snapshot.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function buildViewData(array $snapshot): array
    {
        $statement = $snapshot['statement'] ?? [];
        $business = $snapshot['business'] ?? [];
        $pricing = $snapshot['pricing'] ?? [];
        $receivingAccounts = $snapshot['receiving_accounts'] ?? [];
        $currency = strtoupper((string) ($statement['currency'] ?? 'PKR'));
        $tz = ! empty($business['timezone']) ? (string) $business['timezone'] : 'UTC';

        $periodStart = ! empty($statement['period_start'])
            ? Carbon::parse($statement['period_start'])->setTimezone($tz)->format('j M Y')
            : '—';
        $periodEnd = ! empty($statement['period_end'])
            ? Carbon::parse($statement['period_end'])->setTimezone($tz)->subSecond()->format('j M Y')
            : '—';
        $finalizedAt = ! empty($statement['finalized_at'])
            ? Carbon::parse($statement['finalized_at'])->setTimezone($tz)->format('j M Y')
            : '—';
        $dueAt = ! empty($statement['due_at'])
            ? Carbon::parse($statement['due_at'])->setTimezone($tz)->format('j M Y')
            : '—';

        $rawRates = $pricing['unique_rates_basis_points'] ?? [];
        $rates = array_values(array_filter($rawRates, 'is_numeric'));
        sort($rates);

        $rateSummary = null;
        if (count($rates) === 1) {
            $rateSummary = 'Fee Rate: '.$this->formatPercent((int) $rates[0]);
        } elseif (count($rates) > 1) {
            $formattedRates = array_map(fn ($r): string => $this->formatPercent((int) $r), $rates);
            $rateSummary = 'Fee Rates Applied: '.implode(', ', $formattedRates).' (applied per order)';
        }

        return [
            'statement' => $statement,
            'business' => $business,
            'receiving_accounts' => $receivingAccounts,
            'period_label' => "{$periodStart} – {$periodEnd}",
            'issue_date' => $finalizedAt,
            'due_date' => $dueAt,
            'rate_summary' => $rateSummary,
            'formatted' => [
                'billable_orders' => (int) ($statement['billable_orders'] ?? 0),
                'billable_sales' => $this->formatMoney((int) ($statement['eligible_order_value_minor'] ?? 0), $currency),
                'gross_fee' => $this->formatMoney((int) ($statement['gross_fee_minor'] ?? 0), $currency),
                'adjustments' => $this->formatMoney((int) ($statement['adjustments_minor'] ?? 0), $currency),
                'amount_due' => $this->formatMoney((int) ($statement['final_payable_minor'] ?? 0), $currency),
            ],
        ];
    }

    public function storagePath(string $businessId, string $statementId): string
    {
        return sprintf('commercial-statements/%s/%s.pdf', $businessId, $statementId);
    }

    public function disk(): string
    {
        $disk = trim((string) config('commercial_billing.statement_pdf_disk'));
        if ($disk === '') {
            $disk = (string) config('filesystems.default');
        }
        $settings = (array) config('filesystems.disks.'.$disk, []);
        if ($disk === 'public' || ($settings['visibility'] ?? null) === 'public') {
            throw new RuntimeException('COMMERCIAL_STATEMENT_PDF_PUBLIC_DISK_FORBIDDEN: Commercial statement PDFs require a private storage disk.');
        }

        return $disk;
    }

    private function formatMoney(int $minor, string $currency): string
    {
        $negative = $minor < 0;
        $absolute = abs($minor);
        $formatted = CommercialMoney::decimal($absolute);
        $prefix = $currency === 'PKR' ? 'Rs. ' : $currency.' ';

        return ($negative ? '-' : '').$prefix.$formatted;
    }

    private function formatPercent(int $basisPoints): string
    {
        return intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT).'%';
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
