<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One recorded change of a subscription state (the state itself is always derived from coverage and the clock). Append-only. */
class SubscriptionStatusTransition extends Model
{
    use HasUuid;

    protected $fillable = ['business_id', 'subscription_id', 'sequence', 'from_state', 'to_state', 'cause', 'at'];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'at' => 'datetime'];
    }
}
