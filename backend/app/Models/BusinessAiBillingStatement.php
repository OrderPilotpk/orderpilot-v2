<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessAiBillingStatement extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_FINALIZED = 'finalized';

    public const STATUS_VOID = 'void';

    public const TYPE_PREPAID_SUMMARY = 'prepaid_summary';

    public const TYPE_POSTPAID_STATEMENT = 'postpaid_statement';

    public const COLLECTION_NOT_APPLICABLE = 'not_applicable';

    public const COLLECTION_UNPAID = 'unpaid';

    public const COLLECTION_PARTIALLY_PAID = 'partially_paid';

    public const COLLECTION_PAID = 'paid';

    public const COLLECTION_WAIVED = 'waived';

    protected $fillable = [
        'business_id', 'statement_number', 'billing_type', 'statement_type', 'currency',
        'period_start', 'period_end', 'statement_status', 'collection_status', 'provider_cost_pkr',
        'managed_service_fee_pkr', 'billable_ai_total_pkr', 'settled_amount_minor', 'final_payable_amount_minor',
        'outstanding_amount_minor', 'usage_summary', 'financial_snapshot', 'diagnostics',
        'active_period_key', 'finalized_at', 'voided_at', 'waived_at', 'waived_by_type',
        'waived_by_id', 'waiver_reason', 'voided_by_type', 'voided_by_id', 'void_reason',
        'notes', 'created_by_type', 'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'provider_cost_pkr' => 'decimal:12',
            'managed_service_fee_pkr' => 'decimal:12',
            'billable_ai_total_pkr' => 'decimal:12',
            'settled_amount_minor' => 'integer', 'final_payable_amount_minor' => 'integer', 'outstanding_amount_minor' => 'integer',
            'period_start' => 'datetime', 'period_end' => 'datetime', 'finalized_at' => 'datetime',
            'voided_at' => 'datetime', 'waived_at' => 'datetime',
            'usage_summary' => 'array', 'financial_snapshot' => 'array', 'diagnostics' => 'array',
        ];
    }

    public function collections(): HasMany
    {
        return $this->hasMany(BusinessAiStatementCollection::class, 'billing_statement_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
