<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingAdjustment extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const TYPE_REFUND = 'refund';

    public const TYPE_WAIVER = 'waiver';

    public const TYPE_MANUAL = 'manual_adjustment';

    public const TYPE_CORRECTION = 'correction';

    public const TYPE_REVERSAL = 'reversal';

    protected $fillable = [
        'business_id', 'order_billing_entry_id', 'business_billing_statement_id', 'reversal_of_id',
        'adjustment_type', 'amount_minor', 'currency', 'reason', 'reference', 'recorded_by_type',
        'recorded_by_id', 'idempotency_key', 'metadata',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'metadata' => 'array'];
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BusinessBillingStatement::class, 'business_billing_statement_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(OrderBillingEntry::class, 'order_billing_entry_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }
}
