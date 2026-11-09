<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

class BusinessBillingPricingVersion extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id', 'billing_model', 'rate_basis_points', 'minimum_fee_minor',
        'maximum_fee_minor', 'billable_sources', 'eligible_value_components',
        'discount_treatment', 'charge_trigger', 'billing_cycle', 'currency',
        'effective_from', 'effective_until', 'version', 'created_by', 'pricing_source', 'payg_settings_version_id',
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
            $calculationFields = ['billing_model', 'rate_basis_points', 'minimum_fee_minor', 'maximum_fee_minor', 'billable_sources', 'eligible_value_components', 'discount_treatment', 'charge_trigger', 'billing_cycle', 'currency', 'effective_from', 'version'];
            $usedByBilling = OrderBillingEntry::withoutGlobalScopes()->where('pricing_version_id', $pricing->id)->exists();
            if (! $usedByBilling) {
                return;
            }

            // What a charged order was calculated with never changes.
            if ($pricing->isDirty($calculationFields)) {
                throw new LogicException('COMMERCIAL_PRICING_VERSION_IMMUTABLE: A pricing version used by billing cannot be changed.');
            }

            // Only the END of the period may be closed, and only after the last order that was billed with this
            // version (a version is picked by the order's completion time), so changing the rate with
            // "supersede" works for a restaurant that already has charged orders.
            if ($pricing->isDirty('effective_until')) {
                $until = $pricing->effective_until;
                $lastBilledAt = RestaurantOrder::withoutGlobalScopes()
                    ->whereIn('id', OrderBillingEntry::withoutGlobalScopes()->where('pricing_version_id', $pricing->id)->select('restaurant_order_id'))
                    ->max('completed_at');
                if ($until === null || ($lastBilledAt !== null && ! $until->greaterThan(Carbon::parse($lastBilledAt)))) {
                    throw new LogicException('COMMERCIAL_PRICING_VERSION_IMMUTABLE: A pricing version used by billing can only end after the last order billed with it ('.($lastBilledAt !== null ? Carbon::parse($lastBilledAt)->toIso8601String() : 'none').').');
                }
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
