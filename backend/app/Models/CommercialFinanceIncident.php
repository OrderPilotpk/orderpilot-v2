<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A SuperAdmin finance incident of one restaurant (Phase 7). For OrderPilot staff only, never shown to the restaurant.
 *
 * The opening facts never change. Two things can be added, once each: the clearing (the condition is gone, recorded by the
 * lifecycle) and the resolution (a SuperAdmin closed it, with a reason; audited). Nothing here moves money.
 */
class CommercialFinanceIncident extends Model
{
    use HasUuid;

    public const KIND_NEGATIVE_BALANCE = 'wallet_negative_balance';

    private const CLEARING = ['cleared_at', 'clearing_balance_minor', 'clearing_wallet_transaction_id'];

    private const RESOLUTION = ['resolved_at', 'resolved_by_id', 'resolution_reason'];

    protected $table = 'commercial_finance_incidents';

    protected $fillable = [
        'business_id', 'kind', 'opening_balance_minor', 'opening_wallet_transaction_id', 'opened_at',
        'cleared_at', 'clearing_balance_minor', 'clearing_wallet_transaction_id', 'resolved_at', 'resolved_by_id', 'resolution_reason',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance_minor' => 'integer', 'clearing_balance_minor' => 'integer',
            'opened_at' => 'datetime', 'cleared_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $incident): void {
            foreach (array_keys($incident->getDirty()) as $field) {
                if ($field === 'updated_at') {
                    continue;
                }
                $writeOnce = in_array($field, self::CLEARING, true) || in_array($field, self::RESOLUTION, true);
                if (! $writeOnce || $incident->getOriginal($field) !== null) {
                    throw new \LogicException("FINANCE_INCIDENT_IMMUTABLE: '{$field}' of a finance incident cannot be changed.");
                }
            }
        });
        static::deleting(fn () => throw new \LogicException('FINANCE_INCIDENT_IMMUTABLE: A finance incident cannot be deleted.'));
    }

    public function status(): string
    {
        return match (true) {
            $this->resolved_at !== null => 'resolved',
            $this->cleared_at !== null => 'cleared',
            default => 'open',
        };
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class)->withoutGlobalScopes();
    }

    /** @return array<string, mixed> */
    public function toAdminArray(): array
    {
        return [
            'id' => (string) $this->id, 'business_id' => (string) $this->business_id, 'kind' => $this->kind, 'status' => $this->status(),
            'opening_balance_minor' => $this->opening_balance_minor, 'opening_wallet_transaction_id' => $this->opening_wallet_transaction_id,
            'opened_at' => $this->opened_at?->toIso8601String(), 'cleared_at' => $this->cleared_at?->toIso8601String(),
            'clearing_balance_minor' => $this->clearing_balance_minor, 'clearing_wallet_transaction_id' => $this->clearing_wallet_transaction_id,
            'resolved_at' => $this->resolved_at?->toIso8601String(), 'resolved_by_id' => $this->resolved_by_id, 'resolution_reason' => $this->resolution_reason,
        ];
    }
}
