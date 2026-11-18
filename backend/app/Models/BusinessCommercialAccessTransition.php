<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One immutable change of a restaurant's commercial access state (Phase 7). Numbered per restaurant; never updated or deleted. */
class BusinessCommercialAccessTransition extends Model
{
    use HasUuid;

    public $timestamps = false;

    protected $table = 'business_commercial_access_transitions';

    protected $fillable = [
        'business_id', 'sequence', 'from_state', 'to_state', 'reason_code', 'trigger', 'grace_started_at', 'grace_ends_at', 'grace_hours',
        'policy_mode', 'available_minor', 'admission_floor_minor', 'wallet_transaction_id', 'grace_funding_minor', 'occurred_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer', 'grace_started_at' => 'datetime', 'grace_ends_at' => 'datetime', 'grace_hours' => 'integer',
            'available_minor' => 'integer', 'admission_floor_minor' => 'integer', 'grace_funding_minor' => 'integer', 'occurred_at' => 'datetime', 'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('COMMERCIAL_ACCESS_TRANSITION_IMMUTABLE: A recorded transition is never changed.'));
        static::deleting(fn () => throw new \LogicException('COMMERCIAL_ACCESS_TRANSITION_IMMUTABLE: Transition history cannot be deleted.'));
    }
}
