<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MenuFlyer extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $table = 'menu_flyers';

    protected $fillable = [
        'business_id',
        'storage_disk',
        'original_name',
        'file_path',
        'file_url',
        'file_size',
        'mime_type',
        'extension',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
        ];
    }
}
