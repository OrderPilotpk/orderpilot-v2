<?php

namespace App\Models;

use App\Models\Concerns\InvalidatesMenuCache;
use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuItemAddOn extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid, InvalidatesMenuCache;

    protected $fillable = [
        'business_id',
        'item_id',
        'addon_item_id',
        'name',
        'price',
        'is_available',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_available' => 'boolean',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'item_id');
    }

    public function addonItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'addon_item_id');
    }

    public function getPriceAttribute($value): float
    {
        if ($this->relationLoaded('addonItem') && $this->addonItem) {
            return (float) $this->addonItem->price;
        }
        if ($this->addon_item_id && ! $this->relationLoaded('addonItem')) {
            $addon = $this->addonItem()->first();
            if ($addon) {
                return (float) $addon->price;
            }
        }

        return (float) ($value ?? 0);
    }

    public function getNameAttribute($value): string
    {
        if ($this->relationLoaded('addonItem') && $this->addonItem) {
            return (string) $this->addonItem->name;
        }
        if ($this->addon_item_id && ! $this->relationLoaded('addonItem')) {
            $addon = $this->addonItem()->first();
            if ($addon) {
                return (string) $addon->name;
            }
        }

        return (string) ($value ?? '');
    }

    public function getIsAvailableAttribute($value): bool
    {
        $baseAvail = (bool) ($value ?? true);
        if ($this->relationLoaded('addonItem') && $this->addonItem) {
            return $baseAvail && (bool) $this->addonItem->is_available;
        }
        if ($this->addon_item_id && ! $this->relationLoaded('addonItem')) {
            $addon = $this->addonItem()->first();
            if ($addon) {
                return $baseAvail && (bool) $addon->is_available;
            }
        }

        return $baseAvail;
    }
}
