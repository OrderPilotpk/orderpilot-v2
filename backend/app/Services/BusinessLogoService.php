<?php

namespace App\Services;

use App\Models\Business;
use App\Support\SafeUploadExtension;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A restaurant's logo. The file lives in our storage (S3 in production, not the container's own disk, which is wiped
 * on every deploy) and everyone, the dashboard, the web menu and the browser tab icon, uses one stable public
 * address: /api/v1/media/business-logos/{business id}?v=…
 */
class BusinessLogoService
{
    private function disk(): string
    {
        $default = (string) config('filesystems.default', 'public');

        return $default === 'local' ? 'public' : $default;
    }

    /** Stores the upload as the business logo, removes the logo it replaces, and returns the logo's public address. */
    public function store(Business $business, UploadedFile $file): string
    {
        $extension = SafeUploadExtension::for($file, 'logo');
        $disk = $this->disk();
        $path = 'business-logos/'.$business->id.'/logo_'.Str::uuid().'.'.$extension;
        Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']);

        $metadata = $business->metadata ?? [];
        $old = [$metadata['logo_disk'] ?? null, $metadata['logo_path'] ?? null];

        $url = $this->publicUrl($business, $path);
        $business->forceFill(['metadata' => array_merge($metadata, [
            'logo_url' => $url,
            'logo_path' => $path,
            'logo_disk' => $disk,
        ])])->save();

        $this->deleteFile(...$old);

        return $url;
    }

    /** Deletes the stored logo file named in the business metadata (used when the logo is removed). */
    public function deleteStoredFile(array $metadata): void
    {
        $this->deleteFile($metadata['logo_disk'] ?? null, $metadata['logo_path'] ?? null);
    }

    public function response(Business $business): ?StreamedResponse
    {
        $metadata = $business->metadata ?? [];
        $path = $metadata['logo_path'] ?? null;
        if (empty($path)) {
            return null;
        }
        $disk = $metadata['logo_disk'] ?? $this->disk();
        if (! Storage::disk($disk)->exists($path)) {
            return null;
        }

        // The address carries ?v=…, which changes with every new logo, so it can be cached for a year.
        // The logo is only ever shown inside <img>; the headers also stop a hostile SVG from running if it is opened directly.
        return Storage::disk($disk)->response($path, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    private function publicUrl(Business $business, string $path): string
    {
        return url('/api/v1/media/business-logos/'.$business->id).'?v='.substr(md5($path), 0, 10);
    }

    private function deleteFile(?string $disk, ?string $path): void
    {
        if (empty($path)) {
            return;
        }
        try {
            Storage::disk($disk ?: $this->disk())->delete($path);
        } catch (\Throwable $e) {
            Log::warning('Business logo could not be deleted', ['path' => $path, 'error' => class_basename($e)]);
        }
    }
}
