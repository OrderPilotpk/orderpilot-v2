<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** A manual subscription payment claim. Pending, rejected and reversed payments never count as coverage. */
class SubscriptionPayment extends Model
{
    use HasUuid;

    public const PENDING = 'pending_verification';

    public const VERIFIED = 'verified';

    public const REJECTED = 'rejected';

    public const REVERSED = 'reversed';

    /** Never serialised: the proof's storage location is internal. */
    protected $hidden = ['proof_disk', 'proof_path'];
    protected $fillable = ['business_id', 'subscription_invoice_id', 'amount_minor', 'currency', 'collection_method', 'provider', 'provider_reference', 'payment_method', 'external_reference', 'reference_key', 'status', 'accepted_plan_version_id', 'accepted_amount_minor', 'accepted_at', 'submitted_by_id', 'submitted_at', 'verified_by_id', 'verified_at', 'verified_amount_minor', 'rejected_by_id', 'rejected_at', 'reject_reason', 'reversed_by_id', 'reversed_at', 'reverse_reason', 'proof_disk', 'proof_path', 'proof_mime', 'proof_size', 'proof_sha256', 'proof_key', 'idempotency_key'];

    /** Collected money only: verified and not reversed. The one definition lives in CollectedPayments. */
    public function scopeCollected(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Domain\CommercialBilling\Subscriptions\Payments\CollectedPayments::apply($query);
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'accepted_amount_minor' => 'integer', 'verified_amount_minor' => 'integer', 'proof_size' => 'integer', 'accepted_at' => 'datetime', 'submitted_at' => 'datetime', 'verified_at' => 'datetime', 'rejected_at' => 'datetime', 'reversed_at' => 'datetime'];
    }
}
