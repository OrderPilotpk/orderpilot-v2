<?php

namespace App\Models;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Marks a restaurant as billing through the prepaid wallet. Never updated or deleted: the move is one-way and permanent. */
class BusinessBillingMode extends Model
{
    use HasUuid;

    public const MODE_PREPAID = 'prepaid_payg';

    public const MODE_LEGACY = 'legacy_weekly';

    public const SOURCE_NEW = 'new_restaurant';

    public const SOURCE_SWITCHED = 'switched';

    protected $fillable = ['business_id', 'mode', 'source', 'effective_from', 'set_by_id', 'reason', 'readiness_snapshot'];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'readiness_snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new CommercialAccountingException('COMMERCIAL_BILLING_MODE_IMMUTABLE: A restaurant\'s billing mode is never changed once set.');
        });
        static::deleting(function () {
            throw new CommercialAccountingException('COMMERCIAL_BILLING_MODE_IMMUTABLE: A restaurant\'s billing mode is never removed.');
        });
    }
}
