<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\BelongsToBusiness;
use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CommercialPaymentProof extends Model
{
    use BelongsToBusiness, HasFactory, HasUuid;

    public const UPDATED_AT = null;

    protected $fillable = [
        'commercial_payment_id', 'business_id', 'storage_disk', 'file_path', 'original_name', 'mime_type',
        'file_size_bytes', 'sha256', 'uploaded_at', 'uploaded_by_type', 'uploaded_by_id',
    ];

    protected function casts(): array
    {
        return ['file_size_bytes' => 'integer', 'uploaded_at' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $proof): void {
            if ($proof->exists) {
                throw new LogicException('COMMERCIAL_PAYMENT_PROOF_IMMUTABLE: Payment proofs are append-only evidence history.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('COMMERCIAL_PAYMENT_PROOF_IMMUTABLE: Payment proofs are append-only evidence history.');
        });
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(CommercialPayment::class, 'commercial_payment_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
