<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A SuperAdmin finance incident of one restaurant (Phase 7). For OrderPilot staff only, never shown to the restaurant.
 *
 * Lifecycle: open → (acknowledged, optional, while the debt remains) → cleared (the wallet is back at zero or above; a fact
 * recorded by the lifecycle) → resolved (a SuperAdmin closed it, with a reason). Resolution is impossible before clearance,
 * so an outstanding negative balance can never be closed out of SuperAdmin's sight.
 *
 * The opening facts never change. The acknowledgement, the clearing and the resolution are each written once. The causing and
 * clearing wallet transactions come from the ledger (`identified`), or are explicitly `unresolved`; never guessed. Nothing
 * here moves money.
 */
class CommercialFinanceIncident extends Model
{
    use HasUuid;

    public const KIND_NEGATIVE_BALANCE = 'wallet_negative_balance';

    public const CAUSE_IDENTIFIED = 'identified';

    /** The ledger cannot tell which transaction it was (several crossings within one second): recorded as such, never guessed. */
    public const CAUSE_UNRESOLVED = 'unresolved';

    private const WRITE_ONCE = [
        'acknowledged_at', 'acknowledged_by_id', 'acknowledgement_note',
        'cleared_at', 'clearing_balance_minor', 'clearing_wallet_transaction_id', 'clearing_cause',
        'resolved_at', 'resolved_by_id', 'resolution_reason',
    ];

    protected $table = 'commercial_finance_incidents';

    protected $fillable = [
        'business_id', 'kind', 'opening_balance_minor', 'opening_wallet_transaction_id', 'opening_cause', 'detected_balance_minor', 'opened_at',
        'acknowledged_at', 'acknowledged_by_id', 'acknowledgement_note',
        'cleared_at', 'clearing_balance_minor', 'clearing_wallet_transaction_id', 'clearing_cause',
        'resolved_at', 'resolved_by_id', 'resolution_reason',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance_minor' => 'integer', 'detected_balance_minor' => 'integer', 'clearing_balance_minor' => 'integer',
            'opened_at' => 'datetime', 'acknowledged_at' => 'datetime', 'cleared_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $incident): void {
            // Backstop of the service rule: final resolution needs actual wallet clearance.
            if ($incident->resolved_at !== null && $incident->cleared_at === null) {
                throw new \LogicException('FINANCE_INCIDENT_NOT_CLEARED: An incident is resolved only after the wallet is back at zero or above.');
            }
        });
        static::updating(function (self $incident): void {
            foreach (array_keys($incident->getDirty()) as $field) {
                if ($field === 'updated_at') {
                    continue;
                }
                if (! in_array($field, self::WRITE_ONCE, true) || $incident->getOriginal($field) !== null) {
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
            $this->acknowledged_at !== null => 'acknowledged',
            default => 'open',
        };
    }

    /** The wallet is still negative (open or acknowledged): it stays in front of SuperAdmin until it is cleared. */
    public function outstanding(): bool
    {
        return $this->cleared_at === null;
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
            'outstanding' => $this->outstanding(),
            'opening_balance_minor' => $this->opening_balance_minor, 'opening_wallet_transaction_id' => $this->opening_wallet_transaction_id,
            'opening_cause' => $this->opening_cause, 'detected_balance_minor' => $this->detected_balance_minor,
            'opened_at' => $this->opened_at?->toIso8601String(),
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(), 'acknowledged_by_id' => $this->acknowledged_by_id,
            'acknowledgement_note' => $this->acknowledgement_note,
            'cleared_at' => $this->cleared_at?->toIso8601String(), 'clearing_balance_minor' => $this->clearing_balance_minor,
            'clearing_wallet_transaction_id' => $this->clearing_wallet_transaction_id, 'clearing_cause' => $this->clearing_cause,
            'resolved_at' => $this->resolved_at?->toIso8601String(), 'resolved_by_id' => $this->resolved_by_id, 'resolution_reason' => $this->resolution_reason,
        ];
    }
}
