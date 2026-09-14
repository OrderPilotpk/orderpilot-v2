<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartItem extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'cart_id',
        'menu_item_id',
        'menu_deal_id',
        'item_name_snapshot',
        'unit_price',
        'quantity',
        'variant_id',
        'variant_name_snapshot',
        'variant_price_adjustment',
        'add_ons_snapshot',
        'deal_snapshot',
        'special_instructions',
        'line_total',
    ];

    protected $casts = [
        'unit_price' => 'float',
        'quantity' => 'integer',
        'variant_price_adjustment' => 'float',
        'add_ons_snapshot' => 'array',
        'deal_snapshot' => 'array',
        'line_total' => 'float',
    ];

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(MenuDeal::class, 'menu_deal_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(MenuItemVariant::class, 'variant_id');
    }
}
