<?php

namespace App\Console\Commands;

use App\Domain\AI\Pricing\AiPricingCatalogSyncService;
use Illuminate\Console\Command;

class AiPricingCatalogSyncCommand extends Command
{
    protected $signature = 'ai:sync-pricing-catalog';

    protected $description = 'Synchronize the versioned official Gemini Standard pricing catalog';

    public function handle(AiPricingCatalogSyncService $sync): int
    {
        $summary = $sync->sync();
        foreach (['models', 'pricing_versions'] as $section) {
            $values = $summary[$section];
            $parts = [];
            foreach ($values as $key => $value) {
                $parts[] = "{$key}={$value}";
            }
            $this->line($section.': '.implode(', ', $parts));
        }

        return self::SUCCESS;
    }
}
