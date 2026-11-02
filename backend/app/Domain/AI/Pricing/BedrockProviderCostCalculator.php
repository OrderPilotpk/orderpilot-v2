<?php

namespace App\Domain\AI\Pricing;

use App\Models\AiProviderCall;
use Illuminate\Support\Facades\Config;

/**
 * Dollar cost of one Bedrock Converse call from its recorded token usage and the rate table in
 * config('ai.bedrock.pricing'). Converse reports `inputTokens` without the tokens read from or written to
 * the prompt cache, so the four components are simply added. A model without a rate throws; a price is
 * never guessed.
 */
class BedrockProviderCostCalculator
{
    public function calculate(AiProviderCall $call): ProviderCostResult
    {
        $model = (string) ($call->actual_model ?: $call->requested_model);
        $table = (array) Config::get('ai.bedrock.pricing.rates', []);
        $rates = $table[$model] ?? null;
        if (! is_array($rates)) {
            throw new PricingResolutionException("No Bedrock rate is configured for model '{$model}'. Add it to ai.bedrock.pricing.rates.");
        }

        $input = $this->count($call->input_tokens);
        $output = $this->count($call->output_tokens);
        $cacheRead = $this->count($call->cached_input_tokens);
        $cacheWrite = $this->count(((array) $call->raw_usage_metadata)['cacheWriteInputTokens'] ?? null);

        if (($input + $output + $cacheRead + $cacheWrite) === 0) {
            throw new PricingResolutionException('Provider call contains no billable usage.');
        }

        $threshold = (int) Config::get('ai.bedrock.pricing.long_context_threshold', 100000);
        if (isset($rates['long_context']) && ($input + $cacheRead + $cacheWrite) > $threshold) {
            $rates = $rates['long_context'];
        }

        $components = [
            'input' => DecimalMath::multiplyPerMillion($input, $this->rate($rates, 'input')),
            'output' => DecimalMath::multiplyPerMillion($output, $this->rate($rates, 'output')),
            'cache_read' => DecimalMath::multiplyPerMillion($cacheRead, $this->rate($rates, 'cache_read')),
            'cache_write' => DecimalMath::multiplyPerMillion($cacheWrite, $this->rate($rates, 'cache_write')),
        ];
        $total = '0';
        foreach ($components as $component) {
            $total = DecimalMath::add($total, $component);
        }

        return new ProviderCostResult(
            'USD',
            $model,
            (string) Config::get('ai.bedrock.pricing.version', 'unversioned'),
            ['input' => $input, 'output' => $output, 'cache_read' => $cacheRead, 'cache_write' => $cacheWrite],
            ['input' => $this->rate($rates, 'input'), 'output' => $this->rate($rates, 'output'), 'cache_read' => (string) ($rates['cache_read'] ?? '0'), 'cache_write' => (string) ($rates['cache_write'] ?? '0')],
            $components,
            $total,
        );
    }

    private function count(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /** Input and output rates are mandatory; a model that never uses the prompt cache may omit its two rates. */
    private function rate(array $rates, string $key): string
    {
        if (isset($rates[$key]) && is_numeric($rates[$key])) {
            return (string) $rates[$key];
        }
        if (in_array($key, ['input', 'output'], true)) {
            throw new PricingResolutionException("The Bedrock rate table has no numeric '{$key}' rate for this model.");
        }

        return '0';
    }
}
