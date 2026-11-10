<?php

namespace App\Domain\CommercialBilling;

use App\Models\CommercialPaymentProof;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CommercialPaymentProofStorageService
{
    public const MAX_FILE_SIZE_BYTES = 10 * 1024 * 1024;

    public const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /** @return array{bytes: string, mime_type: string, file_size_bytes: int, sha256: string, original_name: ?string} */
    public function prepare(UploadedFile $file): array
    {
        $size = (int) $file->getSize();
        if ($size <= 0) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_PROOF_EMPTY: Payment proof file must not be empty.');
        }
        if ($size > self::MAX_FILE_SIZE_BYTES) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_PROOF_TOO_LARGE: Payment proof must not exceed 10 MB.');
        }
        $path = $file->getRealPath();
        $bytes = $path === false ? false : file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_PROOF_INVALID: Payment proof could not be read.');
        }
        if (strlen($bytes) > self::MAX_FILE_SIZE_BYTES) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_PROOF_TOO_LARGE: Payment proof must not exceed 10 MB.');
        }
        $mime = $this->detectMimeFromSignature($bytes);
        if (! in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw new InvalidArgumentException('COMMERCIAL_PAYMENT_PROOF_INVALID_TYPE: Payment proof must be a JPEG, PNG, WebP, or PDF with a matching file signature.');
        }

        return [
            'bytes' => $bytes,
            'mime_type' => $mime,
            'file_size_bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'original_name' => $this->safeOriginalName($file->getClientOriginalName()),
        ];
    }

    /** @param array{bytes: string, mime_type: string, file_size_bytes: int, sha256: string, original_name: ?string} $prepared */
    public function store(array $prepared, string $businessId, string $paymentId): array
    {
        $disk = $this->disk();
        $path = sprintf('private/commercial-payment-proofs/%s/%s/%s.%s', $businessId, $paymentId, Str::uuid(), $this->extension($prepared['mime_type']));
        if (! Storage::disk($disk)->put($path, $prepared['bytes'], ['visibility' => 'private'])) {
            throw new RuntimeException('COMMERCIAL_PAYMENT_PROOF_STORAGE_FAILED: Payment proof could not be stored.');
        }

        return ['storage_disk' => $disk, 'file_path' => $path];
    }

    public function deleteIfExists(string $disk, string $path): void
    {
        if (Storage::disk($disk)->exists($path)) {
            Storage::disk($disk)->delete($path);
        }
    }

    public function response(CommercialPaymentProof $proof): StreamedResponse
    {
        $disk = Storage::disk($proof->storage_disk);
        if (! $disk->exists($proof->file_path)) {
            Log::warning('Commercial payment proof metadata references a missing storage object.', ['proof_id' => $proof->id, 'payment_id' => $proof->commercial_payment_id]);
            throw new RuntimeException('COMMERCIAL_PAYMENT_PROOF_FILE_MISSING: Payment proof file is unavailable.');
        }
        $stream = $disk->readStream($proof->file_path);
        if (! is_resource($stream)) {
            Log::warning('Commercial payment proof storage object could not be streamed.', ['proof_id' => $proof->id, 'payment_id' => $proof->commercial_payment_id]);
            throw new RuntimeException('COMMERCIAL_PAYMENT_PROOF_FILE_MISSING: Payment proof file is unavailable.');
        }

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $proof->mime_type,
            'Content-Disposition' => 'inline; filename="commercial-payment-proof-'.$proof->id.'.'.$this->extension($proof->mime_type).'"',
            'Content-Length' => (string) $proof->file_size_bytes,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Streams a private proof that is kept on another record (a wallet top-up), with the same safe headers. */
    public function responseForStored(string $disk, string $path, string $mimeType, int $sizeBytes, string $downloadName): StreamedResponse
    {
        $storage = Storage::disk($disk);
        if (! $storage->exists($path)) {
            Log::warning('Stored payment proof references a missing storage object.', ['download' => $downloadName]);
            throw new RuntimeException('COMMERCIAL_PAYMENT_PROOF_FILE_MISSING: Payment proof file is unavailable.');
        }
        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('COMMERCIAL_PAYMENT_PROOF_FILE_MISSING: Payment proof file is unavailable.');
        }

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="'.$downloadName.'.'.$this->extension($mimeType).'"',
            'Content-Length' => (string) $sizeBytes,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function disk(): string
    {
        $disk = trim((string) config('commercial_billing.payment_proof_disk'));
        if ($disk === '') {
            $disk = (string) config('filesystems.default');
        }
        $settings = (array) config('filesystems.disks.'.$disk, []);
        if ($disk === 'public' || ($settings['visibility'] ?? null) === 'public') {
            throw new RuntimeException('COMMERCIAL_PAYMENT_PROOF_PUBLIC_DISK_FORBIDDEN: Commercial payment proofs require a private storage disk.');
        }

        return $disk;
    }

    private function detectMimeFromSignature(string $bytes): ?string
    {
        if (str_starts_with($bytes, '%PDF-')) {
            return 'application/pdf';
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return $this->structuralImageMime($bytes, 'image/jpeg');
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return $this->structuralImageMime($bytes, 'image/png');
        }
        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return $this->structuralImageMime($bytes, 'image/webp');
        }

        return null;
    }

    private function structuralImageMime(string $bytes, string $expectedMime): ?string
    {
        $image = @getimagesizefromstring($bytes);

        return ($image !== false && ($image['mime'] ?? null) === $expectedMime) ? $expectedMime : null;
    }

    private function extension(string $mime): string
    {
        return match ($mime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    private function safeOriginalName(?string $name): ?string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        return Str::limit(basename(str_replace('\\', '/', $name)), 255, '');
    }
}
