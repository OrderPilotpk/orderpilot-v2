<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * One billing-model change request and its outcome (spec §5.3, contract MT-4). `scheduled`, `blocked` and `failed` rows are the
 * "pending" family: at most one per restaurant (partial unique index), and while one exists nothing else may change the model or the
 * subscription (COMMERCIAL_MODEL_TRANSITION_PENDING). `executed`, `cancelled` and `superseded` are terminal and never change again.
 */
class BusinessCommercialModelTransition extends Model
{
    use HasUuid;

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_EXECUTED = 'executed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_FAILED = 'failed';

    /** Rows that still hold the restaurant (one per business). */
    public const PENDING = [self::STATUS_SCHEDULED, self::STATUS_BLOCKED, self::STATUS_FAILED];

    public const TERMINAL = [self::STATUS_EXECUTED, self::STATUS_CANCELLED, self::STATUS_SUPERSEDED];

    public const KIND_IMMEDIATE = 'immediate';

    public const KIND_SCHEDULED = 'scheduled';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_at' => 'datetime', 'blocked_at' => 'datetime', 'executed_at' => 'datetime', 'cancelled_at' => 'datetime', 'superseded_at' => 'datetime',
            'lock_version' => 'integer', 'block_attempts' => 'integer', 'readiness_snapshot' => 'array', 'blocked_reasons' => 'array', 'result' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $row) {
            if (in_array($row->getOriginal('status'), self::TERMINAL, true)) {
                throw new \LogicException('COMMERCIAL_MODEL_TRANSITION_TERMINAL: A finished transition is never changed; it is kept as evidence.');
            }
        });
        static::deleting(function () {
            throw new \LogicException('COMMERCIAL_MODEL_TRANSITION_IMMUTABLE: Transition records are never deleted.');
        });
    }

    public function isPending(): bool
    {
        return in_array($this->status, self::PENDING, true);
    }
}
