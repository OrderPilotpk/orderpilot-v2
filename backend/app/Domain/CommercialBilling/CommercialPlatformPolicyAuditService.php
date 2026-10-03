<?php

namespace App\Domain\CommercialBilling;

use App\Models\CommercialPlatformPolicyAudit;

final class CommercialPlatformPolicyAuditService
{
    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function record(
        string $action,
        string $reason,
        ?string $actorId = null,
        ?array $oldValues = null,
        ?array $newValues = null
    ): CommercialPlatformPolicyAudit {
        return CommercialPlatformPolicyAudit::create([
            'actor_id' => $actorId,
            'action' => $action,
            'reason' => $reason,
            'old_values' => $oldValues,
            'new_values' => $newValues,
        ]);
    }
}
