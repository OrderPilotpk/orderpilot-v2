<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubscriptionPaymentAllocation extends Model
{
    use HasUuid;
    public const UPDATED_AT = null;
    protected $fillable = ['subscription_payment_id','subscription_invoice_id','business_id','amount_minor'];
    protected function casts(): array { return ['amount_minor'=>'integer','created_at'=>'datetime']; }
    protected static function booted(): void { static::saving(function (self $model): void { if ($model->exists) throw new LogicException('SUBSCRIPTION_PAYMENT_ALLOCATION_IMMUTABLE: Allocations are append-only accounting history.'); }); static::deleting(fn () => throw new LogicException('SUBSCRIPTION_PAYMENT_ALLOCATION_IMMUTABLE: Allocations are append-only accounting history.')); }
    public function payment(): BelongsTo { return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id'); }
    public function invoice(): BelongsTo { return $this->belongsTo(SubscriptionInvoice::class, 'subscription_invoice_id'); }
    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
}
