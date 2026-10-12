<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessBillingStatementItem extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_billing_statement_id', 'order_billing_entry_id', 'business_id',
        'restaurant_order_id', 'order_number_snapshot', 'eligible_value_minor',
        'fee_amount_minor', 'currency',
    ];

    protected function casts(): array
    {
        return [
            'eligible_value_minor' => 'integer',
            'fee_amount_minor' => 'integer',
        ];
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BusinessBillingStatement::class, 'business_billing_statement_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(OrderBillingEntry::class, 'order_billing_entry_id');
    }
}
