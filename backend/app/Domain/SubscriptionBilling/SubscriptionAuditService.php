<?php

namespace App\Domain\SubscriptionBilling;

use App\Models\SubscriptionAuditRecord;

final class SubscriptionAuditService
{
    /** @param array<string,mixed>|null $old @param array<string,mixed>|null $new @param array<string,mixed>|null $metadata */
    public function record(string $businessId, ?string $subscriptionId, string $event, ?string $actorId, ?array $old = null, ?array $new = null, ?array $metadata = null): SubscriptionAuditRecord
    {
        return SubscriptionAuditRecord::create(['business_id'=>$businessId, 'business_subscription_id'=>$subscriptionId, 'event_type'=>$event, 'actor_id'=>$actorId, 'old_values'=>$old, 'new_values'=>$new, 'metadata'=>$metadata]);
    }
}
