<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessBillingContract extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const MODEL_PAY_PER_ORDER = 'pay_per_order';

    public const MODEL_MONTHLY_SUBSCRIPTION = 'monthly_subscription';

    public const BILLING_MODELS = [
        self::MODEL_PAY_PER_ORDER,
        self::MODEL_MONTHLY_SUBSCRIPTION,
    ];

    protected $fillable = [
        'business_id',
        'billing_model',
        'effective_from',
        'effective_until',
        'created_by',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
