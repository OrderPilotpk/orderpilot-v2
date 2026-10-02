<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CommercialPayment extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const STATUS_PENDING = 'pending_verification';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REVERSED = 'reversed';

    public const METHODS = ['bank_transfer', 'easypaisa', 'jazzcash', 'raast', 'cash', 'other'];

    protected $fillable = [
        'business_id', 'amount_minor', 'currency', 'payment_method', 'external_reference', 'status',
        'submitted_at', 'submitted_by_type', 'submitted_by_id', 'verified_at', 'verified_by_type',
        'verified_by_id', 'rejected_at', 'rejected_by_type', 'rejected_by_id', 'rejection_reason',
        'reversed_at', 'reversed_by_type', 'reversed_by_id', 'reversal_reason', 'idempotency_key', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'submitted_at' => 'datetime',
            'verified_at' => 'datetime',
            'rejected_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(CommercialPaymentAllocation::class);
    }

    public function proof(): HasOne
    {
        return $this->hasOne(CommercialPaymentProof::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
