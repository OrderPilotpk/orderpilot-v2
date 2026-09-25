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

    public function isValidManagedConfiguration(): bool
    {
        if (! in_array($this->billing_type, [self::BILLING_TYPE_PREPAID, self::BILLING_TYPE_POSTPAID], true)) {
            return false;
        }

        if ($this->currency !== 'PKR' || ! in_array($this->managed_fee_mode, [self::FEE_MODE_GLOBAL, self::FEE_MODE_CUSTOM], true)) {
            return false;
        }

        if ($this->managed_fee_mode === self::FEE_MODE_CUSTOM
            && (! is_numeric($this->managed_fee_percent) || (float) $this->managed_fee_percent < 0 || (float) $this->managed_fee_percent > 100)) {
            return false;
        }

        return $this->billing_cycle_anchor === null || ($this->billing_cycle_anchor >= 1 && $this->billing_cycle_anchor <= 31);
    }
}
