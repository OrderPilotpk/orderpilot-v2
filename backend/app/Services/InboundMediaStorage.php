<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Inbound WhatsApp media is written by the process that receives the webhook
 * (the API task) under storage/app/private. Queue workers run in a separate
 * task on ECS and cannot see that disk, so when the application's default disk
 * is durable (S3 on staging) the same bytes are mirrored there under the same
 * relative path, and readers try the local copy first, then the durable one.
 */
class InboundMediaStorage
{
    /** The durable disk, or null when the default disk is the local filesystem. */
    public function durableDisk(): ?string
    {
        $default = (string) config('filesystems.default', 'local');

        return in_array($default, ['local', 'public'], true) ? null : $default;
    }

    /** Mirror bytes already written locally; failures are logged and never block ingestion. */
    public function mirror(string $relativePath, string $bytes): void
    {
        $disk = $this->durableDisk();
        if ($disk === null) {
            return;
        }

        try {
            Storage::disk($disk)->put($this->key($relativePath), $bytes, ['visibility' => 'private']);
        } catch (Throwable $e) {
            Log::warning('InboundMediaStorage: durable mirror failed', ['path' => $relativePath, 'error' => SensitiveDataRedactor::redact($e->getMessage())]);
        }
    }

    /** The media bytes from local storage or the durable disk, or null when neither has them. */
    public function read(?string $relativePath): ?string
    {
        if ($relativePath === null || $relativePath === '' || str_contains($relativePath, '..')) {
            return null;
        }

        // WhatsApp media paths are relative to storage/app/private; test-chat uploads to storage/app.
        $local = storage_path('app/'.$this->key($relativePath));
        if (is_file($local)) {
            $bytes = file_get_contents($local);

            return $bytes === false ? null : $bytes;
        }

        $disk = $this->durableDisk();
        if ($disk === null) {
            return null;
        }

        try {
            $key = $this->key($relativePath);

            return Storage::disk($disk)->exists($key) ? Storage::disk($disk)->get($key) : null;
        } catch (Throwable $e) {
            Log::warning('InboundMediaStorage: durable read failed', ['path' => $relativePath, 'error' => SensitiveDataRedactor::redact($e->getMessage())]);

            return null;
        }
    }

    private function key(string $relativePath): string
    {
        $path = ltrim($relativePath, '/');

        return str_starts_with($path, 'private/') ? $path : 'private/'.$path;
    }
}
