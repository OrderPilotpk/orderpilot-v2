<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BusinessBillingStatement extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const STATUS_OPEN = 'open';

    public const STATUS_FINALIZED = 'finalized';

    public const STATUS_DISPUTED = 'disputed';

    public const COLLECTION_UNPAID = 'unpaid';

    public const COLLECTION_PARTIAL = 'partial';

    public const COLLECTION_PAID = 'paid';

    protected $fillable = [
        'business_id', 'statement_number', 'period_start', 'period_end', 'billable_orders',
        'eligible_order_value_minor', 'gross_fee_minor', 'adjustments_minor', 'final_payable_minor',
        'settled_minor', 'outstanding_minor', 'currency', 'statement_status', 'collection_status',
        'entry_snapshot', 'receiving_accounts_snapshot', 'finalized_at', 'due_at', 'finalized_by_type', 'finalized_by_id',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'datetime', 'period_end' => 'datetime', 'finalized_at' => 'datetime', 'due_at' => 'datetime',
            'entry_snapshot' => 'array', 'receiving_accounts_snapshot' => 'array', 'billable_orders' => 'integer',
            'eligible_order_value_minor' => 'integer', 'gross_fee_minor' => 'integer',
            'adjustments_minor' => 'integer', 'final_payable_minor' => 'integer',
            'settled_minor' => 'integer', 'outstanding_minor' => 'integer',
        ];
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(BillingAdjustment::class, 'business_billing_statement_id');
    }

    public function collections(): HasMany
    {
        return $this->hasMany(CommercialBillingCollection::class, 'business_billing_statement_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BusinessBillingStatementItem::class, 'business_billing_statement_id');
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(CommercialPaymentAllocation::class, 'business_billing_statement_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CommercialStatementDocument::class, 'business_billing_statement_id');
    }

    public function weeklyBillDocument(): HasOne
    {
        return $this->hasOne(CommercialStatementDocument::class, 'business_billing_statement_id')
            ->where('document_type', CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF);
    }

    public function reminderEvents(): HasMany
    {
        return $this->hasMany(CommercialBillingReminderEvent::class, 'business_billing_statement_id');
    }
}
