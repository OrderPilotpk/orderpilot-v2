<?php

namespace App\Domain\AI\Runtime;

use App\Models\AiConfigurationAudit;

final class AiConfigurationAuditService
{
    public function record(string $action, ?string $businessId, ?string $actorId, ?string $reason, ?array $old, ?array $new): AiConfigurationAudit
    {
        return AiConfigurationAudit::query()->create([
            'business_id' => $businessId, 'action' => $action, 'actor_id' => $actorId,
            'reason' => $reason, 'old_values' => $old, 'new_values' => $new,
        ]);
    }
}
