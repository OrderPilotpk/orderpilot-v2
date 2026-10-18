<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Message extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'business_id',
        'conversation_id',
        'whatsapp_message_id',
        'client_message_id',
        'remote_jid',
        'direction',
        'sender_type',
        'content',
        'message_type',
        'status',
        'turn_sequence',
        'metadata',
        'deleted_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'turn_sequence' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function getMediaPathAttribute(): ?string
    {
        return $this->metadata['media_path'] ?? null;
    }

    public function getDeliveredAtAttribute(): ?\Carbon\Carbon
    {
        return isset($this->metadata['delivered_at'])
            ? \Carbon\Carbon::parse($this->metadata['delivered_at'])
            : null;
    }

    public function getReadAtAttribute(): ?\Carbon\Carbon
    {
        return isset($this->metadata['read_at'])
            ? \Carbon\Carbon::parse($this->metadata['read_at'])
            : null;
    }
}
