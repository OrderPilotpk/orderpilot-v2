<?php

namespace App\Domain\AI\Pricing;

use App\Models\AiProviderCall;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProviderCallPricingService
{
    public function __construct(
        private readonly AiPricingVersionResolver $resolver,
        private readonly GeminiProviderCostCalculator $calculator,
    ) {}

    public function price(AiProviderCall $call): AiProviderCall
    {
        if ($call->metering_state !== AiProviderCall::METERING_STATE_FINALIZED) {
            return $call;
        }

        if ($call->cost_status === 'calculated') {
            return $call;
        }

        try {
            if (! $this->hasUsage($call)) {
                return $this->update($call, ['cost_status' => 'no_usage', 'priced_at' => now(), 'pricing_error' => null]);
            }

            if ($call->provider === 'bedrock') {
                if (! Config::get('ai.bedrock.pricing_enabled')) {
                    return $this->update($call, [
                        'cost_status' => 'unresolved',
                        'priced_at' => null,
                        'pricing_error' => 'Bedrock pricing is not enabled in Phase 2.',
                    ]);
                }

                $result = app(BedrockProviderCostCalculator::class)->calculate($call);

                return $this->update($call, [
                    'provider_cost_usd' => $result->totalUsd,
                    'cost_status' => 'calculated',
                    'cost_breakdown' => $result->toBreakdown(),
                    'priced_at' => now(),
                    'pricing_error' => null,
                ]);
            }

            if ($call->provider !== 'gemini') {
                throw new PricingResolutionException('Provider cost calculator is unavailable for this provider.');
            }

            $resolved = $this->resolver->resolve($call);
            $result = $this->calculator->calculate($call, $resolved['pricing_version'], $resolved['model_id']);

            return $this->update($call, [
                'pricing_version_id' => $resolved['pricing_version']->id,
                'provider_cost_usd' => $result->totalUsd,
                'cost_status' => 'calculated',
                'cost_breakdown' => $result->toBreakdown(),
                'priced_at' => now(),
                'pricing_error' => null,
            ]);
        } catch (Throwable $e) {
            $message = mb_substr(SensitiveDataRedactor::redact($e->getMessage()), 0, 1000);
            Log::warning('AI provider call pricing unresolved: '.$message, ['provider_call_id' => $call->id]);

            return $this->update($call, [
                'cost_status' => str_contains($message, 'no billable usage') ? 'no_usage' : 'unresolved',
                'pricing_error' => $message,
            ]);
        }
    }

    private function hasUsage(AiProviderCall $call): bool
    {
        foreach (['input_tokens', 'output_tokens', 'thinking_tokens', 'cached_input_tokens', 'tool_use_prompt_tokens', 'audio_input_tokens', 'audio_output_tokens', 'total_tokens'] as $field) {
            if ($call->{$field} !== null && (int) $call->{$field} > 0) {
                return true;
            }
        }

        return false;
    }

    private function update(AiProviderCall $call, array $values): AiProviderCall
    {
        $call->forceFill($values)->save();

        return $call->refresh();
    }
}
