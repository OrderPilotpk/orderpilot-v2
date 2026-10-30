<?php

namespace App\Console\Commands;

use App\Domain\AI\Financial\AiProviderCallFinancializer;
use App\Domain\AI\Pricing\ProviderCallPricingService;
use App\Models\AiProviderCall;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/**
 * Prices Bedrock calls that were recorded while Bedrock pricing was switched off (cost_status 'unresolved').
 * Needs ai.bedrock.pricing_enabled. Calls of a model without a configured rate stay unresolved.
 */
class AiPriceBedrockCallsCommand extends Command
{
    protected $signature = 'ai:price-bedrock-calls
        {--since= : Only calls started on or after this date (default: 30 days ago)}
        {--limit=2000 : Maximum calls to process}
        {--dry-run : Only report what would be priced}';

    protected $description = 'Price finalized Bedrock calls that are still unresolved, using the configured Bedrock rate table';

    public function handle(ProviderCallPricingService $pricing, AiProviderCallFinancializer $financializer): int
    {
        if (! Config::get('ai.bedrock.pricing_enabled')) {
            $this->error('Bedrock pricing is off. Set AI_BEDROCK_PRICING_ENABLED=true first.');

            return self::FAILURE;
        }

        $since = $this->option('since') ? Carbon::parse((string) $this->option('since')) : now()->subDays(30);
        $query = AiProviderCall::withoutGlobalScopes()
            ->where('provider', 'bedrock')
            ->where('metering_state', AiProviderCall::METERING_STATE_FINALIZED)
            ->where('cost_status', 'unresolved')
            ->where('started_at', '>=', $since)
            ->orderBy('started_at')
            ->limit(max(1, (int) $this->option('limit')));

        $priced = 0;
        $stillUnresolved = 0;
        $byModel = [];
        foreach ($query->get() as $call) {
            if ($this->option('dry-run')) {
                $byModel[$call->actual_model ?: $call->requested_model] = ($byModel[$call->actual_model ?: $call->requested_model] ?? 0) + 1;

                continue;
            }
            $call = $pricing->price($call);
            if ($call->cost_status === 'calculated') {
                $financializer->financialize($call->refresh());
                $priced++;
            } else {
                $stillUnresolved++;
            }
        }

        if ($this->option('dry-run')) {
            foreach ($byModel as $model => $count) {
                $this->line("{$count} call(s) of {$model} would be priced");
            }
            $this->info('Dry run: nothing changed.');

            return self::SUCCESS;
        }

        $this->info("Priced {$priced} call(s); {$stillUnresolved} stay unresolved (no rate or no usage).");

        return self::SUCCESS;
    }
}
