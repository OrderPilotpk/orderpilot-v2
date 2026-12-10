<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A restaurant's request to move to a plan that unlocks a feature. Decided by a SuperAdmin; approving schedules the existing plan change, which is what changes the plan (never the request itself). */
class SubscriptionUpgradeRequest extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    protected $guarded = [];

    protected $casts = ['resolved_at' => 'datetime', 'scheduled_effective_start' => 'datetime'];
}
