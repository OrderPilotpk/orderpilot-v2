<?php

namespace App\Console\Commands;

use App\Domain\AI\Pricing\GeminiModelDiscoveryService;
use Illuminate\Console\Command;

class AiGeminiModelDiscoveryCommand extends Command
{
    protected $signature = 'ai:discover-gemini-models';

    protected $description = 'Discover Gemini provider models without changing pricing or enabling unknown models';

    public function handle(GeminiModelDiscoveryService $sync): int
    {
        $this->line(json_encode($sync->sync(), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
