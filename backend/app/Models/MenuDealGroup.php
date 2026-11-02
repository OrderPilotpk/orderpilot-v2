<?php

namespace App\Models;

use App\Models\Concerns\InvalidatesMenuCache;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuDealGroup extends Model
{
    use HasFactory, HasUuid, InvalidatesMenuCache;

    protected $fillable = [
        'business_id',
        'name',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
