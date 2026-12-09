<?php

namespace App\Models;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One row of a restaurant's append-only commercial-model history. Never updated or deleted. */
class BusinessCommercialModel extends Model
{
    use HasUuid;

    public const MODEL_PAYG = 'payg';

    public const MODEL_MONTHLY = 'monthly_subscription';

    public const MODEL_LEGACY_WEEKLY = 'legacy_weekly';

    public const MODELS = [self::MODEL_PAYG, self::MODEL_MONTHLY, self::MODEL_LEGACY_WEEKLY];

    protected $fillable = ['business_id', 'sequence', 'model', 'effective_from', 'source', 'set_by_id', 'reason', 'previous_model', 'readiness_snapshot', 'source_transition_id', 'grace_granted'];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'sequence' => 'integer', 'readiness_snapshot' => 'array', 'grace_granted' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $row) {
            if (! in_array($row->model, self::MODELS, true)) {
                throw new CommercialAccountingException('COMMERCIAL_MODEL_INVALID: Unknown commercial model.');
            }
        });
        static::updating(function () {
            throw new CommercialAccountingException('COMMERCIAL_MODEL_HISTORY_IMMUTABLE: Commercial model history is append-only.');
        });
        static::deleting(function () {
            throw new CommercialAccountingException('COMMERCIAL_MODEL_HISTORY_IMMUTABLE: Commercial model history is append-only.');
        });
    }
}
