<?php

namespace App\Domain\AI\Runtime;

use App\Models\AiModel;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class GlobalAiModelService
{
    public function __construct(private readonly AiConfigurationAuditService $audit) {}

    public function current(): ?AiModel
    {
        return AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->where('status', AiModel::STATUS_ACTIVE)
            ->where('is_default', true)->orderBy('provider_model_id')->get()->first(fn (AiModel $m) => $m->isBusinessSelectable());
    }

    public function setDefault(string $modelId, ?string $actorId, string $reason): AiModel
    {
        return DB::transaction(function () use ($modelId, $actorId, $reason): AiModel {
            $models = AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->lockForUpdate()->get();
            $model = $models->firstWhere('id', $modelId);
            $capabilities = $model?->capabilities ?? [];
            if (!$model || $model->status !== AiModel::STATUS_ACTIVE || !$model->isBusinessSelectable() || !$model->isRuntimeCompatible()) {
                throw new InvalidArgumentException('AI_MODEL_NOT_RUNTIME_COMPATIBLE: Select an active approved Gemini chat/tool model.');
            }
            $old = $models->firstWhere('is_default', true);
            AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->where('is_default', true)->update(['is_default' => false]);
            $model->forceFill(['is_default' => true])->save();
            $this->audit->record('global_model_changed', null, $actorId, $reason,
                $old ? ['model_id' => $old->id, 'provider_model_id' => $old->provider_model_id] : null,
                ['model_id' => $model->id, 'provider_model_id' => $model->provider_model_id]);
            return $model->fresh();
        });
    }
}
