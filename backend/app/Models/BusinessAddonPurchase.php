<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One immutable paid add-on period (a purchase or a renewal) of a restaurant (Phase 6). See AddonPurchaseService. */
class BusinessAddonPurchase extends Model
{
    use HasUuid;

    public const KIND_PURCHASE = 'purchase';

    public const KIND_RENEWAL = 'renewal';

    public $timestamps = false;

    protected $table = 'business_addon_purchases';

    protected $fillable = ['business_id', 'sku', 'catalog_version_id', 'kind', 'amount_minor', 'currency', 'period_starts_at', 'period_ends_at', 'idempotency_key', 'wallet_transaction_id', 'actor_id', 'created_at'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'period_starts_at' => 'datetime', 'period_ends_at' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('ADDON_PURCHASE_IMMUTABLE: A paid period is never changed; record a correction instead.'));
        static::deleting(fn () => throw new \LogicException('ADDON_PURCHASE_IMMUTABLE: Purchase history cannot be deleted.'));
    }
}
