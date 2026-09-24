<?php

namespace App\Domain\AI\Pricing;

final class ProviderCostResult
{
    public function __construct(
        public readonly string $currency,
        public readonly string $model,
        public readonly string $pricingVersion,
        public readonly array $tokens,
        public readonly array $rates,
        public readonly array $componentsUsd,
        public readonly string $totalUsd,
    ) {}

    public function toBreakdown(): array
    {
        return [
            'currency' => $this->currency,
            'unit' => 'per_million_tokens',
            'model' => $this->model,
            'pricing_version' => $this->pricingVersion,
            'tokens' => $this->tokens,
            'rates' => $this->rates,
            'components_usd' => $this->componentsUsd,
            'total_usd' => $this->totalUsd,
        ];
    }
}
