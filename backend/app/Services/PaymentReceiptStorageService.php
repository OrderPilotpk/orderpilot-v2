<?php

namespace App\Services;

use App\Models\RestaurantOrder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PaymentReceiptStorageService
{
    public const MAX_FILE_SIZE_BYTES = 10 * 1024 * 1024; // 10MB

    public const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'application/pdf',
    ];

    /**
     * Store an uploaded file privately after strict security checks.
     */
    public function storeUploadedFile(UploadedFile $file, string $businessId, ?string $identifier = null): string
    {
        if ($file->getSize() > self::MAX_FILE_SIZE_BYTES) {
            throw new InvalidArgumentException('FILE_TOO_LARGE: Payment receipt must not exceed 10MB.');
        }

        $clientMime = $file->getMimeType();
        if (! in_array($clientMime, self::ALLOWED_MIME_TYPES, true)) {
            throw new InvalidArgumentException('UNSUPPORTED_RECEIPT_TYPE: Allowed formats are JPEG, PNG, WebP, and PDF.');
        }

        $realPath = $file->getRealPath();
        $fileBytes = file_get_contents($realPath);
        $detectedMime = $this->detectMimeFromSignature($fileBytes);

        if (! in_array($detectedMime, self::ALLOWED_MIME_TYPES, true)) {
            throw new InvalidArgumentException('INVALID_FILE_SIGNATURE: File content does not match allowed payment receipt types.');
        }

        $ext = $this->mimeToExtension($detectedMime);
        $id = $identifier ?: Str::uuid()->toString();
        $fileName = "receipt_{$businessId}_{$id}.{$ext}";

        $privateDir = storage_path('app/private/payment_receipts');
        if (! file_exists($privateDir)) {
            mkdir($privateDir, 0755, true);
        }

        $targetPath = "{$privateDir}/{$fileName}";
        file_put_contents($targetPath, $fileBytes);

        return "private/payment_receipts/{$fileName}";
    }

    /**
     * Store raw Base64 image or PDF data privately after strict security checks.
     */
    public function storeBase64(string $base64Payload, string $businessId, ?string $identifier = null): string
    {
        $cleanBase64 = preg_replace('#^data:[\w/+-]+;base64,#i', '', trim($base64Payload));
        $bytes = base64_decode($cleanBase64, true);

        if ($bytes === false || $bytes === '') {
            throw new InvalidArgumentException('MALFORMED_BASE64: Invalid base64 encoded receipt payload.');
        }

        if (strlen($bytes) > self::MAX_FILE_SIZE_BYTES) {
            throw new InvalidArgumentException('FILE_TOO_LARGE: Payment receipt must not exceed 10MB.');
        }

        $detectedMime = $this->detectMimeFromSignature($bytes);
        if (! in_array($detectedMime, self::ALLOWED_MIME_TYPES, true)) {
            throw new InvalidArgumentException('UNSUPPORTED_RECEIPT_TYPE: File content does not match allowed payment receipt types (JPEG, PNG, WebP, PDF).');
        }

        $ext = $this->mimeToExtension($detectedMime);
        $id = $identifier ?: Str::uuid()->toString();
        $fileName = "receipt_{$businessId}_{$id}.{$ext}";

        $privateDir = storage_path('app/private/payment_receipts');
        if (! file_exists($privateDir)) {
            mkdir($privateDir, 0755, true);
        }

        $targetPath = "{$privateDir}/{$fileName}";
        file_put_contents($targetPath, $bytes);

        return "private/payment_receipts/{$fileName}";
    }

    /**
     * Validate receipt bytes (size, signature) and store them where every service
     * can read them: the durable default disk when configured (S3 on staging),
     * otherwise the private local directory. Same relative path in both cases;
     * a stable identifier makes repeated storage of the same receipt a no-op overwrite.
     *
     * @return array{path: string, mime: string}
     */
    public function storeBytes(string $bytes, string $businessId, string $identifier): array
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('EMPTY_RECEIPT: The receipt file is empty.');
        }
        if (strlen($bytes) > self::MAX_FILE_SIZE_BYTES) {
            throw new InvalidArgumentException('FILE_TOO_LARGE: Payment receipt must not exceed 10MB.');
        }

        $detectedMime = $this->detectMimeFromSignature($bytes);
        if (! in_array($detectedMime, self::ALLOWED_MIME_TYPES, true)) {
            throw new InvalidArgumentException('INVALID_FILE_SIGNATURE: File content does not match allowed payment receipt types (JPEG, PNG, WebP, PDF).');
        }

        $relative = "private/payment_receipts/receipt_{$businessId}_{$identifier}.".$this->mimeToExtension($detectedMime);
        $disk = app(InboundMediaStorage::class)->durableDisk();
        if ($disk !== null) {
            if (! Storage::disk($disk)->put($relative, $bytes, ['visibility' => 'private'])) {
                throw new \RuntimeException('RECEIPT_STORAGE_FAILED: The receipt could not be stored durably.');
            }
        } else {
            $privateDir = storage_path('app/private/payment_receipts');
            if (! file_exists($privateDir)) {
                mkdir($privateDir, 0755, true);
            }
            if (file_put_contents(storage_path('app/'.$relative), $bytes) === false) {
                throw new \RuntimeException('RECEIPT_STORAGE_FAILED: The receipt could not be stored.');
            }
        }

        return ['path' => $relative, 'mime' => $detectedMime];
    }

    /** Receipt bytes from local storage or, when configured, the durable disk. */
    public function readBytes(?string $relativePath): ?string
    {
        $local = $this->resolveReceiptPath($relativePath);
        if ($local !== null) {
            $bytes = file_get_contents($local);

            return $bytes === false ? null : $bytes;
        }

        $disk = app(InboundMediaStorage::class)->durableDisk();
        $key = ltrim(str_replace(['/storage/', 'storage/'], '', (string) $relativePath), '/\\');
        if ($disk === null || $key === '' || str_contains($key, '..')) {
            return null;
        }

        return Storage::disk($disk)->exists($key) ? Storage::disk($disk)->get($key) : null;
    }

    /**
     * Resolve the absolute filesystem path for a stored receipt.
     * Backwards-compatible: checks private directory first, then fallback historical public directory.
     */
    public function resolveReceiptPath(?string $relativePath): ?string
    {
        if (empty($relativePath)) {
            return null;
        }

        $clean = ltrim(str_replace(['/storage/', 'storage/'], '', $relativePath), '/\\');

        // Check private path
        $privatePath = storage_path('app/'.ltrim($clean, '/\\'));
        if (file_exists($privatePath)) {
            return $privatePath;
        }

        // Direct private payment receipts path check
        if (! str_starts_with($clean, 'private/')) {
            $candidatePrivate = storage_path('app/private/'.$clean);
            if (file_exists($candidatePrivate)) {
                return $candidatePrivate;
            }
        }

        // Historical public directory fallback
        $publicPath = storage_path('app/public/'.$clean);
        if (file_exists($publicPath)) {
            return $publicPath;
        }

        // Direct path check if full path was given
        if (file_exists($relativePath)) {
            return $relativePath;
        }

        return null;
    }

    /**
     * Detect exact MIME type by inspecting binary signature / magic bytes.
     */
    public function detectMimeFromSignature(string $bytes): ?string
    {
        if (str_starts_with($bytes, '%PDF-')) {
            return 'application/pdf';
        }

        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }

        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }

        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        // finfo fallback
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->buffer($bytes);

        return $detected ?: null;
    }

    private function mimeToExtension(string $mime): string
    {
        return match ($mime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    /**
     * Idempotently migrate all historical public receipts to private storage.
     * Preserves data, updates database references, and deletes public file ONLY after verified private copy.
     *
     * @return array{migrated_files: int, updated_orders: int, errors: array}
     */
    public function migrateHistoricalPublicReceipts(): array
    {
        $migratedFiles = 0;
        $updatedOrders = 0;
        $errors = [];

        $publicDir = storage_path('app/public/payment_receipts');
        $privateDir = storage_path('app/private/payment_receipts');

        if (! file_exists($privateDir)) {
            mkdir($privateDir, 0755, true);
        }

        // 1. Scan filesystem public directory
        if (file_exists($publicDir) && is_dir($publicDir)) {
            $files = scandir($publicDir);
            foreach ($files as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }

                $publicFile = "{$publicDir}/{$file}";
                $privateFile = "{$privateDir}/{$file}";

                if (! is_file($publicFile)) {
                    continue;
                }

                try {
                    // Copy to private destination
                    if (! file_exists($privateFile) || filesize($privateFile) !== filesize($publicFile)) {
                        if (! copy($publicFile, $privateFile)) {
                            throw new \RuntimeException("Failed to copy {$publicFile} to {$privateFile}");
                        }
                    }

                    // Verify private copy exists and matches size
                    if (file_exists($privateFile) && filesize($privateFile) === filesize($publicFile)) {
                        // Safe to delete public copy
                        unlink($publicFile);
                        $migratedFiles++;
                    } else {
                        throw new \RuntimeException("Integrity check failed after copy for {$file}");
                    }
                } catch (\Throwable $e) {
                    Log::error("[ReceiptMigration] Error migrating file {$file}: ".$e->getMessage());
                    $errors[] = "File {$file}: ".$e->getMessage();
                }
            }
        }

        // 2. Scan and update database records in restaurant_orders
        try {
            $ordersWithPublicReceipts = RestaurantOrder::whereNotNull('payment_receipt_path')
                ->where('payment_receipt_path', '!=', '')
                ->where(function ($q) {
                    $q->where('payment_receipt_path', 'like', 'public/%')
                        ->orWhere('payment_receipt_path', 'like', 'payment_receipts/%')
                        ->orWhere('payment_receipt_path', 'like', '/storage/%')
                        ->orWhere('payment_receipt_path', 'like', 'storage/%');
                })
                ->get();

            foreach ($ordersWithPublicReceipts as $order) {
                $rawPath = $order->payment_receipt_path;
                $basename = basename($rawPath);
                $canonicalPrivatePath = "private/payment_receipts/{$basename}";

                // Ensure file exists in private storage before updating DB
                $fullPrivate = "{$privateDir}/{$basename}";
                if (file_exists($fullPrivate)) {
                    $order->update(['payment_receipt_path' => $canonicalPrivatePath]);
                    $updatedOrders++;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[ReceiptMigration] Error updating database records: '.$e->getMessage());
            $errors[] = 'Database update error: '.$e->getMessage();
        }

        return [
            'migrated_files' => $migratedFiles,
            'updated_orders' => $updatedOrders,
            'errors' => $errors,
        ];
    }
}
