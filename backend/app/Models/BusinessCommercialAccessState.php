<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The current commercial access state of one PAYG restaurant (Phase 7): healthy, grace or paused, and its latest grace
 * episode. Only CommercialAccessLifecycle writes it, under a row lock on this row, together with an immutable transition.
 * It is a projection of the transition history, never accounting truth.
 */
class BusinessCommercialAccessState extends Model
{
    public const HEALTHY = 'healthy';

    public const GRACE = 'grace';

    public const PAUSED = 'paused';

    protected $table = 'business_commercial_access_states';

    protected $primaryKey = 'business_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['business_id', 'state', 'reason_code', 'grace_started_at', 'grace_ends_at', 'grace_hours', 'grace_mode', 'grace_funding_minor', 'sequence', 'last_transition_at'];

    protected function casts(): array
    {
        return [
            'grace_started_at' => 'datetime', 'grace_ends_at' => 'datetime', 'grace_hours' => 'integer', 'grace_funding_minor' => 'integer',
            'sequence' => 'integer', 'last_transition_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('COMMERCIAL_ACCESS_STATE_IMMUTABLE: The access state of a restaurant is never deleted.'));
    }
}
