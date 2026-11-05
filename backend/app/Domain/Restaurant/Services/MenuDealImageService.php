<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuDeal;
use App\Support\SafeUploadExtension;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A deal's picture, uploaded by the restaurant. Same rules as a dish picture (MenuItemImageService): the file lives in
 * our storage (S3 in production) and everyone uses one stable address: /api/v1/media/menu-deals/{id}.
 */
class MenuDealImageService
{
    public const MAX_BYTES = MenuItemImageService::MAX_BYTES;

    public const MAX_PIXELS = MenuItemImageService::MAX_PIXELS;

    private function disk(): string
    {
        $default = (string) config('filesystems.default', 'public');

        return $default === 'local' ? 'public' : $default;
    }

    /** Stores the upload as the deal's picture and removes the one it replaces. */
    public function store(MenuDeal $deal, UploadedFile $file): MenuDeal
    {
        $extension = SafeUploadExtension::for($file, 'image');
        if ($file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['image' => ['The picture is larger than 5 MB.']]);
        }
        $size = @getimagesize($file->getRealPath());
        if ($size === false || max($size[0], $size[1]) > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['image' => ['This is not a usable picture (or it is larger than '.self::MAX_PIXELS.' pixels).']]);
        }

        $disk = $this->disk();
        $path = 'menu-deals/'.$deal->business_id.'/'.Str::uuid().'.'.$extension;
        Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']);

        $old = [$deal->image_disk, $deal->image_path];
        $deal->forceFill(['image_disk' => $disk, 'image_path' => $path])->save();
        $this->removeFile(...$old);

        return $deal;
    }

    public function remove(MenuDeal $deal): MenuDeal
    {
        $old = [$deal->image_disk, $deal->image_path];
        $deal->forceFill(['image_disk' => null, 'image_path' => null])->save();
        $this->removeFile(...$old);

        return $deal;
    }

    /** Deletes the stored files of deals that are being deleted. */
    public function forget(iterable $deals): void
    {
        foreach ($deals as $deal) {
            $this->removeFile($deal->image_disk, $deal->image_path);
        }
    }

    public function response(MenuDeal $deal): ?StreamedResponse
    {
        if (empty($deal->image_path)) {
            return null;
        }
        $disk = $deal->image_disk ?: $this->disk();
        if (! Storage::disk($disk)->exists($deal->image_path)) {
            return null;
        }

        // The address carries ?v=…, which changes with every new picture, so it can be cached for a year.
        return Storage::disk($disk)->response($deal->image_path, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function removeFile(?string $disk, ?string $path): void
    {
        if (empty($path)) {
            return;
        }
        try {
            Storage::disk($disk ?: $this->disk())->delete($path);
        } catch (\Throwable $e) {
            Log::warning('Deal picture could not be deleted', ['path' => $path, 'error' => class_basename($e)]);
        }
    }
}
