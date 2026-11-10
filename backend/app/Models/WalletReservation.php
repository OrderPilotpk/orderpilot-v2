<?php

namespace App\Models;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Funds held for one open order. Its identity and pricing version never change. The held amount changes only through
 * WalletService::resize (which records a ledger adjustment and raises the revision), and only while the hold is active.
 */
class WalletReservation extends Model
{
    use BelongsToBusiness, HasUuid;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_RELEASED = 'released';

    protected $fillable = [
        'business_id', 'wallet_id', 'source_type', 'source_id', 'amount_minor', 'settled_amount_minor',
        'pricing_version_id', 'revision', 'status', 'reserved_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'settled_amount_minor' => 'integer',
            'revision' => 'integer',
            'reserved_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (WalletReservation $reservation) {
            foreach (['business_id', 'wallet_id', 'source_type', 'source_id', 'pricing_version_id', 'reserved_at'] as $field) {
                if ($reservation->isDirty($field)) {
                    throw new CommercialAccountingException('WALLET_RESERVATION_IMMUTABLE: A reservation can only be resized or closed, never re-pointed.');
                }
            }
            if ($reservation->getOriginal('status') !== self::STATUS_ACTIVE) {
                throw new CommercialAccountingException('WALLET_RESERVATION_CLOSED: A closed reservation cannot change again.');
            }
            // The amount moves only together with a higher revision, which is how the ledger adjustment is tied to it.
            if ($reservation->isDirty('amount_minor') && (int) $reservation->revision <= (int) $reservation->getOriginal('revision')) {
                throw new CommercialAccountingException('WALLET_RESERVATION_IMMUTABLE: The held amount changes only through a recorded adjustment.');
            }
        });
        static::deleting(function () {
            throw new CommercialAccountingException('WALLET_RESERVATION_IMMUTABLE: Reservations are never deleted.');
        });
    }
}
