<?php

namespace App\Domain\SubscriptionBilling;

use App\Models\Business;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAllocation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class SubscriptionPaymentService
{
    public function __construct(private readonly SubscriptionAuditService $audit) {}

    /** @param array<string,mixed> $attributes */
    public function submit(string $businessId, array $attributes, string $actorId): SubscriptionPayment
    {
        $amount = (int) ($attributes['amount_minor'] ?? 0); $currency = strtoupper(trim((string) ($attributes['currency'] ?? ''))); $method = strtolower(trim((string) ($attributes['payment_method'] ?? ''))); $key = $this->nullable($attributes['idempotency_key'] ?? null); $reference = $this->nullable($attributes['external_reference'] ?? null);
        if ($amount <= 0) throw new InvalidArgumentException('SUBSCRIPTION_PAYMENT_AMOUNT_INVALID: Payment amount must be positive minor units.');
        if (! preg_match('/^[A-Z]{3}$/', $currency)) throw new InvalidArgumentException('SUBSCRIPTION_PAYMENT_CURRENCY_INVALID: Currency must be a three-letter code.');
        if (! in_array($method, SubscriptionPayment::METHODS, true)) throw new InvalidArgumentException('SUBSCRIPTION_PAYMENT_METHOD_INVALID: Payment method must use an approved receiving-account method.');
        try {
            return DB::transaction(function () use ($businessId, $amount, $currency, $method, $key, $reference, $attributes, $actorId): SubscriptionPayment {
                Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
                if (! CommercialReceivingAccount::query()->where('is_active', true)->where('method', $method)->exists()) throw new LogicException('SUBSCRIPTION_PAYMENT_RECEIVING_ACCOUNT_INVALID: No approved active receiving account supports this method.');
                if ($key && ($existing = SubscriptionPayment::query()->where('business_id', $businessId)->where('idempotency_key', $key)->first())) return $this->sameIntent($existing, $amount, $currency, $method, $reference);
                $payment = SubscriptionPayment::create(['business_id'=>$businessId,'amount_minor'=>$amount,'currency'=>$currency,'payment_method'=>$method,'external_reference'=>$reference,'status'=>SubscriptionPayment::STATUS_PENDING,'submitted_at'=>now(),'submitted_by_type'=>'user','submitted_by_id'=>$actorId,'idempotency_key'=>$key,'notes'=>$this->nullable($attributes['notes'] ?? null)]);
                $this->audit->record($businessId, null, 'subscription_payment_submitted', $actorId, null, ['payment_id'=>$payment->id,'amount_minor'=>$amount,'currency'=>$currency,'payment_method'=>$method,'status'=>$payment->status]);
                return $payment;
            });
        } catch (QueryException $exception) {
            if (! $key || ! $this->isUnique($exception)) throw $exception;
            return $this->sameIntent(SubscriptionPayment::query()->where('business_id', $businessId)->where('idempotency_key', $key)->firstOrFail(), $amount, $currency, $method, $reference);
        }
    }

    /** @param array<int,array{invoice_id:string,amount_minor:int}> $allocations */
    public function verify(string $paymentId, array $allocations, string $actorId): SubscriptionPayment
    {
        $normalized = $this->allocations($allocations);
        return DB::transaction(function () use ($paymentId, $normalized, $actorId): SubscriptionPayment {
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($paymentId);
            if ($payment->status === SubscriptionPayment::STATUS_VERIFIED) {
                $stored = $payment->allocations()->get(['subscription_invoice_id','amount_minor'])->map(fn ($a) => ['invoice_id'=>$a->subscription_invoice_id,'amount_minor'=>(int) $a->amount_minor]);
                if ($this->canonical($normalized)->all() !== $this->canonical($stored)->all()) throw new LogicException('SUBSCRIPTION_PAYMENT_VERIFICATION_CONFLICT: Verified allocations differ from the original intent.');
                return $payment->fresh('allocations');
            }
            if ($payment->status !== SubscriptionPayment::STATUS_PENDING) throw new LogicException('SUBSCRIPTION_PAYMENT_NOT_PENDING: Only pending payments can be verified.');
            if (! $payment->proof()->exists()) throw new LogicException('SUBSCRIPTION_PAYMENT_PROOF_REQUIRED: Manual payment verification requires immutable payment proof evidence.');
            if ($normalized->sum('amount_minor') !== (int) $payment->amount_minor) throw new LogicException('SUBSCRIPTION_PAYMENT_ALLOCATION_TOTAL_MISMATCH: Allocations must equal payment amount.');
            $ids = $normalized->pluck('invoice_id')->sort()->values();
            $invoices = SubscriptionInvoice::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($invoices->count() !== $ids->count()) throw new LogicException('SUBSCRIPTION_PAYMENT_INVOICE_INVALID: One or more invoices do not exist.');
            foreach ($ids as $id) {
                $invoice = $invoices[$id]; $allocation = (int) $normalized->firstWhere('invoice_id', $id)['amount_minor'];
                if ($invoice->business_id !== $payment->business_id) throw new LogicException('SUBSCRIPTION_PAYMENT_CROSS_TENANT_REFERENCE: Invoice belongs to another business.');
                if ($invoice->invoice_status !== 'finalized') throw new LogicException('SUBSCRIPTION_PAYMENT_REQUIRES_FINALIZED: Only finalized invoices may be allocated.');
                if (strtoupper($invoice->currency) !== $payment->currency) throw new LogicException('SUBSCRIPTION_PAYMENT_CURRENCY_MISMATCH: Invoice and payment currencies must match.');
                $this->recalculate($invoice); if ($allocation > (int) $invoice->fresh()->outstanding_minor) throw new LogicException('SUBSCRIPTION_PAYMENT_OVERALLOCATION: Allocation exceeds invoice outstanding balance.');
            }
            foreach ($normalized as $allocation) SubscriptionPaymentAllocation::create(['subscription_payment_id'=>$payment->id,'subscription_invoice_id'=>$allocation['invoice_id'],'business_id'=>$payment->business_id,'amount_minor'=>$allocation['amount_minor']]);
            $payment->update(['status'=>SubscriptionPayment::STATUS_VERIFIED,'verified_at'=>now(),'verified_by_type'=>'user','verified_by_id'=>$actorId]);
            foreach ($invoices as $invoice) $this->recalculate($invoice);
            $this->audit->record($payment->business_id, null, 'subscription_payment_verified', $actorId, ['status'=>SubscriptionPayment::STATUS_PENDING], ['payment_id'=>$payment->id,'status'=>SubscriptionPayment::STATUS_VERIFIED,'allocations'=>$normalized->all()]);
            return $payment->fresh('allocations');
        });
    }

    public function reject(string $paymentId, string $reason, string $actorId): SubscriptionPayment { return $this->decide($paymentId, $reason, $actorId, false); }
    public function reverse(string $paymentId, string $reason, string $actorId): SubscriptionPayment { return $this->decide($paymentId, $reason, $actorId, true); }

    private function decide(string $paymentId, string $reason, string $actorId, bool $reverse): SubscriptionPayment
    {
        $reason = trim($reason); if ($reason === '') throw new InvalidArgumentException('SUBSCRIPTION_PAYMENT_REASON_REQUIRED: A reason is required.');
        return DB::transaction(function () use ($paymentId, $reason, $actorId, $reverse): SubscriptionPayment {
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($paymentId);
            if ($reverse && $payment->status === SubscriptionPayment::STATUS_REVERSED) return $payment->fresh('allocations');
            if ($reverse ? $payment->status !== SubscriptionPayment::STATUS_VERIFIED : $payment->status !== SubscriptionPayment::STATUS_PENDING) throw new LogicException($reverse ? 'SUBSCRIPTION_PAYMENT_NOT_VERIFIED: Only verified payments can be reversed.' : 'SUBSCRIPTION_PAYMENT_NOT_PENDING: Only pending payments can be rejected.');
            if (! $reverse && $payment->allocations()->exists()) throw new LogicException('SUBSCRIPTION_PAYMENT_HAS_ALLOCATIONS: Allocated payments cannot be rejected.');
            // A locking allocation read is a current read under MySQL REPEATABLE READ. Do it
            // before the similarly ordered invoice locks so recalculation never uses a stale
            // snapshot while another payment verification is committing for the same invoice.
            $invoiceIds = $reverse
                ? SubscriptionPaymentAllocation::query()
                    ->where('subscription_payment_id', $payment->id)
                    ->orderBy('subscription_invoice_id')
                    ->lockForUpdate()
                    ->pluck('subscription_invoice_id')
                : collect();
            $invoices = $reverse
                ? SubscriptionInvoice::query()->whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get()
                : collect();
            $payment->update($reverse ? ['status'=>SubscriptionPayment::STATUS_REVERSED,'reversed_at'=>now(),'reversed_by_type'=>'user','reversed_by_id'=>$actorId,'reversal_reason'=>$reason] : ['status'=>SubscriptionPayment::STATUS_REJECTED,'rejected_at'=>now(),'rejected_by_type'=>'user','rejected_by_id'=>$actorId,'rejection_reason'=>$reason]);
            foreach ($invoices as $invoice) $this->recalculate($invoice);
            $this->audit->record($payment->business_id, null, $reverse ? 'subscription_payment_reversed' : 'subscription_payment_rejected', $actorId, ['status'=>$reverse ? SubscriptionPayment::STATUS_VERIFIED : SubscriptionPayment::STATUS_PENDING], ['payment_id'=>$payment->id,'status'=>$payment->status,'reason'=>$reason]);
            return $payment->fresh('allocations');
        });
    }

    public function recalculate(SubscriptionInvoice $invoice): void
    {
        // Callers hold the invoice row lock before aggregating verified allocations.
        $settled = (int) SubscriptionPaymentAllocation::query()->join('subscription_payments', 'subscription_payments.id', '=', 'subscription_payment_allocations.subscription_payment_id')->where('subscription_invoice_id', $invoice->id)->where('subscription_payments.status', SubscriptionPayment::STATUS_VERIFIED)->sum('subscription_payment_allocations.amount_minor');
        $outstanding = max(0, (int) $invoice->final_payable_minor - $settled);
        $invoice->update(['settled_minor'=>$settled,'outstanding_minor'=>$outstanding,'collection_status'=>$outstanding === 0 ? 'paid' : ($settled > 0 ? 'partial' : 'unpaid')]);
    }

    /** @param array<int,array{invoice_id:string,amount_minor:int}> $rows @return Collection<int,array{invoice_id:string,amount_minor:int}> */
    private function allocations(array $rows): Collection { if ($rows === []) throw new InvalidArgumentException('SUBSCRIPTION_PAYMENT_ALLOCATIONS_REQUIRED: At least one allocation is required.'); $result=collect($rows)->map(function ($row) { $id=trim((string)($row['invoice_id']??'')); $amount=(int)($row['amount_minor']??0); if ($id===''||$amount<=0) throw new InvalidArgumentException('SUBSCRIPTION_PAYMENT_ALLOCATION_INVALID: Invoice and positive amount are required.'); return ['invoice_id'=>$id,'amount_minor'=>$amount]; }); if ($result->pluck('invoice_id')->unique()->count() !== $result->count()) throw new InvalidArgumentException('SUBSCRIPTION_PAYMENT_DUPLICATE_INVOICE: An invoice may only appear once.'); return $result; }
    private function canonical(Collection $rows): Collection { return $rows->map(fn ($r)=>['invoice_id'=>(string)$r['invoice_id'],'amount_minor'=>(int)$r['amount_minor']])->sortBy('invoice_id')->values(); }
    private function nullable(mixed $value): ?string { $value=trim((string)$value); return $value===''?null:$value; }
    private function sameIntent(SubscriptionPayment $payment,int $amount,string $currency,string $method,?string $reference): SubscriptionPayment { if ([(int)$payment->amount_minor,strtoupper($payment->currency),$payment->payment_method,$this->nullable($payment->external_reference)] !== [$amount,$currency,$method,$reference]) throw new LogicException('SUBSCRIPTION_PAYMENT_IDEMPOTENCY_CONFLICT: Idempotency key has a different payment intent.'); return $payment; }
    private function isUnique(QueryException $e): bool { return in_array((string)$e->getCode(),['23000','23505'],true)||str_contains(strtolower($e->getMessage()),'unique'); }
}
