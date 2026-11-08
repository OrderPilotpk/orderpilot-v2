<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A restaurant's prepaid PKR wallet. The numbers here are only ever changed by WalletService, in the same database
 * transaction that appends the matching WalletTransaction, so they can always be re-derived from the ledger.
 */
class BusinessWallet extends Model
{
    use BelongsToBusiness, HasUuid;

    protected $fillable = ['business_id', 'currency', 'balance_minor', 'reserved_minor'];

    protected function casts(): array
    {
        return ['balance_minor' => 'integer', 'reserved_minor' => 'integer'];
    }

    /** Funds that can still be promised to new orders. */
    public function availableMinor(): int
    {
        return (int) $this->balance_minor - (int) $this->reserved_minor;
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class, 'wallet_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(WalletReservation::class, 'wallet_id');
    }
}
