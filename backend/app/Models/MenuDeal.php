<?php

namespace App\Models;

use App\Models\Concerns\InvalidatesMenuCache;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuDeal extends Model
{
    use HasFactory, HasUuid, InvalidatesMenuCache;

    protected $fillable = [
        'business_id',
        'group_name',
        'name',
        'description',
        'price',
        'original_price',
        'serves_min',
        'serves_max',
        'serving_label',
        'is_available',
        'ai_aliases',
    ];

    protected $casts = [
        'price' => 'float',
        'original_price' => 'float',
        'serves_min' => 'integer',
        'serves_max' => 'integer',
        'is_available' => 'boolean',
        'ai_aliases' => 'array',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(MenuDealItem::class, 'menu_deal_id');
    }
}
