<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommercialBillingCollection extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const STATUS_RECORDED = 'recorded';

    public const STATUS_REVERSAL = 'reversal';

    protected $fillable = [
        'business_id', 'business_billing_statement_id', 'reversal_of_id', 'amount_minor', 'currency',
        'status', 'collected_at', 'reference', 'notes', 'recorded_by_type', 'recorded_by_id',
        'idempotency_key', 'reversal_reason',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'collected_at' => 'datetime'];
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BusinessBillingStatement::class, 'business_billing_statement_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }
}
