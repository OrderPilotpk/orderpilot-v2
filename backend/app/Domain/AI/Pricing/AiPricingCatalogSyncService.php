<?php

namespace App\Domain\AI\Pricing;

use App\Models\AiModel;
use App\Models\AiProviderCall;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class AiPricingCatalogSyncService
{
    /** @return array{models: array{created: int, updated: int, unchanged: int}, pricing_versions: array{created: int, updated: int, unchanged: int, protected: int}} */
    public function sync(): array
    {
        $summary = [
            'models' => ['created' => 0, 'updated' => 0, 'unchanged' => 0],
            'pricing_versions' => ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'protected' => 0],
        ];

        DB::transaction(function () use (&$summary): void {
            foreach (OfficialGeminiPricingCatalog::definitions() as $definition) {
                $modelData = $definition['model'];
                $model = AiModel::query()->where('provider', $modelData['provider'])
                    ->where('provider_model_id', $modelData['provider_model_id'])->first();

                if (! $model) {
                    $model = AiModel::query()->create($modelData);
                    $summary['models']['created']++;
                } else {
                    $metadata = array_merge((array) $model->metadata, (array) $modelData['metadata']);
                    $updates = [
                        'display_name' => $modelData['display_name'],
                        'tier' => $modelData['tier'],
                        'approval_status' => $modelData['approval_status'],
                        'is_preview' => $modelData['is_preview'],
                        'is_internal' => $modelData['is_internal'],
                        'fallback_only' => $modelData['fallback_only'],
                        'runtime_compatible' => $modelData['runtime_compatible'],
                        'business_selectable' => $modelData['business_selectable'],
                        'enabled_for_businesses' => $modelData['enabled_for_businesses'],
                        'metadata' => $metadata,
                    ];
                    $changed = false;
                    foreach ($updates as $key => $value) {
                        if (! $this->sameValue($model->{$key}, $value)) {
                            $changed = true;
                            break;
                        }
                    }
                    if ($changed) {
                        $model->forceFill($updates)->save();
                        $summary['models']['updated']++;
                    } else {
                        $summary['models']['unchanged']++;
                    }
                }

                foreach ($definition['pricing_versions'] as $versionData) {
                    $version = $model->pricingVersions()->where('version', $versionData['version'])->first();
                    if (! $version) {
                        $model->pricingVersions()->create($versionData);
                        $summary['pricing_versions']['created']++;

                        continue;
                    }

                    if (AiProviderCall::query()->where('pricing_version_id', $version->id)->exists()) {
                        $summary['pricing_versions']['protected']++;

                        continue;
                    }

                    $updates = collect($versionData)->except(['ai_model_id'])->all();
                    $changed = false;
                    foreach ($updates as $key => $value) {
                        if (! $this->sameValue($version->{$key}, $value)) {
                            $changed = true;
                            break;
                        }
                    }
                    if ($changed) {
                        $version->forceFill($updates)->save();
                        $summary['pricing_versions']['updated']++;
                    } else {
                        $summary['pricing_versions']['unchanged']++;
                    }
                }
            }
        });

        return $summary;
    }

    private function sameValue(mixed $current, mixed $expected): bool
    {
        if ($current instanceof CarbonInterface && is_string($expected)) {
            return $current->toIso8601String() === (new Carbon($expected))->toIso8601String();
        }

        return $current === $expected;
    }
}
