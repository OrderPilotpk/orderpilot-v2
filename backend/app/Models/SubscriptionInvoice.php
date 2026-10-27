<?php

namespace App\Models;

use App\Domain\MultiTenancy\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubscriptionInvoice extends Model
{
    use HasUuid;
    protected $fillable = ['business_id','subscription_id','invoice_number','plan_version_id','period_start','period_end','amount_minor','adjustments_minor','final_payable_minor','settled_minor','outstanding_minor','currency','invoice_status','collection_status','issued_at','due_at','finalized_at','plan_snapshot','receiving_accounts_snapshot'];
    protected function casts(): array { return ['period_start'=>'datetime','period_end'=>'datetime','issued_at'=>'datetime','due_at'=>'datetime','finalized_at'=>'datetime','plan_snapshot'=>'array','receiving_accounts_snapshot'=>'array','amount_minor'=>'integer','adjustments_minor'=>'integer','final_payable_minor'=>'integer','settled_minor'=>'integer','outstanding_minor'=>'integer']; }
    protected static function booted(): void
    {
        static::updating(function (self $invoice): void {
            if ($invoice->isDirty(['business_id', 'subscription_id', 'invoice_number', 'plan_version_id', 'period_start', 'period_end', 'amount_minor', 'adjustments_minor', 'final_payable_minor', 'currency', 'issued_at', 'due_at', 'finalized_at', 'plan_snapshot', 'receiving_accounts_snapshot'])) {
                throw new LogicException('SUBSCRIPTION_INVOICE_FINANCIAL_SNAPSHOT_IMMUTABLE: Finalized invoice identity, billing dates, pricing, and snapshots cannot be rewritten.');
            }

            if ($invoice->isDirty('invoice_status')) {
                $from = $invoice->getOriginal('invoice_status');
                $to = $invoice->invoice_status;
                $settled = (int) $invoice->getOriginal('settled_minor');

                if ($from === 'finalized' && in_array($to, ['superseded', 'voided'], true) && $settled === 0) {
                    return;
                }

                throw new LogicException('SUBSCRIPTION_INVOICE_FINANCIAL_SNAPSHOT_IMMUTABLE: Finalized invoice status cannot be modified unless entirely unpaid and superseding.');
            }
        });
    }
    public function subscription(): BelongsTo { return $this->belongsTo(BusinessSubscription::class, 'subscription_id'); }
    public function planVersion(): BelongsTo { return $this->belongsTo(SubscriptionPlanVersion::class); }
}
