<?php

namespace App\Domain\AI\Runtime;

use App\Domain\AI\Pricing\AiPricingVersionResolver;
use App\Models\AiModel;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use Illuminate\Support\Facades\Config;
use RuntimeException;

class BusinessAiRuntimePolicyResolver
{
    public function __construct(
        private readonly AiPricingVersionResolver $models,
    ) {}

    public function resolve(Business $business): ManagedAiRuntimeSelection
    {
        $setting = $business->aiSetting()->first();
        $mode = $setting?->provider_mode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;

        if (! in_array($mode, [BusinessAiSetting::PROVIDER_MODE_MANAGED, BusinessAiSetting::PROVIDER_MODE_BUSINESS_API], true)) {
            throw new RuntimeException('AI provider configuration is not supported.');
        }

        if ($mode === BusinessAiSetting::PROVIDER_MODE_MANAGED) {
            $requestedModel = (string) Config::get('ai.bedrock.managed_model', 'apac.amazon.nova-lite-v1:0');
            $voiceModel = $this->selectedOrDefaultModel($setting);
            return new ManagedAiRuntimeSelection($mode, $requestedModel, 'bedrock', $voiceModel);
        }

        $geminiModel = $this->selectedOrDefaultModel($setting);
        return new ManagedAiRuntimeSelection($mode, $geminiModel, 'gemini', $geminiModel);
    }

    private function selectedOrDefaultModel(?BusinessAiSetting $setting): string
    {
        $override = $setting?->selectedModel()->first();
        if ($override !== null && $override->isRuntimeEligibleForBusiness()) {
            return $override->provider_model_id;
        }

        $catalogDefault = AiModel::query()
            ->where('provider', AiModel::PROVIDER_GEMINI)
            ->where('status', AiModel::STATUS_ACTIVE)
            ->where('is_default', true)
            ->orderBy('provider_model_id')
            ->get()
            ->first(fn (AiModel $model): bool => $model->isRuntimeEligibleForBusiness());
        if ($catalogDefault !== null && trim((string) $catalogDefault->provider_model_id) !== '') {
            return $catalogDefault->provider_model_id;
        }

        // Legacy installations can predate the catalog sync. The server-owned config
        // remains an allowed temporary default, but is normalized through the same
        // model-ID parser used by historical pricing resolution.
        $configured = $this->models->normalizeModelId((string) Config::get('ai.gemini.model', ''));
        if ($configured === null) {
            throw new RuntimeException('No approved default AI model is available for runtime use.');
        }

        $catalogMatch = $this->models->findModel(AiModel::PROVIDER_GEMINI, $configured);
        if ($catalogMatch !== null && $catalogMatch->status !== AiModel::STATUS_ACTIVE) {
            throw new RuntimeException('The configured default AI model is not available for runtime use.');
        }

        return $catalogMatch?->provider_model_id ?? $configured;
    }

    private function runtimeCompatible(AiModel $model): bool
    {
        return $model->isRuntimeCompatible();
    }
}
