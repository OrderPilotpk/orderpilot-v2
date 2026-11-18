<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Delivery progress of one event to one recipient on one channel (state machine: PaygNotificationDeliveryService). */
class CommercialNotificationDelivery extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const SUPPRESSED = 'suppressed';

    public const TERMINAL = [self::SENT, self::FAILED, self::CANCELLED, self::SUPPRESSED];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'commercial_notification_deliveries';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['next_attempt_at' => 'datetime', 'lease_expires_at' => 'datetime', 'sent_at' => 'datetime', 'attempts' => 'integer'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(CommercialNotificationEvent::class, 'event_id');
    }
}
