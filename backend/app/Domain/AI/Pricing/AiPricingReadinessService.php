<?php

namespace App\Domain\AI\Pricing;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Models\AiModel;
use Carbon\CarbonInterface;

class AiPricingReadinessService
{
    public function __construct(private readonly AiPricingVersionResolver $resolver) {}

    /** @return array<int, array{model: string, catalog: bool, active_pricing: bool, dynamic_alias: bool}> */
    public function audit(?array $runtimeModels = null, ?CarbonInterface $at = null): array
    {
        $runtimeModels ??= app(GeminiLlmClient::class)->getRuntimeCandidateModels();
        $at ??= now();
        $dynamicAliases = app(GeminiLlmClient::class)->getRuntimeDynamicAliases();

        return array_map(function (string $runtimeModel) use ($at, $dynamicAliases): array {
            $model = $this->resolver->findModel(AiModel::PROVIDER_GEMINI, $runtimeModel);
            $activePricing = false;
            if ($model) {
                $activePricing = $model->pricingVersions()
                    ->where('status', 'active')
                    ->where('effective_from', '<=', $at)
                    ->where(function ($query) use ($at) {
                        $query->whereNull('effective_until')->orWhere('effective_until', '>', $at);
                    })
                    ->count() === 1;
            }

            return [
                'model' => $runtimeModel,
                'catalog' => $model !== null,
                'active_pricing' => $activePricing,
                'dynamic_alias' => in_array($runtimeModel, $dynamicAliases, true),
            ];
        }, array_values(array_unique($runtimeModels)));
    }
}
