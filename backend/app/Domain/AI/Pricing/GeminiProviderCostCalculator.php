<?php

namespace App\Domain\AI\Pricing;

use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;

class GeminiProviderCostCalculator
{
    public function calculate(AiProviderCall $call, AiModelPricingVersion $pricingVersion, string $modelId): ProviderCostResult
    {
        $pricing = (array) $pricingVersion->pricing_data;
        $input = $this->count($call->input_tokens);
        $cached = $this->count($call->cached_input_tokens);
        $audioInput = $this->count($call->audio_input_tokens);
        $output = $this->count($call->output_tokens);
        $thinking = $this->count($call->thinking_tokens);
        $audioOutput = $this->count($call->audio_output_tokens);

        if (($input + $output + $thinking + $cached + $audioInput + $audioOutput) === 0) {
            throw new PricingResolutionException('Provider call contains no billable usage.');
        }

        $inputRate = $this->requiredRate($pricing, 'input_text_per_million');
        $outputRate = $this->requiredRate($pricing, 'output_per_million');
        $hasModalitySpecificCache = array_key_exists('cached_input_text_per_million', $pricing)
            || array_key_exists('cached_input_audio_per_million', $pricing);
        $cachedAudio = 0;
        $cachedText = $cached;
        if ($cached > 0 && $hasModalitySpecificCache) {
            $cachedAudio = $this->cachedAudioTokens($call);
            $cachedText = $cached - $cachedAudio;
        } elseif ($audioInput > 0 && $cached > 0) {
            throw new PricingResolutionException('Audio and cached input cannot be safely separated.');
        }

        $billableAudio = max(0, $audioInput - $cachedAudio);
        $audioRate = $billableAudio > 0 ? $this->requiredRate($pricing, 'input_audio_per_million') : '0';
        $audioOutputRate = $audioOutput > 0 ? $this->requiredRate($pricing, 'output_audio_per_million') : '0';

        $cachedRate = '0';
        $cachedAudioRate = '0';
        $cachedIsSeparate = false;
        if ($cached > 0) {
            if ($hasModalitySpecificCache) {
                if (! array_key_exists('cached_input_text_per_million', $pricing)
                    || ! array_key_exists('cached_input_audio_per_million', $pricing)
                    || $pricing['cached_input_text_per_million'] === null
                    || $pricing['cached_input_audio_per_million'] === null) {
                    throw new PricingResolutionException('Cached modality pricing dimensions are unavailable.');
                }
                $cachedRate = $this->rate($pricing['cached_input_text_per_million']);
                $cachedAudioRate = $this->rate($pricing['cached_input_audio_per_million']);
                $cachedIsSeparate = true;
            } elseif (! array_key_exists('cached_input_per_million', $pricing)) {
                throw new PricingResolutionException('Cached input pricing dimension is unavailable.');
            } elseif ($pricing['cached_input_per_million'] !== null) {
                $cachedRate = $this->rate($pricing['cached_input_per_million']);
                $cachedIsSeparate = true;
            }
        }

        $thinkingRate = array_key_exists('thinking_output_per_million', $pricing) && $pricing['thinking_output_per_million'] !== null
            ? $this->rate($pricing['thinking_output_per_million'])
            : $outputRate;

        $textInput = max(0, $input - $audioInput - ($cachedIsSeparate ? $cachedText : 0));
        $components = [
            'input_text' => DecimalMath::multiplyPerMillion($textInput, $inputRate),
            'input_audio' => DecimalMath::multiplyPerMillion($billableAudio, $audioRate),
            'cached_input' => DecimalMath::multiplyPerMillion($cachedIsSeparate ? $cachedText : 0, $cachedRate),
            'cached_input_audio' => DecimalMath::multiplyPerMillion($cachedIsSeparate ? $cachedAudio : 0, $cachedAudioRate),
            'output' => DecimalMath::multiplyPerMillion($output, $outputRate),
            'thinking' => DecimalMath::multiplyPerMillion($thinking, $thinkingRate),
            'output_audio' => DecimalMath::multiplyPerMillion($audioOutput, $audioOutputRate),
        ];
        $total = '0.000000000000';
        foreach ($components as $component) {
            $total = DecimalMath::add($total, $component);
        }

        return new ProviderCostResult(
            'USD',
            $modelId,
            (string) $pricingVersion->version,
            [
                'input_text' => $textInput,
                'input_audio' => $billableAudio,
                'cached_input' => $cachedIsSeparate ? $cachedText : 0,
                'cached_input_audio' => $cachedIsSeparate ? $cachedAudio : 0,
                'output' => $output,
                'thinking' => $thinking,
                'output_audio' => $audioOutput,
                'tool_use_prompt' => $this->count($call->tool_use_prompt_tokens),
                'total' => $this->count($call->total_tokens),
            ],
            [
                'input_text_per_million' => DecimalMath::normalize($inputRate),
                'input_audio_per_million' => DecimalMath::normalize($audioRate),
                'cached_input_per_million' => DecimalMath::normalize($cachedRate),
                'cached_input_audio_per_million' => DecimalMath::normalize($cachedAudioRate),
                'output_per_million' => DecimalMath::normalize($outputRate),
                'thinking_output_per_million' => DecimalMath::normalize($thinkingRate),
                'output_audio_per_million' => DecimalMath::normalize($audioOutputRate),
            ],
            $components,
            DecimalMath::normalize($total),
        );
    }

    private function cachedAudioTokens(AiProviderCall $call): int
    {
        $details = $call->raw_usage_metadata['cacheTokensDetails'] ?? null;
        if (! is_array($details)) {
            throw new PricingResolutionException('Cached audio modality details are unavailable.');
        }

        $total = 0;
        foreach ($details as $detail) {
            if (is_array($detail) && strtoupper((string) ($detail['modality'] ?? '')) === 'AUDIO' && is_numeric($detail['tokenCount'] ?? null)) {
                $total += max(0, (int) $detail['tokenCount']);
            }
        }

        return min($this->count($call->cached_input_tokens), $total);
    }

    private function requiredRate(array $pricing, string $key): string
    {
        if (! array_key_exists($key, $pricing) || $pricing[$key] === null) {
            throw new PricingResolutionException("Pricing dimension [{$key}] is unavailable.");
        }

        return $this->rate($pricing[$key]);
    }

    private function rate(mixed $value): string
    {
        if (! is_string($value) && ! is_int($value)) {
            throw new PricingResolutionException('Pricing rates must be decimal strings.');
        }

        try {
            return DecimalMath::normalize((string) $value, 24);
        } catch (\Throwable $e) {
            throw new PricingResolutionException('Pricing rate is not a valid decimal string.', 0, $e);
        }
    }

    private function count(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new PricingResolutionException('Provider token usage is invalid.');
        }

        return max(0, (int) $value);
    }
}
