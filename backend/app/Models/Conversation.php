<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    use HasFactory, HasUuid, BelongsToBusiness;

    protected $fillable = [
        'business_id',
        'customer_id',
        'remote_jid',
        'canonical_reply_jid',
        'channel',
        'status',
        'handling_mode',
        'ai_status',
        'unread_count',
        'last_message_preview',
        'last_message_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'unread_count' => 'integer',
            'last_message_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function isTest(): bool
    {
        return $this->channel === 'test' 
            || ($this->metadata['transport'] ?? '') === 'test' 
            || !empty($this->metadata['is_test']);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
