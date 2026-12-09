<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** An audited record of an off-platform money refund (never an automatic movement). Append-only; needs a second approver. */
class SubscriptionRefund extends Model
{
    use HasUuid;

    protected $fillable = ['business_id', 'subscription_payment_id', 'exception_id', 'amount_minor', 'currency', 'bank_reference', 'reference_key', 'reason', 'requested_by_id', 'approved_by_id'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }
}
