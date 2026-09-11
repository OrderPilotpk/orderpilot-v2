<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WhatsAppGatewayEvent extends Model
{
    use HasFactory, HasUuid, BelongsToBusiness;

    protected $table = 'whatsapp_gateway_events';

    protected $fillable = [
        'business_id',
        'event_type',
        'gateway_message_id',
        'payload',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }
}
