<?php

namespace App\Console\Commands;

use App\Models\WhatsAppGatewayEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneWhatsAppGatewayEventsCommand extends Command
{
    protected $signature = 'whatsapp:prune-gateway-events {--days= : Number of days of audit events to retain (default: 14)}';

    protected $description = 'Prune old processed and duplicate WhatsApp gateway audit events';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('services.whatsapp_gateway.event_retention_days', 14));
        $cutoff = now()->subDays($days);

        $this->info("Pruning WhatsApp gateway events older than {$days} days (cutoff: {$cutoff->toIso8601String()})...");

        $deletedCount = WhatsAppGatewayEvent::where('created_at', '<', $cutoff)
            ->whereIn('status', ['processed', 'duplicate_ignored', 'ignored'])
            ->delete();

        // Events that failed or never finished are kept longer for debugging, but not forever.
        $failedDays = (int) config('services.whatsapp_gateway.failed_event_retention_days', 90);
        $deletedCount += WhatsAppGatewayEvent::where('created_at', '<', now()->subDays($failedDays))->delete();

        $this->info("Pruned {$deletedCount} old gateway audit events.");

        Log::info("Pruned {$deletedCount} old WhatsApp gateway events older than {$days} days.");

        return Command::SUCCESS;
    }
}
