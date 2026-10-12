<?php

namespace App\Console\Commands;

use App\Domain\AI\Pricing\AiPricingReadinessService;
use Illuminate\Console\Command;

class AiPricingReadinessCommand extends Command
{
    protected $signature = 'ai:pricing-readiness';

    protected $description = 'Audit runtime Gemini models against the approved pricing catalog';

    public function handle(AiPricingReadinessService $readiness): int
    {
        $this->line('Configured/fallback runtime models:');
        $allReady = true;
        foreach ($readiness->audit() as $row) {
            $catalog = $row['catalog'] ? 'yes' : 'no';
            $pricing = $row['active_pricing'] ? 'yes' : 'no';
            if ($row['dynamic_alias']) {
                $this->line("{$row['model']}  dynamic alias: intentional (requires actual_model/modelVersion)");

                continue;
            }
            $this->line("{$row['model']}  catalog: {$catalog}  active pricing: {$pricing}");
            $allReady = $allReady && $row['catalog'] && $row['active_pricing'];
        }

        return $allReady ? self::SUCCESS : self::FAILURE;
    }
}
