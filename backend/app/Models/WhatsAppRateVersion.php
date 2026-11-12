<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Meta's price per delivered message for a market and category, from a time (append-only). See WhatsAppRateCardService. */
class WhatsAppRateVersion extends Model
{
    use HasUuid;

    public $timestamps = false;

    protected $table = 'whatsapp_rate_versions';

    protected $fillable = ['market', 'category', 'currency', 'rate', 'effective_from', 'source_reference', 'notes', 'recorded_by_id', 'created_at'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:12', 'effective_from' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('WHATSAPP_RATE_IMMUTABLE: Record a new rate from a later time instead.'));
        static::deleting(fn () => throw new \LogicException('WHATSAPP_RATE_IMMUTABLE: Rate history cannot be deleted.'));
    }
}
