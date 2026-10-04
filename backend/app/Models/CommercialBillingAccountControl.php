<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommercialBillingAccountControl extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $table = 'commercial_billing_account_controls';

    protected $fillable = [
        'business_id',
        'account_limit_minor',
        'currency',
        'is_restricted',
        'restricted_at',
        'restricted_by_id',
        'restriction_reason',
    ];

    protected function casts(): array
    {
        return [
            'account_limit_minor' => 'integer',
            'is_restricted' => 'boolean',
            'restricted_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function restrictedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restricted_by_id');
    }
}
