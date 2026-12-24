<?php

namespace App\Domain\CommercialBilling\Transitions;

use App\Models\BusinessCommercialModel;
use App\Models\BusinessCommercialModelTransition as Transition;

/** Response shapes of the billing-model API. Ids, codes, dates and counts only: no personal data, no proof paths. */
final class TransitionPresenter
{
    /** @return array<string, mixed> */
    public static function transition(Transition $t, ?array $recovery = null): array
    {
        return [
            'id' => (string) $t->id, 'business_id' => (string) $t->business_id, 'from_model' => $t->from_model, 'to_model' => $t->to_model, 'kind' => $t->kind, 'status' => $t->status,
            'is_pending' => $t->isPending(), 'effective_at' => $t->effective_at?->toIso8601String(), 'pricing_choice' => $t->pricing_choice, 'plan_version_id' => $t->plan_version_id,
            'subscription_id' => $t->subscription_id, 'reason' => $t->reason, 'scheduled_by_id' => $t->scheduled_by_id, 'lock_version' => (int) $t->lock_version,
            'blocked_reasons' => $t->blocked_reasons, 'blocked_at' => $t->blocked_at?->toIso8601String(), 'block_attempts' => (int) $t->block_attempts, 'recovery_notes' => $t->recovery_notes,
            'executed_at' => $t->executed_at?->toIso8601String(), 'executed_by_id' => $t->executed_by_id, 'executed_history_id' => $t->executed_history_id, 'result' => $t->result,
            'cancelled_at' => $t->cancelled_at?->toIso8601String(), 'cancelled_by_id' => $t->cancelled_by_id, 'cancel_reason' => $t->cancel_reason,
            'superseded_at' => $t->superseded_at?->toIso8601String(), 'supersede_reason' => $t->supersede_reason, 'previous_transition_id' => $t->previous_transition_id, 'replaced_by_id' => $t->replaced_by_id,
            'created_at' => $t->created_at?->toIso8601String(), 'recovery' => $recovery,
        ];
    }

    /** @return array<string, mixed> */
    public static function history(BusinessCommercialModel $row): array
    {
        return [
            'id' => (string) $row->id, 'sequence' => (int) $row->sequence, 'model' => $row->model, 'previous_model' => $row->previous_model, 'effective_from' => $row->effective_from?->toIso8601String(),
            'source' => $row->source, 'set_by_id' => $row->set_by_id, 'reason' => $row->reason, 'source_transition_id' => $row->source_transition_id, 'grace_granted' => $row->grace_granted,
        ];
    }
}
