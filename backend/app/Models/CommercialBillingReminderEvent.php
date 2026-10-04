<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommercialBillingReminderEvent extends Model
{
    use HasFactory, HasUuids;

    public const EVENT_BILL_READY = 'bill_ready';

    public const EVENT_PRE_DUE = 'pre_due';

    public const EVENT_DUE = 'due';

    public const EVENT_OVERDUE_3 = 'overdue_3';

    public const EVENT_OVERDUE_7 = 'overdue_7';

    public const ALL_EVENTS = [
        self::EVENT_BILL_READY,
        self::EVENT_PRE_DUE,
        self::EVENT_DUE,
        self::EVENT_OVERDUE_3,
        self::EVENT_OVERDUE_7,
    ];

    public const COVERAGE_NONE = 'none';

    public const COVERAGE_PARTIAL = 'partial';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'commercial_billing_reminder_events';

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = [
        'id',
        'business_id',
        'business_billing_statement_id',
        'event_type',
        'title',
        'message',
        'currency',
        'amount_due_minor',
        'due_at',
        'pending_payment_minor',
        'payment_coverage_state',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_due_minor' => 'integer',
            'pending_payment_minor' => 'integer',
            'due_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BusinessBillingStatement::class, 'business_billing_statement_id');
    }

    protected static function booted(): void
    {
        static::saving(function (self $event): void {
            if ($event->exists) {
                throw new \LogicException('COMMERCIAL_REMINDER_EVENT_IMMUTABLE: Reminder events are immutable historical snapshots and cannot be updated.');
            }
        });

        static::deleting(function (): void {
            throw new \LogicException('COMMERCIAL_REMINDER_EVENT_IMMUTABLE: Reminder events are immutable historical snapshots and cannot be deleted.');
        });
    }
}
