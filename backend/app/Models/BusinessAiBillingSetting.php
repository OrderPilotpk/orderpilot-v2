<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BusinessAiBillingSetting extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const BILLING_TYPE_PREPAID = 'prepaid';

    public const BILLING_TYPE_POSTPAID = 'postpaid';

    public const FEE_MODE_GLOBAL = 'global';

    public const FEE_MODE_CUSTOM = 'custom';

    protected $fillable = [
        'business_id',
        'billing_type',
        'currency',
        'postpaid_spend_limit_minor',
        'hard_stop_enabled',
        'alert_thresholds',
        'managed_fee_mode',
        'managed_fee_percent',
        'billing_cycle_anchor',
    ];

    protected function casts(): array
    {
        return [
            'postpaid_spend_limit_minor' => 'integer',
            'hard_stop_enabled' => 'boolean',
            'alert_thresholds' => 'array',
            'managed_fee_percent' => 'decimal:3',
            'billing_cycle_anchor' => 'integer',
        ];
    }
}
