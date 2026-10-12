<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessAiBudgetEntry extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const ENTRY_TYPE_TOP_UP = 'top_up';

    public const ENTRY_TYPE_ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'business_id',
        'entry_type',
        'amount_minor',
        'currency',
        'notes',
        'created_by_type',
        'created_by_id',
        'reference',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
