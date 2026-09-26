<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id',
        'name',
        'phone',
        'whatsapp_jid',
        'email',
        'notes',
        'delivery_address',
        'delivery_area',
        'address',
        'area',
        'total_orders',
        'total_spend',
        'is_test',
        'last_active_at',
    ];

    protected function casts(): array
    {
        return [
            'total_orders' => 'integer',
            'total_spend' => 'decimal:2',
            'is_test' => 'boolean',
            'last_active_at' => 'datetime',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(RestaurantOrder::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function getAddressAttribute(): ?string
    {
        return $this->attributes['delivery_address']
            ?? $this->attributes['address']
            ?? null;
    }

    public function setAddressAttribute($value): void
    {
        $this->attributes['delivery_address'] = $value;
    }

    public function getAreaAttribute(): ?string
    {
        return $this->attributes['delivery_area']
            ?? $this->attributes['area']
            ?? null;
    }

    public function setAreaAttribute($value): void
    {
        $this->attributes['delivery_area'] = $value;
    }
}
