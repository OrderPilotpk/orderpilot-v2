<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuItem;
use App\Support\SafeUploadExtension;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A dish's picture, uploaded by the restaurant. The file lives in our storage (S3 in production); everyone, the
 * dashboard, the web menu and the table QR menu, uses one stable address: /api/v1/media/menu-items/{id}.
 */
class MenuItemImageService
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Larger than any phone photo needs to be; stops absurd files (decompression bombs). */
    public const MAX_PIXELS = 6000;

    private function disk(): string
    {
        $default = (string) config('filesystems.default', 'public');

        return $default === 'local' ? 'public' : $default;
    }

    /** Stores the upload as the dish's picture and removes the one it replaces. */
    public function store(MenuItem $item, UploadedFile $file): MenuItem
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
        $path = 'menu-items/'.$item->business_id.'/'.Str::uuid().'.'.$extension;
        Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']);

        $old = [$item->image_disk, $item->image_path];
        $item->forceFill(['image_disk' => $disk, 'image_path' => $path])->save();
        $this->removeFile(...$old);

        return $item;
    }

    /** Removes the dish picture: the uploaded file, and also a link entered before uploads existed. */
    public function remove(MenuItem $item): MenuItem
    {
        $old = [$item->image_disk, $item->image_path];
        $item->forceFill(['image_disk' => null, 'image_path' => null, 'image_url' => null])->save();
        $this->removeFile(...$old);

        return $item;
    }

    /** Deletes the stored files of dishes that are being deleted. */
    public function forget(iterable $items): void
    {
        foreach ($items as $item) {
            $this->removeFile($item->image_disk, $item->image_path);
        }
    }

    public function response(MenuItem $item): ?StreamedResponse
    {
        if (empty($item->image_path)) {
            return null;
        }
        $disk = $item->image_disk ?: $this->disk();
        if (! Storage::disk($disk)->exists($item->image_path)) {
            return null;
        }

        // The address carries ?v=…, which changes with every new picture, so it can be cached for a year.
        return Storage::disk($disk)->response($item->image_path, null, [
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
            Log::warning('Menu item picture could not be deleted', ['path' => $path, 'error' => class_basename($e)]);
        }
    }
}
