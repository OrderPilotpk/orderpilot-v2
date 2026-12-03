<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Meta's own count for one business number, one Meta day, one pricing category and type (see the migration). */
class WhatsAppMetaUsagePoint extends Model
{
    use HasUuid;

    protected $table = 'whatsapp_meta_usage_points';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'bucket_start' => 'datetime',
        'bucket_end' => 'datetime',
        'fetched_at' => 'datetime',
        'volume' => 'integer',
    ];
}
