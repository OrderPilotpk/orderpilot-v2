<?php

namespace App\Domain\CommercialBilling\Transitions;

use App\Models\BusinessCommercialModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The only writer of new `business_commercial_models` rows (contract MT-3). Append-only: the row is numbered after the latest one and
 * stamped with the REAL execution time, never back-dated. The caller must hold the business row lock inside a transaction, so two
 * writers can never take the same sequence.
 */
class CommercialModelHistoryWriter
{
    /**
     * @param  array{id?: string, previous_model?: ?string, readiness_snapshot?: ?array<string, mixed>, source_transition_id?: ?string, grace_granted?: ?bool}  $extras
     *
     * @throws TransitionException COMMERCIAL_MODEL_CHANGED_THIS_SECOND when the previous row is not strictly older than now
     */
    public function append(string $businessId, string $model, string $source, ?string $actorId, ?string $reason, CarbonImmutable $now, array $extras = []): BusinessCommercialModel
    {
        $last = BusinessCommercialModel::query()->where('business_id', $businessId)->orderByDesc('sequence')->first();
        $effectiveFrom = $now->startOfSecond();      // the column holds whole seconds
        if ($last !== null && $last->effective_from->greaterThanOrEqualTo($effectiveFrom)) {
            throw new TransitionException('COMMERCIAL_MODEL_CHANGED_THIS_SECOND', 'The billing model of this restaurant was changed a moment ago. Wait a second and try again; nothing was changed.', 409);
        }

        $row = new BusinessCommercialModel;
        $row->forceFill([
            'id' => $extras['id'] ?? (string) Str::uuid(), 'business_id' => $businessId, 'sequence' => ($last?->sequence ?? 0) + 1, 'model' => $model,
            'effective_from' => $effectiveFrom, 'source' => $source, 'set_by_id' => $actorId, 'reason' => $reason,
            'previous_model' => $extras['previous_model'] ?? null, 'readiness_snapshot' => $extras['readiness_snapshot'] ?? null,
            'source_transition_id' => $extras['source_transition_id'] ?? null, 'grace_granted' => $extras['grace_granted'] ?? null,
        ])->save();

        return $row;
    }
}
