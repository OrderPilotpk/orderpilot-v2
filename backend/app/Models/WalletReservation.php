<?php

namespace App\Models;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Funds held for one open order. Only its status and closing figures may change; the amount never does. */
class WalletReservation extends Model
{
    use BelongsToBusiness, HasUuid;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_RELEASED = 'released';

    protected $fillable = [
        'business_id', 'wallet_id', 'source_type', 'source_id', 'amount_minor', 'settled_amount_minor',
        'status', 'reserved_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'settled_amount_minor' => 'integer',
            'reserved_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (WalletReservation $reservation) {
            foreach (['business_id', 'wallet_id', 'source_type', 'source_id', 'amount_minor', 'reserved_at'] as $field) {
                if ($reservation->isDirty($field)) {
                    throw new CommercialAccountingException('WALLET_RESERVATION_IMMUTABLE: A reservation can only be closed, never changed.');
                }
            }
            if ($reservation->getOriginal('status') !== self::STATUS_ACTIVE) {
                throw new CommercialAccountingException('WALLET_RESERVATION_CLOSED: A closed reservation cannot change again.');
            }
        });
        static::deleting(function () {
            throw new CommercialAccountingException('WALLET_RESERVATION_IMMUTABLE: Reservations are never deleted.');
        });
    }
}
