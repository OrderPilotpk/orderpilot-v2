<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class SubscriptionPlanChange extends Model
{
    use HasUuid;

    protected $fillable = ['business_id', 'subscription_id', 'from_plan_id', 'from_version_id', 'to_plan_id', 'to_version_id', 'effective_at', 'status', 'pending_guard', 'actor_id', 'reason', 'idempotency_key', 'metadata', 'applied_at', 'cancelled_at'];
    protected function casts(): array { return ['effective_at' => 'datetime', 'applied_at' => 'datetime', 'cancelled_at' => 'datetime', 'metadata' => 'array']; }
}
