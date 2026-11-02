<?php

namespace App\Models;

use App\Models\Concerns\InvalidatesMenuCache;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuDealItem extends Model
{
    use HasFactory, HasUuid, InvalidatesMenuCache;

    protected $fillable = [
        'menu_deal_id',
        'menu_item_id',
        'variant_id',
        'quantity',
        'special_instructions',
    ];

    protected $casts = [
        'quantity' => 'integer',
    ];

    public function deal(): BelongsTo
    {
        return $this->belongsTo(MenuDeal::class, 'menu_deal_id');
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'menu_item_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(MenuItemVariant::class, 'variant_id');
    }

    /** An item inside a deal belongs to the business of its deal. */
    public function menuCacheBusinessId(): ?string
    {
        return $this->deal?->business_id;
    }
}
