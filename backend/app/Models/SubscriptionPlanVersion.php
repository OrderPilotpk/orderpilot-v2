<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubscriptionPlanVersion extends Model
{
    use HasUuid;

    protected $fillable = ['plan_id', 'version', 'price_minor', 'currency', 'staff_limit', 'features_snapshot', 'effective_from', 'effective_until', 'created_by', 'reason'];
    protected function casts(): array { return ['price_minor' => 'integer', 'staff_limit' => 'integer', 'features_snapshot' => 'array', 'effective_from' => 'datetime', 'effective_until' => 'datetime']; }
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('SUBSCRIPTION_PLAN_VERSION_IMMUTABLE: Create a new plan version instead of modifying historical terms.');
        });
    }
    public function plan(): BelongsTo { return $this->belongsTo(Plan::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
