<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RestaurantOrderSequence extends Model
{
    protected $table = 'restaurant_order_sequences';

    public $incrementing = false;

    protected $primaryKey = 'business_id';

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'business_id',
        'next_number',
    ];

    protected function casts(): array
    {
        return [
            'next_number' => 'integer',
        ];
    }
}
