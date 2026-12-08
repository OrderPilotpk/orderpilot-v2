<?php

namespace App\Services;

use App\Models\Business;
use App\Support\SafeUploadExtension;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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

    /** Files one restaurant may have in storage at once: its five banners, plus uploads waiting to be saved or swapped in. */
    public const MAX_STORED = 10;

    /** The longest side a picture may have. Read from the header, so a small file that unpacks to a huge image is refused before it is decoded. */
    public const MAX_PIXELS = 6000;

    private function disk(): string
    {
        $default = (string) config('filesystems.default', 'public');

        return $default === 'local' ? 'public' : $default;
    }

    /** @return array{id: string, url: string} */
    public function store(Business $business, UploadedFile $file): array
    {
        $extension = SafeUploadExtension::for($file, 'banner');
        $size = @getimagesize($file->getRealPath());
        if ($size === false || max($size[0], $size[1]) > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['image' => ['This is not a usable picture (or it is larger than '.self::MAX_PIXELS.' pixels).']]);
        }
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

    /** How many banner files this business has in storage (saved or not). */
    public function count(Business $business): int
    {
        return count(Storage::disk($this->disk())->files('website-banners/'.$business->id));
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

    /**
     * What an EXIF orientation (1-8) asks for, as [counter-clockwise degrees to turn, mirror]: mirror ('h' or 'v') is applied first.
     * Phones store the picture unturned and note the turn in EXIF; the WebP copy drops EXIF, so the turn must be applied.
     *
     * @return array{0: int, 1: string|null}
     */
    public static function orientationSteps(int $orientation): array
    {
        return match ($orientation) {
            2 => [0, 'h'],
            3 => [180, null],
            4 => [0, 'v'],
            5 => [90, 'h'],
            6 => [-90, null],
            7 => [-90, 'h'],
            8 => [90, null],
            default => [0, null],
        };
    }

    private function orientationOf(string $contents): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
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
            [$turn, $mirror] = self::orientationSteps($this->orientationOf($contents));
            if ($mirror !== null) {
                imageflip($image, $mirror === 'h' ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
            }
            if ($turn !== 0) {
                $turned = imagerotate($image, $turn, 0);
                if ($turned !== false) {
                    imagedestroy($image);
                    $image = $turned;
                }
            }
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
