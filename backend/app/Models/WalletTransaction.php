<?php

namespace App\Models;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One immutable line of the wallet ledger. It is never updated or deleted; mistakes are fixed by a reversal. */
class WalletTransaction extends Model
{
    use BelongsToBusiness, HasUuid;

    public const TYPE_CREDIT = 'credit';

    public const TYPE_RESERVATION = 'reservation';

    public const TYPE_ADJUSTMENT = 'reservation_adjustment';

    public const TYPE_RELEASE = 'release';

    public const TYPE_DEBIT = 'debit';

    public const TYPE_REVERSAL = 'reversal';

    public $timestamps = false;

    protected $fillable = [
        'business_id', 'wallet_id', 'type', 'amount_minor', 'balance_delta_minor', 'reserved_delta_minor',
        'balance_after_minor', 'reserved_after_minor', 'currency', 'source_type', 'source_id', 'reservation_id',
        'revision', 'reverses_transaction_id', 'idempotency_key', 'reason', 'actor_type', 'actor_id', 'metadata', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'balance_delta_minor' => 'integer',
            'reserved_delta_minor' => 'integer',
            'balance_after_minor' => 'integer',
            'reserved_after_minor' => 'integer',
            'revision' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new CommercialAccountingException('WALLET_LEDGER_IMMUTABLE: Ledger rows are never changed. Post a reversal instead.');
        });
        static::deleting(function () {
            throw new CommercialAccountingException('WALLET_LEDGER_IMMUTABLE: Ledger rows are never deleted. Post a reversal instead.');
        });
    }
}
