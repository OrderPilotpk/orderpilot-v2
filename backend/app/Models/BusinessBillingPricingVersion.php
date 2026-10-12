<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class BusinessBillingPricingVersion extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id', 'billing_model', 'rate_basis_points', 'minimum_fee_minor',
        'maximum_fee_minor', 'billable_sources', 'eligible_value_components',
        'discount_treatment', 'charge_trigger', 'billing_cycle', 'currency',
        'effective_from', 'effective_until', 'version', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'rate_basis_points' => 'integer',
            'minimum_fee_minor' => 'integer',
            'maximum_fee_minor' => 'integer',
            'billable_sources' => 'array',
            'eligible_value_components' => 'array',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $pricing): void {
            if ($pricing->isDirty(['billing_model', 'rate_basis_points', 'minimum_fee_minor', 'maximum_fee_minor', 'billable_sources', 'eligible_value_components', 'discount_treatment', 'charge_trigger', 'billing_cycle', 'currency', 'effective_from', 'effective_until', 'version'])
                && OrderBillingEntry::withoutGlobalScopes()->where('pricing_version_id', $pricing->id)->exists()) {
                throw new LogicException('COMMERCIAL_PRICING_VERSION_IMMUTABLE: A pricing version used by billing cannot be changed.');
            }
        });

        static::deleting(function (self $pricing): void {
            if (OrderBillingEntry::withoutGlobalScopes()->where('pricing_version_id', $pricing->id)->exists()) {
                throw new LogicException('COMMERCIAL_PRICING_VERSION_IMMUTABLE: A pricing version used by billing cannot be deleted.');
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function billingEntries(): HasMany
    {
        return $this->hasMany(OrderBillingEntry::class, 'pricing_version_id');
    }
}
