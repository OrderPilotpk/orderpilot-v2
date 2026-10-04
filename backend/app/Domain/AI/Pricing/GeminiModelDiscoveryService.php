<?php

namespace App\Domain\AI\Pricing;

use App\Models\AiModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GeminiModelDiscoveryService
{
    public function sync(): array
    {
        $key = trim((string) config('ai.gemini.api_key', ''));
        if ($key === '') {
            throw new RuntimeException('The managed Gemini credential is not configured.');
        }
        $response = Http::timeout(15)->withHeaders(['x-goog-api-key' => $key, 'Accept' => 'application/json'])
            ->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 1000]);
        if (! $response->successful()) {
            throw new RuntimeException('Gemini model discovery failed.');
        }
        $models = $response->json('models');
        if (! is_array($models)) {
            throw new RuntimeException('Gemini model discovery returned an invalid response.');
        }

        $summary = ['discovered' => count($models), 'created' => 0, 'updated' => 0, 'unknown' => 0];
        DB::transaction(function () use ($models, &$summary): void {
            $known = collect(OfficialGeminiPricingCatalog::definitions())->keyBy(fn ($d) => $d['model']['provider_model_id']);
            $discoveredIds = [];
            foreach ($models as $remote) {
                $id = preg_replace('#^models/#', '', (string) ($remote['name'] ?? ''));
                if ($id === '') {
                    continue;
                }
                $discoveredIds[] = $id;
                $definition = $known->get($id);
                $methods = array_map('strtolower', (array) ($remote['supportedGenerationMethods'] ?? []));
                $internal = str_contains(strtolower($id), 'embedding') || (in_array('embedcontent', $methods, true) && ! in_array('generatecontent', $methods, true));
                $preview = (bool) preg_match('/preview|experimental|exp(?:-|$)/i', $id.' '.($remote['displayName'] ?? ''));
                $compatible = $definition !== null && ! $internal && in_array('generatecontent', $methods, true);
                $model = AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->where('provider_model_id', $id)->first();
                $data = [
                    'display_name' => $remote['displayName'] ?? ($definition['model']['display_name'] ?? $id),
                    'metadata' => array_merge((array) ($model?->metadata), ['provider_name' => $remote['name'] ?? null, 'supported_generation_methods' => $remote['supportedGenerationMethods'] ?? [], 'discovery_source' => 'google_models_api', 'discovered_available' => true]),
                    'approval_status' => $definition !== null ? AiModel::APPROVAL_APPROVED : AiModel::APPROVAL_DISCOVERED,
                    'is_preview' => $preview, 'is_internal' => $internal,
                    'fallback_only' => $definition !== null && (($definition['model']['metadata']['runtime_role'] ?? '') === 'fallback_only'),
                    'runtime_compatible' => $compatible,
                    'business_selectable' => $compatible && $definition !== null && (bool) $definition['model']['enabled_for_businesses'],
                    'discovered_at' => now(),
                ];
                if (! $model) {
                    $status = $definition !== null ? AiModel::STATUS_ACTIVE : AiModel::STATUS_DISABLED;
                    $enabled = $definition !== null ? (bool) ($definition['model']['enabled_for_businesses'] ?? false) : false;
                    $tier = $definition !== null ? ($definition['model']['tier'] ?? 'unclassified') : 'unclassified';
                    $model = AiModel::query()->create(array_merge([
                        'provider' => AiModel::PROVIDER_GEMINI,
                        'provider_model_id' => $id,
                        'tier' => $tier,
                        'status' => $status,
                        'enabled_for_businesses' => $enabled,
                        'is_default' => false,
                        'capabilities' => $internal ? ['embeddings'] : ['text', 'function_calling'],
                    ], $data));
                    $summary['created']++;
                    if ($definition === null) {
                        $summary['unknown']++;
                    }
                } else {
                    $model->forceFill($data)->save();
                    $summary['updated']++;
                }
            }

            // Stale models no longer returned by Gemini API: mark disabled and non-selectable without deleting history
            $staleModels = AiModel::query()
                ->where('provider', AiModel::PROVIDER_GEMINI)
                ->whereNotIn('provider_model_id', $discoveredIds)
                ->get();

            $lostDefault = false;
            foreach ($staleModels as $stale) {
                if ($stale->is_default) {
                    $lostDefault = true;
                }
                $stale->forceFill([
                    'status' => AiModel::STATUS_DISABLED,
                    'enabled_for_businesses' => false,
                    'business_selectable' => false,
                    'runtime_compatible' => false,
                    'is_default' => false,
                    'metadata' => array_merge((array) $stale->metadata, [
                        'discovered_available' => false,
                        'stale_at' => now()->toIso8601String(),
                    ]),
                ])->save();
            }

            if ($lostDefault) {
                $fallbackDefault = AiModel::query()
                    ->where('provider', AiModel::PROVIDER_GEMINI)
                    ->where('status', AiModel::STATUS_ACTIVE)
                    ->where('approval_status', AiModel::APPROVAL_APPROVED)
                    ->where('runtime_compatible', true)
                    ->where('business_selectable', true)
                    ->orderByRaw("CASE WHEN provider_model_id = 'gemini-3.1-flash-lite' THEN 0 WHEN provider_model_id = 'gemini-2.5-flash' THEN 1 ELSE 2 END")
                    ->orderBy('display_name')
                    ->first();

                if ($fallbackDefault) {
                    AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->where('is_default', true)->update(['is_default' => false]);
                    $fallbackDefault->forceFill(['is_default' => true])->save();
                }
            }
        });

        return $summary;
    }
}
