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
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id',
        'customer_id',
        'remote_jid',
        'canonical_reply_jid',
        'channel',
        'status',
        'handling_mode',
        'ai_status',
        'human_last_activity_at',
        'unread_count',
        'last_message_preview',
        'last_message_at',
        'pinned_at',
        'archived_at',
        'blocked_at',
        'blocked_by',
        'manually_unread_at',
        'cleared_at',
        'cleared_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'unread_count' => 'integer',
            'last_message_at' => 'datetime',
            'human_last_activity_at' => 'datetime',
            'pinned_at' => 'datetime',
            'archived_at' => 'datetime',
            'blocked_at' => 'datetime',
            'manually_unread_at' => 'datetime',
            'cleared_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function isPinned(): bool
    {
        return $this->pinned_at !== null;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    public function isManuallyUnread(): bool
    {
        return $this->manually_unread_at !== null;
    }

    public function isTest(): bool
    {
        return $this->channel === 'test'
            || ($this->metadata['transport'] ?? '') === 'test'
            || ! empty($this->metadata['is_test']);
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
