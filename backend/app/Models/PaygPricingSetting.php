<?php

namespace App\Models;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One version of the global PAYG terms. Never changed or deleted: a new version replaces it from its own effective time. */
class PaygPricingSetting extends Model
{
    use HasUuid;

    public $timestamps = false;

    protected $fillable = ['version', 'commission_basis_points', 'max_fee_minor', 'eligible_value_components', 'billable_channels', 'discount_basis', 'minimum_topup_minor', 'effective_from', 'reason', 'created_by_id', 'created_at'];

    protected function casts(): array
    {
        return [
            'version' => 'integer', 'commission_basis_points' => 'integer', 'max_fee_minor' => 'integer', 'minimum_topup_minor' => 'integer',
            'eligible_value_components' => 'array', 'billable_channels' => 'array', 'effective_from' => 'datetime', 'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new CommercialAccountingException('PAYG_PRICING_IMMUTABLE: A pricing version is never changed. Create a new version instead.');
        });
        static::deleting(function () {
            throw new CommercialAccountingException('PAYG_PRICING_IMMUTABLE: A pricing version is never deleted.');
        });
    }
}
