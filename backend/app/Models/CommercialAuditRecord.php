<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommercialAuditRecord extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    protected $fillable = [
        'business_id', 'action', 'auditable_type', 'auditable_id', 'actor_type', 'actor_id',
        'reason', 'reference', 'old_values', 'new_values', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array'];
    }

    /**
     * An audit record is written once and never changed (Phase 3: commission refunds rely on it). Nothing in the application
     * updates one; a tenant purge removes them through the foreign key, which this does not affect.
     */
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('COMMERCIAL_AUDIT_IMMUTABLE: A commercial audit record cannot be changed.');
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
