<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * What an AI provider invoiced OrderPilot for a period (platform-level, not per restaurant). Append-only: corrections are new
 * rows that supersede an earlier one. See AiProviderInvoiceService.
 */
class AiProviderInvoiceRecord extends Model
{
    use HasUuid;

    public $timestamps = false;

    protected $table = 'ai_provider_invoice_records';

    protected $fillable = [
        'provider', 'period_start', 'period_end', 'invoiced_amount_usd', 'invoice_reference', 'notes', 'revision', 'supersedes_id', 'recorded_by_id', 'created_at',
    ];

    protected function casts(): array
    {
        return ['period_start' => 'datetime', 'period_end' => 'datetime', 'invoiced_amount_usd' => 'decimal:12', 'revision' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('AI_PROVIDER_INVOICE_IMMUTABLE: An invoice record cannot be changed; record a correction that supersedes it.');
        });
        static::deleting(function (): void {
            throw new \LogicException('AI_PROVIDER_INVOICE_IMMUTABLE: An invoice record cannot be deleted; record a correction that supersedes it.');
        });
    }
}
