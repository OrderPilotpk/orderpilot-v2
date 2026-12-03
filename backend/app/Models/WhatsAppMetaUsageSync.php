<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Per business number: the window Meta's pricing analytics have been read for, when, and the last error (see the migration). */
class WhatsAppMetaUsageSync extends Model
{
    use HasUuid;

    protected $table = 'whatsapp_meta_usage_syncs';

    protected $guarded = [];

    protected $casts = [
        'covered_from' => 'datetime',
        'covered_until' => 'datetime',
        'synced_at' => 'datetime',
        'last_attempt_at' => 'datetime',
    ];
}
