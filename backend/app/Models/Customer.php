<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use HasFactory, HasUuid, BelongsToBusiness;

    protected $fillable = [
        'business_id',
        'name',
        'phone',
        'whatsapp_jid',
        'email',
        'notes',
        'total_orders',
        'total_spend',
        'last_active_at',
    ];

    protected function casts(): array
    {
        return [
            'total_orders' => 'integer',
            'total_spend' => 'decimal:2',
            'last_active_at' => 'datetime',
        ];
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }
}
