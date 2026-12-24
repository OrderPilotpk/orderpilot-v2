<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** A payment that needs a human decision (duplicate, wrong amount, unmatched). It never creates a coverage period. */
class SubscriptionPaymentException extends Model
{
    use HasUuid;

    protected $fillable = ['business_id', 'kind', 'amount_minor', 'reference_key', 'related_invoice_id', 'related_payment_id', 'status', 'resolution', 'refund_reference', 'reason', 'created_by_id', 'resolved_by_id', 'confirmed_by_id', 'resolved_at'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'resolved_at' => 'datetime'];
    }
}
