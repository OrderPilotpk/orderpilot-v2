<?php

namespace App\Models;

use App\Models\Concerns\InvalidatesMenuCache;
use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuItem extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid, InvalidatesMenuCache;

    protected $fillable = [
        'business_id',
        'category_id',
        'name',
        'description',
        'price',
        'image_url',
        'is_available',
        'is_addon',
        'sort_order',
        'aliases',
        'ingredients',
        'spice_level',
        'dietary_type',
        'serving_size',
        'prep_time_minutes',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_available' => 'boolean',
            'is_addon' => 'boolean',
            'sort_order' => 'integer',
            'aliases' => 'array',
            'ingredients' => 'array',
            'prep_time_minutes' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'category_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(MenuItemVariant::class, 'item_id')->orderBy('sort_order');
    }

    public function addOns(): HasMany
    {
        return $this->hasMany(MenuItemAddOn::class, 'item_id');
    }

    public function attachedAsAddOn(): HasMany
    {
        return $this->hasMany(MenuItemAddOn::class, 'addon_item_id');
    }
}
