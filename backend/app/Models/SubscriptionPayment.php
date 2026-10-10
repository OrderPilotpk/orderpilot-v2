<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class SubscriptionPayment extends Model
{
    use HasUuid;
    public const STATUS_PENDING = 'pending_verification'; public const STATUS_VERIFIED = 'verified'; public const STATUS_REJECTED = 'rejected'; public const STATUS_REVERSED = 'reversed';
    public const METHODS = ['bank_transfer', 'easypaisa', 'jazzcash', 'raast'];
    protected $fillable = ['business_id','amount_minor','currency','payment_method','external_reference','status','submitted_at','submitted_by_type','submitted_by_id','verified_at','verified_by_type','verified_by_id','rejected_at','rejected_by_type','rejected_by_id','rejection_reason','reversed_at','reversed_by_type','reversed_by_id','reversal_reason','idempotency_key','notes'];
    protected function casts(): array { return ['amount_minor'=>'integer','submitted_at'=>'datetime','verified_at'=>'datetime','rejected_at'=>'datetime','reversed_at'=>'datetime']; }
    protected static function booted(): void { static::updating(function (self $payment): void { if ($payment->isDirty(['business_id','amount_minor','currency','payment_method','external_reference','submitted_at','submitted_by_type','submitted_by_id','idempotency_key'])) throw new LogicException('SUBSCRIPTION_PAYMENT_INTENT_IMMUTABLE: Payment submission intent cannot be rewritten.'); }); }
    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
    public function allocations(): HasMany { return $this->hasMany(SubscriptionPaymentAllocation::class); }
    public function proof(): HasOne { return $this->hasOne(SubscriptionPaymentProof::class); }
}
