<?php

namespace App\Domain\AI\Pricing;

use App\Models\AiModel;

class OfficialGeminiPricingCatalog
{
    public const SOURCE_URL = 'https://ai.google.dev/gemini-api/docs/pricing';

    public const MODELS_SOURCE_URL = 'https://ai.google.dev/gemini-api/docs/models';

    public const SOURCE_CHECKED_AT = '2026-09-24';

    /** @return array<int, array{model: array<string, mixed>, pricing_versions: array<int, array<string, mixed>>}> */
    public static function definitions(): array
    {
        $owner = [
            'gemini-3.8-flash' => ['display_name' => 'Gemini 3.8 Flash', 'tier' => 'premium', 'is_default' => false],
            'gemini-3.7-flash' => ['display_name' => 'Gemini 3.7 Flash', 'tier' => 'standard', 'is_default' => false],
            'gemini-3.1-flash-lite' => ['display_name' => 'Gemini 3.1 Flash-Lite', 'tier' => 'economy', 'is_default' => true],
        ];
        $fallback = [
            'gemini-3.6-flash' => ['display_name' => 'Gemini 3.6 Flash', 'tier' => 'standard', 'is_default' => false],
            'gemini-3.5-flash' => ['display_name' => 'Gemini 3.5 Flash', 'tier' => 'standard', 'is_default' => false],
            'gemini-3.5-flash-lite' => ['display_name' => 'Gemini 3.5 Flash-Lite', 'tier' => 'economy', 'is_default' => false],
        ];
        $internal = [
            'gemini-embedding-001' => [
                'display_name' => 'Gemini Embedding 001',
                'tier' => 'standard',
                'is_default' => false,
                'capabilities' => ['embeddings'],
                'runtime_role' => 'internal_embeddings',
            ],
        ];

        $definitions = [];
        foreach ($owner as $modelId => $model) {
            $definitions[] = self::definition($modelId, $model, true);
        }
        foreach ($fallback as $modelId => $model) {
            $definitions[] = self::definition($modelId, $model, false);
        }
        foreach ($internal as $modelId => $model) {
            $definitions[] = self::definition($modelId, $model, false);
        }

        return $definitions;
    }

    /** @param array<string, mixed> $model */
    private static function definition(string $modelId, array $model, bool $ownerSelectable): array
    {
        $pricingVersions = match ($modelId) {
            'gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.6-flash' => [
                self::version('standard-2026-09', '2026-09-24T00:00:00Z', '2027-01-01T00:00:00Z', [
                    'input_text_per_million' => '0.75',
                    'output_per_million' => '3.75',
                    'cached_input_per_million' => '0.075',
                ]),
                self::version('standard-2027-01', '2027-01-01T00:00:00Z', null, [
                    'input_text_per_million' => '1.50',
                    'output_per_million' => '7.50',
                    'cached_input_per_million' => '0.15',
                ]),
            ],
            'gemini-3.5-flash' => [
                self::version('standard-2026-09', '2026-09-24T00:00:00Z', null, [
                    'input_text_per_million' => '1.50',
                    'output_per_million' => '9.00',
                    'cached_input_per_million' => '0.15',
                ]),
            ],
            'gemini-3.5-flash-lite' => [
                self::version('standard-2026-09', '2026-09-24T00:00:00Z', null, [
                    'input_text_per_million' => '0.30',
                    'input_audio_per_million' => '0.30',
                    'output_per_million' => '2.50',
                    'cached_input_per_million' => '0.03',
                ]),
            ],
            'gemini-3.1-flash-lite' => [
                self::version('standard-2026-09', '2026-09-24T00:00:00Z', null, [
                    'input_text_per_million' => '0.25',
                    'input_audio_per_million' => '0.50',
                    'output_per_million' => '1.50',
                    'cached_input_text_per_million' => '0.025',
                    'cached_input_audio_per_million' => '0.05',
                ]),
            ],
            'gemini-embedding-001' => [
                self::version('standard-2026-09', '2026-09-24T00:00:00Z', null, [
                    'input_text_per_million' => '0.15',
                    'output_per_million' => '0.00',
                ]),
            ],
            default => throw new \LogicException("No official pricing definition exists for [{$modelId}]."),
        };

        $isInternal = ($model['runtime_role'] ?? '') === 'internal_embeddings';
        $fallbackOnly = ! $ownerSelectable && ! $isInternal;
        $runtimeCompatible = ! $isInternal;
        $businessSelectable = $ownerSelectable && $runtimeCompatible;

        return [
            'model' => [
                'provider' => AiModel::PROVIDER_GEMINI,
                'provider_model_id' => $modelId,
                'display_name' => $model['display_name'],
                'tier' => $model['tier'],
                'status' => AiModel::STATUS_ACTIVE,
                'approval_status' => AiModel::APPROVAL_APPROVED,
                'is_preview' => false,
                'is_internal' => $isInternal,
                'fallback_only' => $fallbackOnly,
                'runtime_compatible' => $runtimeCompatible,
                'business_selectable' => $businessSelectable,
                'enabled_for_businesses' => $ownerSelectable,
                'is_default' => $model['is_default'],
                'capabilities' => $model['capabilities'] ?? ['text', 'image', 'video', 'function_calling'],
                'metadata' => [
                    'runtime_role' => $model['runtime_role'] ?? ($ownerSelectable ? 'owner_selectable' : 'fallback_only'),
                    'source_checked_at' => self::SOURCE_CHECKED_AT,
                    'models_source_url' => self::MODELS_SOURCE_URL,
                ],
            ],
            'pricing_versions' => $pricingVersions,
        ];
    }

    /** @param array<string, string|null> $pricingData */
    private static function version(string $version, string $effectiveFrom, ?string $effectiveUntil, array $pricingData): array
    {
        return [
            'version' => $version,
            'currency' => 'USD',
            'effective_from' => $effectiveFrom,
            'effective_until' => $effectiveUntil,
            'status' => 'active',
            'pricing_data' => $pricingData,
            'source_url' => self::SOURCE_URL,
            'notes' => 'Official Gemini Developer API Standard pricing snapshot checked on '.self::SOURCE_CHECKED_AT.'. Output pricing includes thinking tokens.',
        ];
    }
}
