<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiRun extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id',
        'conversation_id',
        'message_id',
        'request_id',
        'status',
        'intent',
        'confidence',
        'used_tools',
        'prompt_tokens',
        'completion_tokens',
        'latency_ms',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'float',
            'used_tools' => 'array',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'latency_ms' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function toolCalls(): HasMany
    {
        return $this->hasMany(AiToolCall::class, 'ai_run_id');
    }

    public function providerCalls(): HasMany
    {
        return $this->hasMany(AiProviderCall::class, 'ai_run_id');
    }
}
