<?php

namespace App\Console\Commands;

use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppMessageSend;
use Illuminate\Console\Command;

/**
 * Bounded retention for captured Meta billing facts (Phase 5): deletes rows received more than
 * services.meta.billing_capture_retention_days ago (default 400, minimum 30). These rows hold no message content, names or
 * numbers (only a keyed recipient hash and a calling code), but they are still not kept indefinitely.
 *
 * Idempotent and chunked; --dry-run only counts. It never touches messages, wallets or any other table.
 */
class PruneWhatsAppBillingEventsCommand extends Command
{
    protected $signature = 'whatsapp:prune-billing-events {--dry-run : Count what would be deleted, delete nothing}';

    protected $description = 'Delete captured WhatsApp billing facts older than the retention period';

    public function handle(): int
    {
        $days = max(30, (int) config('services.meta.billing_capture_retention_days', 400));
        $cutoff = now()->subDays($days);
        $query = WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('received_at', '<', $cutoff);

        if ($this->option('dry-run')) {
            $this->info("Would delete {$query->count()} billing fact(s) received before {$cutoff->toIso8601String()} (retention {$days} days).");

            return self::SUCCESS;
        }

        $deleted = 0;
        do {
            $ids = (clone $query)->limit(1000)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : WhatsAppMessageBillingEvent::withoutGlobalScopes()->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        // The one-line records of sent messages (used only for counting) follow the same retention.
        do {
            $sendIds = WhatsAppMessageSend::query()->where('sent_at', '<', $cutoff)->limit(1000)->pluck('id');
            $deleted += $sendIds->isEmpty() ? 0 : WhatsAppMessageSend::query()->whereIn('id', $sendIds)->delete();
        } while ($sendIds->count() === 1000);

        $this->info("Deleted {$deleted} billing fact(s) received before {$cutoff->toIso8601String()} (retention {$days} days).");

        return self::SUCCESS;
    }
}
