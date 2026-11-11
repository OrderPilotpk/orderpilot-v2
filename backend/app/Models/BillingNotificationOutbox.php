<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingNotificationOutbox extends Model
{
    use HasFactory, HasUuid;

    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SUPPRESSED = 'suppressed';

    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_WHATSAPP = 'whatsapp';
    public const CHANNEL_INTERNAL = 'internal';

    public const MODEL_PPO = 'pay_per_order';
    public const MODEL_MONTHLY = 'monthly_subscription';
    public const MODEL_ALL = 'all';

    protected $table = 'billing_notification_outbox';

    protected $fillable = [
        'id',
        'business_id',
        'billing_model',
        'event_type',
        'event_id',
        'entity_type',
        'entity_id',
        'channel',
        'recipient_type',
        'recipient_address',
        'dedupe_key',
        'title',
        'payload',
        'status',
        'suppression_reason',
        'attempts',
        'max_attempts',
        'last_attempt_at',
        'next_attempt_at',
        'sent_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'last_attempt_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * Items eligible to be processed by the dispatcher.
     * Includes queued items, retryable failed items whose delay has elapsed,
     * and orphaned 'processing' items from crashed workers older than $staleMinutes.
     */
    public function scopePending(Builder $query, int $staleMinutes = 10): Builder
    {
        $staleThreshold = now()->subMinutes($staleMinutes);

        return $query->where(function (Builder $q) use ($staleThreshold): void {
            $q->where('status', self::STATUS_QUEUED)
                ->orWhere(function (Builder $retryQ): void {
                    $retryQ->where('status', self::STATUS_FAILED)
                        ->whereColumn('attempts', '<', 'max_attempts')
                        ->where(function (Builder $timeQ): void {
                            $timeQ->whereNull('next_attempt_at')
                                ->orWhere('next_attempt_at', '<=', now());
                        });
                })
                ->orWhere(function (Builder $staleQ) use ($staleThreshold): void {
                    $staleQ->where('status', self::STATUS_PROCESSING)
                        ->where(function (Builder $subQ) use ($staleThreshold): void {
                            $subQ->where('last_attempt_at', '<=', $staleThreshold)
                                ->orWhere(function (Builder $timeNullQ) use ($staleThreshold): void {
                                    $timeNullQ->whereNull('last_attempt_at')
                                        ->where('updated_at', '<=', $staleThreshold);
                                });
                        });
                });
        });
    }
}

