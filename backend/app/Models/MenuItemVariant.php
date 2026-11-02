<?php

namespace App\Models;

use App\Models\Concerns\InvalidatesMenuCache;
use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuItemVariant extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid, InvalidatesMenuCache;

    protected $fillable = [
        'business_id',
        'item_id',
        'name',
        'price_override',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price_override' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'item_id');
    }
}
