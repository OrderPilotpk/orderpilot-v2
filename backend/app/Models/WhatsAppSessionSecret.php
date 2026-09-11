<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppSessionSecret extends Model
{
    use HasFactory, HasUuid, BelongsToBusiness;

    protected $table = 'whatsapp_session_secrets';

    protected $fillable = [
        'business_id',
        'connection_id',
        'encrypted_creds',
        'encrypted_keys',
    ];

    protected $hidden = [
        'encrypted_creds',
        'encrypted_keys',
    ];

    protected function casts(): array
    {
        return [
            'encrypted_creds' => 'encrypted',
            'encrypted_keys' => 'encrypted',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConnection::class, 'connection_id');
    }
}
