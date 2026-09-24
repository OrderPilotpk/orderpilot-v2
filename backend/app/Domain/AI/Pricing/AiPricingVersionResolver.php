<?php

namespace App\Domain\AI\Pricing;

use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use Carbon\CarbonInterface;

class AiPricingVersionResolver
{
    /** @return array{model: AiModel, pricing_version: AiModelPricingVersion, model_id: string} */
    public function resolve(AiProviderCall $call): array
    {
        $modelId = $this->normalizeModelId($call->actual_model ?: $call->requested_model);
        if ($modelId === null) {
            throw new PricingResolutionException('Provider model identifier is missing or unsupported.');
        }

        $model = $this->findModel($call->provider, $modelId);

        if (! $model) {
            throw new PricingResolutionException('No approved pricing model matches the provider model.');
        }

        $callTime = $call->started_at ?: $call->created_at;
        if (! $callTime instanceof CarbonInterface) {
            throw new PricingResolutionException('Provider call has no usable pricing timestamp.');
        }

        $versions = $model->pricingVersions()
            ->where('effective_from', '<=', $callTime)
            ->where(function ($query) use ($callTime) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>', $callTime);
            })
            ->get();

        if ($versions->count() !== 1) {
            throw new PricingResolutionException($versions->isEmpty()
                ? 'No historical pricing version covers the provider call timestamp.'
                : 'Multiple historical pricing versions overlap the provider call timestamp.');
        }

        return ['model' => $model, 'pricing_version' => $versions->first(), 'model_id' => $model->provider_model_id];
    }

    public function findModel(string $provider, string $providerModelId): ?AiModel
    {
        $canonicalId = $this->normalizeModelId($providerModelId);
        if ($canonicalId === null) {
            return null;
        }

        $exact = AiModel::query()
            ->where('provider', $provider)
            ->where('provider_model_id', $canonicalId)
            ->first();
        if ($exact) {
            return $exact;
        }

        return AiModel::query()
            ->where('provider', $provider)
            ->get()
            ->first(function (AiModel $model) use ($canonicalId): bool {
                $aliases = is_array($model->metadata['provider_aliases'] ?? null)
                    ? $model->metadata['provider_aliases']
                    : [];

                foreach ($aliases as $alias) {
                    if ($this->normalizeModelId(is_string($alias) ? $alias : null) === $canonicalId) {
                        return true;
                    }
                }

                return false;
            });
    }

    public function normalizeModelId(?string $modelId): ?string
    {
        if ($modelId === null) {
            return null;
        }

        $modelId = trim($modelId);
        if (str_starts_with($modelId, 'models/')) {
            $modelId = substr($modelId, 7);
        }

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/', $modelId) ? $modelId : null;
    }
}
