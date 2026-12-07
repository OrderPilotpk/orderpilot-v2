<?php

namespace App\Services;

use App\Models\Business;
use App\Support\SafeUploadExtension;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The slider banners of a restaurant's storefront. Files live in our storage (S3 in production) under
 * website-banners/{business id}/{banner id}.{ext}; settings refer to a banner by its id only, and the public address is
 * built from the id: /api/v1/media/website-banners/{business id}/{banner id}.
 */
class WebsiteBannerService
{
    private const EXTENSIONS = ['webp', 'jpg', 'png'];

    private const MAX_WIDTH = 1200;

    private function disk(): string
    {
        $default = (string) config('filesystems.default', 'public');

        return $default === 'local' ? 'public' : $default;
    }

    /** @return array{id: string, url: string} */
    public function store(Business $business, UploadedFile $file): array
    {
        $extension = SafeUploadExtension::for($file, 'banner');
        $id = (string) Str::uuid();
        $contents = (string) file_get_contents($file->getRealPath());

        $webp = $extension === 'webp' ? null : $this->toWebp($contents);
        if ($webp !== null) {
            $contents = $webp;
            $extension = 'webp';
        }

        Storage::disk($this->disk())->put($this->path($business->id, $id, $extension), $contents, ['visibility' => 'private']);

        return ['id' => $id, 'url' => $this->urlFor($business, $id)];
    }

    public function urlFor(Business $business, string $id): string
    {
        return url('/api/v1/media/website-banners/'.$business->id.'/'.$id).'?v='.substr(md5($id), 0, 10);
    }

    public function pathFor(Business $business, string $id): ?string
    {
        return $this->findPath((string) $business->id, $id);
    }

    public function exists(Business $business, string $id): bool
    {
        return $this->findPath((string) $business->id, $id) !== null;
    }

    public function delete(Business $business, string $id): void
    {
        $path = $this->findPath((string) $business->id, $id);
        if ($path === null) {
            return;
        }
        try {
            Storage::disk($this->disk())->delete($path);
        } catch (\Throwable $e) {
            Log::warning('Website banner could not be deleted', ['path' => $path, 'error' => class_basename($e)]);
        }
    }

    public function response(string $businessId, string $id): ?StreamedResponse
    {
        $path = $this->findPath($businessId, $id);
        if ($path === null) {
            return null;
        }

        // The id never changes for a given picture, so it can be cached for a year. Only ever shown inside <img>.
        return Storage::disk($this->disk())->response($path, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    /** Deletes files no saved banner list refers to and that are older than $olderThan. Returns how many were removed. */
    public function purgeAbandoned(CarbonInterface $olderThan): int
    {
        $disk = Storage::disk($this->disk());
        $removed = 0;
        $referenced = [];

        foreach ($disk->allFiles('website-banners') as $path) {
            $parts = explode('/', $path);
            if (count($parts) !== 3) {
                continue;
            }
            [, $businessId, $file] = $parts;
            $id = pathinfo($file, PATHINFO_FILENAME);

            if (! isset($referenced[$businessId])) {
                $business = Business::withoutGlobalScopes()->find($businessId);
                $banners = $business ? (($business->metadata ?? [])['website']['banners'] ?? []) : [];
                $referenced[$businessId] = is_array($banners) ? array_column(array_filter($banners, 'is_array'), 'id') : [];
            }

            if (in_array($id, $referenced[$businessId], true) || $disk->lastModified($path) >= $olderThan->getTimestamp()) {
                continue;
            }
            try {
                $disk->delete($path);
                $removed++;
            } catch (\Throwable $e) {
                Log::warning('Abandoned website banner could not be deleted', ['path' => $path, 'error' => class_basename($e)]);
            }
        }

        return $removed;
    }

    private function path(string $businessId, string $id, string $extension): string
    {
        return 'website-banners/'.$businessId.'/'.$id.'.'.$extension;
    }

    /** The stored file for this id, or null. Both ids must look like uuids, so no other path can be reached. */
    private function findPath(string $businessId, string $id): ?string
    {
        if (! Str::isUuid($businessId) || ! Str::isUuid($id)) {
            return null;
        }
        $disk = Storage::disk($this->disk());
        foreach (self::EXTENSIONS as $extension) {
            $path = $this->path($businessId, $id, $extension);
            if ($disk->exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Smaller WebP copy (at most 1200 px wide, never enlarged), or null when this server cannot convert (the original is kept). */
    private function toWebp(string $contents): ?string
    {
        if (! function_exists('imagewebp') || ! function_exists('imagecreatefromstring')) {
            return null;
        }
        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            return null;
        }
        try {
            if (imagesx($image) > self::MAX_WIDTH) {
                $scaled = imagescale($image, self::MAX_WIDTH);
                if ($scaled !== false) {
                    imagedestroy($image);
                    $image = $scaled;
                }
            }
            imagepalettetotruecolor($image);
            imagealphablending($image, true);
            imagesavealpha($image, true);
            ob_start();
            $ok = imagewebp($image, null, 82);
            $data = (string) ob_get_clean();

            return $ok && $data !== '' ? $data : null;
        } finally {
            imagedestroy($image);
        }
    }
}
