<?php

namespace App\Console\Commands;

use App\Models\WhatsAppGatewayEvent;
use App\Services\GatewayEventProcessor;
use Illuminate\Console\Command;

class ScrubWhatsAppGatewayEventsCommand extends Command
{
    protected $signature = 'whatsapp:scrub-gateway-events {--dry-run : Only count the events that would change}';

    protected $description = 'Remove customer text, names, raw Meta objects and full phone numbers from audit events stored before they were sanitised (safe to run again).';

    public function handle(GatewayEventProcessor $processor): int
    {
        $changed = 0;
        $seen = 0;

        WhatsAppGatewayEvent::query()->chunkById(500, function ($events) use ($processor, &$changed, &$seen) {
            foreach ($events as $event) {
                $seen++;
                $payload = is_array($event->payload) ? $event->payload : [];
                $clean = $processor->sanitizePayload($payload);
                if ($clean === $payload) {
                    continue;
                }
                $changed++;
                if (! $this->option('dry-run')) {
                    $event->forceFill(['payload' => $clean])->saveQuietly();
                }
            }
        });

        $this->info(($this->option('dry-run') ? 'Would scrub ' : 'Scrubbed ')."{$changed} of {$seen} gateway events.");

        return self::SUCCESS;
    }
}
