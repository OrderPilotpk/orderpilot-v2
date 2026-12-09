<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One restaurant subscription, bound to a plan version for its next invoice. At most one is current (current_guard = current). */
class BusinessSubscription extends Model
{
    use HasUuid;

    public const GUARD_CURRENT = 'current';

    public function periods(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SubscriptionPeriod::class, 'subscription_id')->orderBy('starts_at');
    }

    public function invoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class, 'subscription_id')->orderByDesc('issued_at');
    }
    protected $fillable = ['business_id', 'plan_id', 'plan_version_id', 'scheduled_plan_version_id', 'scheduled_effective_period_start', 'scheduled_notice_at', 'started_at', 'trial_ends_at', 'anchor_day', 'anchor_time', 'grace_allowed', 'timezone', 'cancel_at_period_end', 'cancelled_at', 'cancel_reason', 'current_guard', 'lock_version'];

    protected function casts(): array
    {
        return ['scheduled_effective_period_start' => 'datetime', 'scheduled_notice_at' => 'datetime', 'started_at' => 'datetime', 'trial_ends_at' => 'datetime', 'anchor_day' => 'integer', 'grace_allowed' => 'boolean', 'cancel_at_period_end' => 'boolean', 'cancelled_at' => 'datetime', 'lock_version' => 'integer'];
    }
}
