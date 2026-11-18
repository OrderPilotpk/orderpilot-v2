<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An immutable PAYG notification event: facts, the recipient snapshot and the mode it was generated in. Never updated or deleted. */
class CommercialNotificationEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const MODE_OBSERVE = 'observe';

    public const MODE_ON = 'on';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'commercial_notification_events';

    protected $fillable = ['id', 'business_id', 'kind', 'dedupe_key', 'facts', 'generation_mode', 'occurred_at', 'created_at'];

    protected function casts(): array
    {
        return ['facts' => 'array', 'occurred_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(CommercialNotificationDelivery::class, 'event_id');
    }

    /** The facts a notice may show: everything except the recipient snapshot (other members' ids never leave the server). */
    public function publicFacts(): array
    {
        $facts = (array) $this->facts;
        unset($facts['recipient_snapshot']);

        return $facts;
    }

    protected static function booted(): void
    {
        static::saving(function (self $event): void {
            if ($event->exists) {
                throw new \LogicException('COMMERCIAL_NOTIFICATION_EVENT_IMMUTABLE: notification events and their recipient snapshot cannot be updated.');
            }
        });
        static::deleting(function (): void {
            throw new \LogicException('COMMERCIAL_NOTIFICATION_EVENT_IMMUTABLE: notification events cannot be deleted.');
        });
    }
}
