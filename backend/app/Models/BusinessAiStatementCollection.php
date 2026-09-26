<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessAiStatementCollection extends Model
{
    use HasFactory, HasUuid;

    public const STATUS_RECORDED = 'recorded';

    public const STATUS_REVERSED = 'reversed';

    protected $fillable = [
        'billing_statement_id', 'amount_minor', 'currency', 'payment_method', 'reference', 'idempotency_key', 'notes',
        'collected_at', 'recorded_by_type', 'recorded_by_id', 'status', 'reversed_at', 'reversal_reason',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'collected_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BusinessAiBillingStatement::class, 'billing_statement_id');
    }
}
