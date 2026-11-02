<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessSubscription extends Model
{
    use HasUuid;

    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';
    public const STATUS_TRIALING = 'trialing';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_GRACE_PERIOD = 'grace_period';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    public const NON_TERMINAL_STATUSES = [
        self::STATUS_AWAITING_PAYMENT,
        self::STATUS_TRIALING,
        self::STATUS_ACTIVE,
        self::STATUS_GRACE_PERIOD,
        self::STATUS_SUSPENDED,
    ];
    protected $fillable = ['business_id', 'plan_id', 'plan_version_id', 'status', 'currency', 'trial_started_at', 'trial_ends_at', 'current_period_start', 'current_period_end', 'billing_anchor_day', 'grace_ends_at', 'cancel_at_period_end', 'cancelled_at', 'ended_at', 'created_by', 'current_guard'];
    protected function casts(): array { return ['trial_started_at'=>'datetime','trial_ends_at'=>'datetime','current_period_start'=>'datetime','current_period_end'=>'datetime','grace_ends_at'=>'datetime','cancel_at_period_end'=>'boolean','cancelled_at'=>'datetime','ended_at'=>'datetime','billing_anchor_day'=>'integer']; }
    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
    public function plan(): BelongsTo { return $this->belongsTo(Plan::class); }
    public function planVersion(): BelongsTo { return $this->belongsTo(SubscriptionPlanVersion::class); }
    public function invoices(): HasMany { return $this->hasMany(SubscriptionInvoice::class, 'subscription_id'); }
}
