<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class OrderBillingEntry extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_CHARGED = 'charged';

    public const STATUS_EXCLUDED = 'excluded';

    protected $fillable = [
        'business_id', 'restaurant_order_id', 'order_number_snapshot', 'source_snapshot',
        'pricing_version_id', 'order_value_minor', 'eligible_value_minor',
        'billing_model_snapshot', 'rate_snapshot_basis_points', 'fee_amount_minor',
        'currency', 'billing_status', 'exclusion_reason', 'calculation_breakdown',
        'calculated_at', 'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'order_value_minor' => 'integer',
            'eligible_value_minor' => 'integer',
            'rate_snapshot_basis_points' => 'integer',
            'fee_amount_minor' => 'integer',
            'calculation_breakdown' => 'array',
            'calculated_at' => 'datetime',
            'finalized_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(RestaurantOrder::class, 'restaurant_order_id');
    }

    public function pricingVersion(): BelongsTo
    {
        return $this->belongsTo(BusinessBillingPricingVersion::class, 'pricing_version_id');
    }

    public function statementItem(): HasOne
    {
        return $this->hasOne(BusinessBillingStatementItem::class, 'order_billing_entry_id');
    }
}
