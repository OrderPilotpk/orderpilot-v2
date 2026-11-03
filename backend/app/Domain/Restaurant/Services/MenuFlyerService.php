<?php

namespace App\Domain\Restaurant\Services;

use App\Models\MenuFlyer;
use App\Support\SafeUploadExtension;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MenuFlyerService
{
    /**
     * Get the default configured storage disk for menu flyers.
     */
    public function getDefaultDisk(): string
    {
        $default = (string) config('filesystems.default', 'public');

        return $default === 'local' ? 'public' : $default;
    }

    /**
     * Store a new uploaded menu flyer securely using the configured storage disk.
     */
    public function storeFlyer(UploadedFile $file, string $businessId, ?string $disk = null): MenuFlyer
    {
        $targetDisk = $disk ?: $this->getDefaultDisk();
        $extension = SafeUploadExtension::for($file, 'file', [...SafeUploadExtension::IMAGES, 'pdf']);
        $originalName = $file->getClientOriginalName();
        $mimeType = $file->getMimeType() ?: 'application/octet-stream';
        $fileSize = $file->getSize();

        $filename = Str::uuid().'.'.$extension;
        $filePath = 'menu-flyers/'.$filename;

        // Store file on configured persistent disk
        Storage::disk($targetDisk)->putFileAs('menu-flyers', $file, $filename);

        // Store canonical durable URL or path in DB without presigned parameters
        $fileUrl = $targetDisk === 's3'
            ? 'menu-flyers/'.$filename
            : asset('storage/'.$filePath);

        return MenuFlyer::create([
            'business_id' => $businessId,
            'storage_disk' => $targetDisk,
            'original_name' => $originalName,
            'file_path' => $filePath,
            'file_url' => $fileUrl,
            'file_size' => $fileSize,
            'mime_type' => $mimeType,
            'extension' => $extension,
            'status' => 'ready',
        ]);
    }

    /**
     * Get all usable, verified menu flyers for a business.
     * Verifies that physical objects actually exist on persistent storage.
     *
     * @return Collection<int, MenuFlyer>
     */
    public function getUsableFlyers(string $businessId): Collection
    {
        $flyers = MenuFlyer::where('business_id', $businessId)
            ->where('status', 'ready')
            ->latest()
            ->get();

        $usable = collect();

        foreach ($flyers as $flyer) {
            if ($this->isUsable($flyer)) {
                // Ensure file_url is dynamically generated with fresh presigned URL for current disk configuration
                $flyer->file_url = $this->getDeliverableUrl($flyer);
                $usable->push($flyer);
            } else {
                Log::warning("MenuFlyerService: Flyer object {$flyer->id} is missing from persistent storage disk [{$flyer->storage_disk}]. Marking status=missing.");
                $flyer->update(['status' => 'missing']);
            }
        }

        return $usable;
    }

    /**
     * Check if the flyer's physical storage object actually exists on the configured disk.
     * Includes safe fallback & repair migration for legacy records.
     */
    public function isUsable(MenuFlyer $flyer): bool
    {
        $disk = $flyer->storage_disk ?: $this->getDefaultDisk();

        // 1. Direct check on assigned storage disk
        if (Storage::disk($disk)->exists($flyer->file_path)) {
            return true;
        }

        // 2. Safe fallback check on public disk for legacy uploads
        if ($disk !== 'public' && Storage::disk('public')->exists($flyer->file_path)) {
            // Attempt repair/migration to configured persistent disk if S3 is active
            if ($disk === 's3') {
                try {
                    $content = Storage::disk('public')->get($flyer->file_path);
                    if ($content !== null) {
                        Storage::disk('s3')->put($flyer->file_path, $content);
                        $flyer->update(['storage_disk' => 's3']);
                        Log::info("MenuFlyerService: Migrated legacy local flyer {$flyer->id} to S3 persistent storage.");

                        return true;
                    }
                } catch (\Throwable $e) {
                    Log::error("MenuFlyerService: Migration of flyer {$flyer->id} to S3 failed: ".$e->getMessage());
                }
            }

            return true; // Exists on public disk
        }

        // 3. Fallback check on local disk
        if ($disk !== 'local' && Storage::disk('local')->exists($flyer->file_path)) {
            return true;
        }

        return false;
    }

    /**
     * Generate deliverable public or signed URL for a menu flyer object.
     */
    public function getDeliverableUrl(MenuFlyer $flyer): string
    {
        $disk = $flyer->storage_disk ?: $this->getDefaultDisk();

        return $this->generateUrl($disk, $flyer->file_path);
    }

    /**
     * Generate URL for a file path on a given storage disk.
     */
    public function generateUrl(string $disk, string $filePath): string
    {
        if ($disk === 's3') {
            // If custom AWS_URL / CloudFront is configured
            $s3Url = config('filesystems.disks.s3.url');
            if (! empty($s3Url)) {
                return rtrim($s3Url, '/').'/'.ltrim($filePath, '/');
            }

            try {
                // For private S3 buckets, generate a presigned temporary URL at delivery time
                return Storage::disk('s3')->temporaryUrl(
                    $filePath,
                    now()->addMinutes(30)
                );
            } catch (\Throwable $e) {
                Log::error('MenuFlyerService: S3 temporaryUrl generation exception: '.$e->getMessage());
                try {
                    return Storage::disk('s3')->url($filePath);
                } catch (\Throwable $ex) {
                    Log::error('MenuFlyerService: S3 url fallback exception: '.$ex->getMessage());
                }
            }
        }

        // Default local/public storage URL fallback
        return asset('storage/'.ltrim($filePath, '/'));
    }

    /**
     * Delete a menu flyer and remove physical file from assigned storage disk.
     */
    public function deleteFlyer(MenuFlyer $flyer): bool
    {
        $disk = $flyer->storage_disk ?: $this->getDefaultDisk();

        if (Storage::disk($disk)->exists($flyer->file_path)) {
            Storage::disk($disk)->delete($flyer->file_path);
        }

        // Also clean up legacy public disk copy if present
        if ($disk !== 'public' && Storage::disk('public')->exists($flyer->file_path)) {
            Storage::disk('public')->delete($flyer->file_path);
        }

        return (bool) $flyer->delete();
    }

    /**
     * Normalize file extension and MIME type into logical transport media type.
     * Logical Types: 'image', 'document', 'video', 'audio'.
     */
    public function normalizeMediaType(?string $extension, ?string $mimeType): string
    {
        $ext = strtolower(trim((string) $extension));
        $mime = strtolower(trim((string) $mimeType));

        if ($ext === 'pdf' || str_contains($mime, 'pdf') || str_contains($mime, 'document')) {
            return 'document';
        }

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) || str_starts_with($mime, 'image/')) {
            return 'image';
        }

        if (in_array($ext, ['mp4', 'mov', 'avi', 'mkv', 'webm'], true) || str_starts_with($mime, 'video/')) {
            return 'video';
        }

        if (in_array($ext, ['mp3', 'ogg', 'wav', 'aac', 'm4a'], true) || str_starts_with($mime, 'audio/')) {
            return 'audio';
        }

        return 'image';
    }
}
