<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BusinessAiBillingEvent extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id', 'event_type', 'threshold_percent', 'billing_type', 'idempotency_key',
        'period_start', 'period_end', 'snapshot',
    ];

    protected function casts(): array
    {
        return [
            'threshold_percent' => 'decimal:3',
            'period_start' => 'datetime', 'period_end' => 'datetime', 'snapshot' => 'array',
        ];
    }
}
