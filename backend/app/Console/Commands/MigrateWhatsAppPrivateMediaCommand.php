<?php

namespace App\Console\Commands;

use App\Models\Message;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class MigrateWhatsAppPrivateMediaCommand extends Command
{
    protected $signature = 'whatsapp:migrate-private-media {--dry-run : Simulate migration without moving files or updating DB}';
    protected $description = 'Idempotently migrate historical public WhatsApp media to private storage';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $this->info("Starting WhatsApp private media migration" . ($dryRun ? " (DRY RUN)" : "") . "...");

        $messages = Message::where(function ($q) {
            $q->whereNotNull('metadata->media_url')
              ->orWhereNotNull('metadata->voice_file_path')
              ->orWhereNotNull('metadata->image_base64')
              ->orWhereNotNull('metadata->audio_base64')
              ->orWhereNotNull('metadata->doc_base64');
        })->get();

        $this->info("Found {$messages->count()} message candidates for inspection/migration.");

        $migratedCount = 0;
        $cleanedBase64Count = 0;
        $failedCount = 0;

        foreach ($messages as $message) {
            $metadata = $message->metadata ?? [];
            $modified = false;
            $businessId = $message->business_id;

            // 1. Clean duplicated Base64 strings from metadata
            if (isset($metadata['image_base64']) || isset($metadata['audio_base64']) || isset($metadata['doc_base64'])) {
                unset($metadata['image_base64'], $metadata['audio_base64'], $metadata['doc_base64']);
                $modified = true;
                $cleanedBase64Count++;
            }

            // 2. Check for public media files
            $publicFilePath = null;
            $publicUrl = $metadata['media_url'] ?? null;
            $voicePath = $metadata['voice_file_path'] ?? null;

            if ($voicePath && file_exists($voicePath)) {
                $publicFilePath = $voicePath;
            } elseif ($publicUrl && str_contains($publicUrl, '/storage/')) {
                $relative = substr($publicUrl, strpos($publicUrl, '/storage/') + 9);
                $candidate = storage_path("app/public/{$relative}");
                if (file_exists($candidate)) {
                    $publicFilePath = $candidate;
                }
            }

            if ($publicFilePath && file_exists($publicFilePath)) {
                $fileName = basename($publicFilePath);
                $privateDir = storage_path("app/private/whatsapp_media/{$businessId}");
                $privateDestination = "{$privateDir}/{$fileName}";
                $privateRelativePath = "whatsapp_media/{$businessId}/{$fileName}";

                if (!$dryRun) {
                    if (!file_exists($privateDir)) {
                        mkdir($privateDir, 0755, true);
                    }

                    // Copy file to private storage
                    copy($publicFilePath, $privateDestination);

                    // Byte size verification
                    $publicSize = filesize($publicFilePath);
                    $privateSize = file_exists($privateDestination) ? filesize($privateDestination) : -1;

                    if ($privateSize === $publicSize && $publicSize >= 0) {
                        $metadata['media_path'] = $privateRelativePath;
                        unset($metadata['voice_file_path']);
                        $metadata['media_url'] = "/api/v1/conversations/{$message->conversation_id}/messages/{$message->id}/media";
                        $modified = true;

                        // Delete public copy ONLY after verification
                        unlink($publicFilePath);
                        $migratedCount++;
                    } else {
                        $this->error("Byte size mismatch for message {$message->id}: public={$publicSize}, private={$privateSize}");
                        $failedCount++;
                        continue;
                    }
                } else {
                    $migratedCount++;
                }
            }

            if ($modified && !$dryRun) {
                $message->metadata = $metadata;
                $message->save();
            }
        }

        $this->info("WhatsApp media migration completed: {$migratedCount} files migrated, {$cleanedBase64Count} base64 payloads purged, {$failedCount} failed.");

        return $failedCount > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
