<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Who Meta bills for a WhatsApp business number, from a time (append-only). See WhatsAppBillingOwnershipService. */
class WhatsAppNumberBillingOwner extends Model
{
    use HasUuid;

    public const OWNER_RESTAURANT_DIRECT = 'restaurant_direct';

    public const OWNER_ORDERPILOT = 'orderpilot';

    public const OWNER_UNKNOWN = 'unknown';

    public const OWNERS = [self::OWNER_RESTAURANT_DIRECT, self::OWNER_ORDERPILOT, self::OWNER_UNKNOWN];

    public $timestamps = false;

    protected $table = 'whatsapp_number_billing_owners';

    protected $fillable = ['phone_number_id', 'business_id', 'owner', 'effective_from', 'reason', 'set_by_id', 'created_at'];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('WHATSAPP_BILLING_OWNER_IMMUTABLE: Record a new owner from a later time instead.'));
        static::deleting(fn () => throw new \LogicException('WHATSAPP_BILLING_OWNER_IMMUTABLE: Owner history cannot be deleted.'));
    }
}
