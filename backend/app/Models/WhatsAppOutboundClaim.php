<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppOutboundClaim extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $table = 'whatsapp_outbound_claims';

    protected $fillable = [
        'business_id',
        'connection_id',
        'message_id',
        'client_message_id',
        'status',
        'lease_until',
        'claim_token',
        'attempts',
        'provider_message_id',
        'last_error',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'lease_until' => 'datetime',
            'attempts' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
