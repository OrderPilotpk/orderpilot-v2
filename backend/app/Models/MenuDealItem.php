<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuDealItem extends Model
{
    use HasFactory, HasUuid;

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
}
