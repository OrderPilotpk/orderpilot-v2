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
        if ($key === '') throw new RuntimeException('The managed Gemini credential is not configured.');
        $response = Http::timeout(15)->withHeaders(['x-goog-api-key' => $key, 'Accept' => 'application/json'])
            ->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 1000]);
        if (!$response->successful()) throw new RuntimeException('Gemini model discovery failed.');
        $models = $response->json('models');
        if (!is_array($models)) throw new RuntimeException('Gemini model discovery returned an invalid response.');

        $summary = ['discovered' => count($models), 'created' => 0, 'updated' => 0, 'unknown' => 0];
        DB::transaction(function () use ($models, &$summary): void {
            $known = collect(OfficialGeminiPricingCatalog::definitions())->keyBy(fn ($d) => $d['model']['provider_model_id']);
            foreach ($models as $remote) {
                $id = preg_replace('#^models/#', '', (string) ($remote['name'] ?? ''));
                if ($id === '') continue;
                $definition = $known->get($id);
                $methods = array_map('strtolower', (array) ($remote['supportedGenerationMethods'] ?? []));
                $internal = str_contains(strtolower($id), 'embedding') || (in_array('embedcontent', $methods, true) && !in_array('generatecontent', $methods, true));
                $preview = (bool) preg_match('/preview|experimental|exp(?:-|$)/i', $id.' '.($remote['displayName'] ?? ''));
                $compatible = $definition !== null && !$internal && in_array('generatecontent', $methods, true);
                $model = AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->where('provider_model_id', $id)->first();
                $data = [
                    'display_name' => $remote['displayName'] ?? ($definition['model']['display_name'] ?? $id),
                    'metadata' => array_merge((array) ($model?->metadata), ['provider_name' => $remote['name'] ?? null, 'supported_generation_methods' => $remote['supportedGenerationMethods'] ?? [], 'discovery_source' => 'google_models_api']),
                    'approval_status' => $definition !== null ? AiModel::APPROVAL_APPROVED : AiModel::APPROVAL_DISCOVERED,
                    'is_preview' => $preview, 'is_internal' => $internal,
                    'fallback_only' => $definition !== null && (($definition['model']['metadata']['runtime_role'] ?? '') === 'fallback_only'),
                    'runtime_compatible' => $compatible,
                    'business_selectable' => $compatible && $definition !== null && (bool) $definition['model']['enabled_for_businesses'],
                    'discovered_at' => now(),
                ];
                if (!$model) {
                    $model = AiModel::query()->create(array_merge(['provider' => AiModel::PROVIDER_GEMINI, 'provider_model_id' => $id, 'tier' => 'unclassified', 'status' => AiModel::STATUS_DISABLED, 'enabled_for_businesses' => false, 'is_default' => false, 'capabilities' => $internal ? ['embeddings'] : []], $data));
                    $summary['created']++;
                    if ($definition === null) $summary['unknown']++;
                } else { $model->forceFill($data)->save(); $summary['updated']++; }
            }
        });
        return $summary;
    }
}
