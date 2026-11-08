<?php

namespace App\Models;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A restaurant's claim that it paid into its prepaid wallet. What was claimed (amount, method, reference, proof) never
 * changes; only the verification outcome moves, along the allowed paths: pending -> verified | rejected, verified -> reversed.
 */
class WalletTopUp extends Model
{
    use BelongsToBusiness, HasUuid;

    public const STATUS_PENDING = 'pending_verification';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REVERSED = 'reversed';

    private const TRANSITIONS = [
        self::STATUS_PENDING => [self::STATUS_VERIFIED, self::STATUS_REJECTED],
        self::STATUS_VERIFIED => [self::STATUS_REVERSED],
    ];

    private const IMMUTABLE = [
        'business_id', 'amount_minor', 'currency', 'payment_method', 'reference', 'idempotency_key', 'minimum_applied_minor',
        'proof_disk', 'proof_path', 'proof_original_name', 'proof_mime_type', 'proof_size_bytes', 'proof_sha256',
        'submitted_at', 'submitted_by_type', 'submitted_by_id',
    ];

    protected $table = 'wallet_topups';

    protected $fillable = [
        'id', 'business_id', 'amount_minor', 'currency', 'payment_method', 'reference', 'reference_key', 'status', 'idempotency_key',
        'minimum_applied_minor', 'notes', 'proof_disk', 'proof_path', 'proof_original_name', 'proof_mime_type', 'proof_size_bytes',
        'proof_sha256', 'proof_key', 'submitted_at', 'submitted_by_type', 'submitted_by_id', 'verified_at', 'verified_by_type',
        'verified_by_id', 'rejected_at', 'rejected_by_id', 'rejection_reason', 'reversed_at', 'reversed_by_id', 'reversal_reason',
        'wallet_transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'minimum_applied_minor' => 'integer',
            'proof_size_bytes' => 'integer',
            'submitted_at' => 'datetime',
            'verified_at' => 'datetime',
            'rejected_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (WalletTopUp $topUp) {
            foreach (self::IMMUTABLE as $field) {
                if ($topUp->isDirty($field)) {
                    throw new CommercialAccountingException('WALLET_TOPUP_IMMUTABLE: What a restaurant claimed can never be changed.');
                }
            }
            if ($topUp->isDirty('status')) {
                $from = (string) $topUp->getOriginal('status');
                $to = (string) $topUp->status;
                if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                    throw new CommercialAccountingException("WALLET_TOPUP_STATE_INVALID: A {$from} top-up cannot become {$to}.");
                }
            }
        });
        static::deleting(function () {
            throw new CommercialAccountingException('WALLET_TOPUP_IMMUTABLE: Top-ups are never deleted.');
        });
    }
}
