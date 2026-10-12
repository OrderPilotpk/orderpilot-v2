<?php

namespace App\Domain\CommercialBilling;

use App\Models\CommercialAuditRecord;
use Illuminate\Database\Eloquent\Model;

final class CommercialAuditService
{
    public function record(
        string $businessId,
        string $action,
        Model|string $auditable,
        ?string $actorType = null,
        ?string $actorId = null,
        ?string $reason = null,
        ?string $reference = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $idempotencyKey = null,
    ): CommercialAuditRecord {
        $type = $auditable instanceof Model ? $auditable::class : $auditable;
        $id = $auditable instanceof Model ? (string) $auditable->getKey() : 'system';

        return CommercialAuditRecord::withoutGlobalScopes()->create([
            'business_id' => $businessId,
            'action' => $action,
            'auditable_type' => $type,
            'auditable_id' => $id,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'reason' => $reason,
            'reference' => $reference,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'idempotency_key' => $idempotencyKey,
        ]);
    }
}
