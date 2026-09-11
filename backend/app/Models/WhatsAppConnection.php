<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WhatsAppConnection extends Model
{
    use HasFactory, HasUuid, BelongsToBusiness;

    protected $table = 'whatsapp_connections';

    protected $fillable = [
        'id',
        'business_id',
        'session_id',
        'phone_number_id',
        'display_phone_number',
        'status',
        'transport',
        'qr_code',
        'last_connected_at',
        'connected_at',
        'disconnected_at',
        'last_seen_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'last_connected_at' => 'datetime',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function sessionSecret(): HasOne
    {
        return $this->hasOne(WhatsAppSessionSecret::class, 'connection_id');
    }
}
