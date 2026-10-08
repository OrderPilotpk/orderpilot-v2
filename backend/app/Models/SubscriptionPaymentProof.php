<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubscriptionPaymentProof extends Model
{
    use HasUuid;
    public const UPDATED_AT = null;
    protected $fillable = ['subscription_payment_id','business_id','storage_disk','file_path','original_name','mime_type','file_size_bytes','sha256','uploaded_at','uploaded_by_type','uploaded_by_id'];
    protected function casts(): array { return ['file_size_bytes'=>'integer','uploaded_at'=>'datetime','created_at'=>'datetime']; }
    protected static function booted(): void { static::saving(function (self $model): void { if ($model->exists) throw new LogicException('SUBSCRIPTION_PAYMENT_PROOF_IMMUTABLE: Payment proofs are immutable evidence.'); }); static::deleting(fn () => throw new LogicException('SUBSCRIPTION_PAYMENT_PROOF_IMMUTABLE: Payment proofs are immutable evidence.')); }
    public function payment(): BelongsTo { return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id'); }
    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
}
