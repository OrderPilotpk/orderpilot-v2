<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** An immutable subscription invoice. Only the status moves: open to paid, open to void, paid back to open (payment reversal). */
class SubscriptionInvoice extends Model
{
    use HasUuid;

    public const STATUS_OPEN = 'open';

    public const STATUS_PAID = 'paid';

    public const STATUS_VOID = 'void';

    public const KIND_INITIAL = 'initial';

    public const KIND_RENEWAL = 'renewal';

    public const KIND_REACTIVATION = 'reactivation';
    protected $fillable = ['invoice_number', 'business_id', 'subscription_id', 'plan_version_id', 'plan_snapshot', 'amount_minor', 'currency', 'kind', 'expected_period_start', 'issued_at', 'due_at', 'status', 'terms_changed', 'paid_at', 'void_reason', 'void_by', 'voided_at', 'receiving_accounts_snapshot', 'issue_key', 'reversed_at', 'reversed_payment_id', 'replaced_by_invoice_id'];

    protected function casts(): array
    {
        return ['plan_snapshot' => 'array', 'receiving_accounts_snapshot' => 'array', 'amount_minor' => 'integer', 'expected_period_start' => 'datetime', 'issued_at' => 'datetime', 'due_at' => 'datetime', 'terms_changed' => 'boolean', 'paid_at' => 'datetime', 'voided_at' => 'datetime', 'reversed_at' => 'datetime'];
    }
}
