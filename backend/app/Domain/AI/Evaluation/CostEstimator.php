<?php

namespace App\Domain\AI\Evaluation;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Estimates provider cost from recorded token usage. Rates are supplied by the
 * operator; a model without a rate is reported as unpriced, never guessed.
 */
class CostEstimator
{
    /** @var array<string, array{input_per_million: float, output_per_million: float, cache_read_per_million: float}> */
    private array $rates = [];

    public static function fromFile(?string $path): self
    {
        $estimator = new self;
        if ($path === null || trim($path) === '') {
            return $estimator;
        }
        if (! File::exists($path)) {
            throw new InvalidArgumentException("Pricing file not found: {$path}");
        }

        $data = json_decode(File::get($path), true);
        if (! is_array($data)) {
            throw new InvalidArgumentException('Pricing file must be a JSON object keyed by model id.');
        }

        foreach ($data as $model => $rate) {
            foreach (['input_per_million', 'output_per_million'] as $field) {
                if (! is_numeric($rate[$field] ?? null)) {
                    throw new InvalidArgumentException("Pricing for '{$model}' is missing numeric '{$field}'.");
                }
            }
            $estimator->rates[(string) $model] = [
                'input_per_million' => (float) $rate['input_per_million'],
                'output_per_million' => (float) $rate['output_per_million'],
                'cache_read_per_million' => (float) ($rate['cache_read_per_million'] ?? $rate['input_per_million']),
                'cache_write_per_million' => (float) ($rate['cache_write_per_million'] ?? $rate['input_per_million']),
            ];
        }

        return $estimator;
    }

    public function isPriced(string $model): bool
    {
        return isset($this->rates[$model]);
    }

    public function estimateUsd(string $model, int $inputTokens, int $outputTokens, int $cachedInputTokens, int $cacheWriteTokens = 0): ?float
    {
        $rate = $this->rates[$model] ?? null;
        if ($rate === null) {
            return null;
        }

        return round(
            ($inputTokens * $rate['input_per_million']
                + $outputTokens * $rate['output_per_million']
                + $cachedInputTokens * $rate['cache_read_per_million']
                + $cacheWriteTokens * $rate['cache_write_per_million']) / 1_000_000,
            6
        );
    }
}
