<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommercialPaymentAllocation extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const UPDATED_AT = null;

    protected $fillable = [
        'commercial_payment_id', 'business_billing_statement_id', 'business_id', 'amount_minor',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'created_at' => 'datetime'];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(CommercialPayment::class, 'commercial_payment_id');
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BusinessBillingStatement::class, 'business_billing_statement_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
