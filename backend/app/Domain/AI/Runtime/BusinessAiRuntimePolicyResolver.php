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

        if ($mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            // Phase 1 disabled BYOK mutations. Existing historical rows must
            // not keep the supported managed runtime unavailable.
            return new ManagedAiRuntimeSelection(
                BusinessAiSetting::PROVIDER_MODE_MANAGED,
                $this->selectedOrDefaultModel(),
            );
        }

        if ($mode !== BusinessAiSetting::PROVIDER_MODE_MANAGED) {
            throw new RuntimeException('AI provider configuration is not supported.');
        }

        return new ManagedAiRuntimeSelection($mode, $this->selectedOrDefaultModel());
    }

    private function selectedOrDefaultModel(): string
    {
        // Tenant-selected models are historical product configuration only.
        // Runtime model choice is controlled by the approved catalog/default
        // policy so stale tenant selections cannot block managed AI.

        $catalogDefault = AiModel::query()
            ->where('provider', AiModel::PROVIDER_GEMINI)
            ->where('status', AiModel::STATUS_ACTIVE)
            ->where('enabled_for_businesses', true)
            ->where('is_default', true)
            ->orderBy('provider_model_id')
            ->first();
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
}
