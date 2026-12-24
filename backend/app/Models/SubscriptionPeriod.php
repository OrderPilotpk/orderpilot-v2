<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** An immutable coverage period. Created only by a verified payment or an audited complimentary grant; voided only by a payment reversal or an audited void. */
class SubscriptionPeriod extends Model
{
    use HasUuid;

    public const SOURCE_PAYMENT = 'payment';

    public const SOURCE_COMPLIMENTARY = 'complimentary';
    protected $fillable = ['business_id', 'subscription_id', 'plan_version_id', 'starts_at', 'ends_at', 'source', 'subscription_payment_id', 'reason', 'created_by_id', 'voided_at', 'voided_by_id', 'void_reason'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'voided_at' => 'datetime'];
    }
}
