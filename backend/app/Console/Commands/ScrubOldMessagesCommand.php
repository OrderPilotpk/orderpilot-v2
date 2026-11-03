<?php

namespace App\Console\Commands;

use App\Models\Message;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ScrubOldMessagesCommand extends Command
{
    public const PLACEHOLDER = '[removed after retention period]';

    protected $signature = 'messages:scrub-old
        {--days= : Keep message text this many days (default: services.whatsapp_gateway.message_retention_days, 90)}
        {--limit=20000 : Maximum messages to scrub in one run}
        {--dry-run : Only count the messages that would be scrubbed}';

    protected $description = 'Replace the text and stored voice data of messages older than the retention period. Rows stay, so conversations, orders and counts are unaffected.';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('services.whatsapp_gateway.message_retention_days', 90));
        if ($days < 1) {
            $this->info('Message retention is switched off (days < 1); nothing to do.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days);
        $limit = max(1, (int) $this->option('limit'));
        $dry = (bool) $this->option('dry-run');
        $scrubbed = 0;

        $query = Message::withoutGlobalScopes()
            ->where('created_at', '<', $cutoff)
            ->whereNull('metadata->retention_scrubbed');

        $query->chunkById(500, function ($messages) use (&$scrubbed, $limit, $dry, $cutoff) {
            foreach ($messages as $message) {
                if ($scrubbed >= $limit) {
                    return false;
                }
                $scrubbed++;
                if ($dry) {
                    continue;
                }

                $metadata = is_array($message->metadata) ? $message->metadata : [];
                // The voice note itself and the path it was saved under; images and documents stay because
                // they can be the payment receipt an order refers to.
                unset($metadata['audio_base64'], $metadata['voice_file_path'], $metadata['transcript'], $metadata['transcription']);
                $metadata['retention_scrubbed'] = $cutoff->toIso8601String();

                $message->forceFill([
                    'content' => $message->content === null || $message->content === '' ? $message->content : self::PLACEHOLDER,
                    'metadata' => $metadata,
                ])->saveQuietly();
            }

            return true;
        });

        $this->info(($dry ? 'Would scrub ' : 'Scrubbed ')."{$scrubbed} messages older than {$days} days.");
        if (! $dry && $scrubbed > 0) {
            Log::info("Message retention: scrubbed {$scrubbed} messages older than {$days} days.");
        }

        return self::SUCCESS;
    }
}
