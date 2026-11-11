<?php

namespace App\Domain\SubscriptionBilling;

use App\Models\Business;
use App\Models\BusinessSubscription;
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
    public function __construct(
        private readonly SubscriptionAuditService $audit,
        private readonly SubscriptionInvoiceService $invoices,
        private readonly CalendarBillingAnchor $anchor,
        private readonly \App\Domain\Billing\BillingContractResolver $contracts
    ) {}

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
                event(new \App\Domain\Billing\Events\MonthlyPaymentSubmittedEvent($payment, now(), $actorId));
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
            $businessId = SubscriptionPayment::query()->whereKey($paymentId)->value('business_id');
            Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($paymentId);
            if ($payment->status === SubscriptionPayment::STATUS_VERIFIED) {
                $stored = $payment->allocations()->get(['subscription_invoice_id','amount_minor'])->map(fn ($a) => ['invoice_id'=>$a->subscription_invoice_id,'amount_minor'=>(int) $a->amount_minor]);
                if ($this->canonical($normalized)->all() === $this->canonical($stored)->all()) {
                    return $payment->fresh('allocations');
                }

                // Check if stored allocations correspond to superseding replacement invoices of the requested invoices
                $replacementInvoices = SubscriptionInvoice::query()
                    ->whereIn('id', $stored->pluck('invoice_id'))
                    ->get()
                    ->keyBy('id');

                $mappedStored = $stored->map(function ($s) use ($replacementInvoices) {
                    $inv = $replacementInvoices->get($s['invoice_id']);
                    $originalId = $inv?->plan_snapshot['supersedes_invoice_id'] ?? $s['invoice_id'];
                    return ['invoice_id' => $originalId, 'amount_minor' => $s['amount_minor']];
                });

                if ($this->canonical($normalized)->all() === $this->canonical($mappedStored)->all()) {
                    return $payment->fresh('allocations');
                }

                throw new LogicException('SUBSCRIPTION_PAYMENT_VERIFICATION_CONFLICT: Verified allocations differ from the original intent.');
            }
            if ($payment->status !== SubscriptionPayment::STATUS_PENDING) throw new LogicException('SUBSCRIPTION_PAYMENT_NOT_PENDING: Only pending payments can be verified.');
            if (! $payment->proof()->exists()) throw new LogicException('SUBSCRIPTION_PAYMENT_PROOF_REQUIRED: Manual payment verification requires immutable payment proof evidence.');
            if ($normalized->sum('amount_minor') !== (int) $payment->amount_minor) throw new LogicException('SUBSCRIPTION_PAYMENT_ALLOCATION_TOTAL_MISMATCH: Allocations must equal payment amount.');
            $ids = $normalized->pluck('invoice_id')->sort()->values();
            $invoices = SubscriptionInvoice::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($invoices->count() !== $ids->count()) throw new LogicException('SUBSCRIPTION_PAYMENT_INVOICE_INVALID: One or more invoices do not exist.');

            $verifiedAt = \Carbon\CarbonImmutable::now();

            // Check for late invoices under v2 full-month billing policy
            $v2LateRequests = [];
            foreach ($invoices as $inv) {
                if ($inv->subscription_id) {
                    $sub = BusinessSubscription::query()->find($inv->subscription_id);
                    if ($sub) {
                        try {
                            $policyVersion = $this->invoices->resolvePolicyVersion($sub);
                        } catch (LogicException) {
                            $policyVersion = null;
                        }
                        if ($policyVersion === BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR) {
                            $periodStart = \Carbon\CarbonImmutable::instance($inv->period_start);
                            if ($verifiedAt->greaterThan($periodStart)) {
                                $v2LateRequests[] = ['invoice' => $inv, 'subscription' => $sub, 'policyVersion' => $policyVersion];
                            }
                        }
                    }
                }
            }

            if (! empty($v2LateRequests)) {
                if (count($v2LateRequests) > 1 || $normalized->count() > 1) {
                    throw new LogicException('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE: Cannot reanchor across multiple invoices simultaneously.');
                }

                $targetInvoice = $v2LateRequests[0]['invoice'];
                $subscription = $v2LateRequests[0]['subscription'];
                $targetAllocation = (int) $normalized->firstWhere('invoice_id', $targetInvoice->id)['amount_minor'];

                $this->assertSafeForLateReanchor($targetInvoice, $subscription, $payment, $targetAllocation, $verifiedAt);

                $subscription = BusinessSubscription::query()->lockForUpdate()->findOrFail($targetInvoice->subscription_id);
                $business = $subscription->business()->firstOrFail();
                $timezone = $business->timezone ?: 'UTC';

                $newPeriodStart = $verifiedAt;
                $newAnchorDay = $newPeriodStart->setTimezone($timezone)->day;
                $newPeriodEnd = $this->anchor->nextBoundary($newPeriodStart, $newAnchorDay, $timezone);

                $policyVersion = $v2LateRequests[0]['policyVersion'];
                $replacement = $this->invoices->supersedeForLateReanchor(
                    $targetInvoice,
                    $newPeriodStart,
                    $newPeriodEnd,
                    $actorId,
                    $verifiedAt,
                    $policyVersion
                );

                $normalized = collect([['invoice_id' => $replacement->id, 'amount_minor' => $targetAllocation]]);
                $invoices = collect([$replacement->id => $replacement]);
                $ids = collect([$replacement->id]);
            }

            foreach ($ids as $id) {
                $invoice = $invoices[$id]; $allocation = (int) $normalized->firstWhere('invoice_id', $id)['amount_minor'];
                if ($invoice->business_id !== $payment->business_id) throw new LogicException('SUBSCRIPTION_PAYMENT_CROSS_TENANT_REFERENCE: Invoice belongs to another business.');
                if ($invoice->invoice_status !== 'finalized') throw new LogicException('SUBSCRIPTION_PAYMENT_REQUIRES_FINALIZED: Only finalized invoices may be allocated.');
                if (strtoupper($invoice->currency) !== $payment->currency) throw new LogicException('SUBSCRIPTION_PAYMENT_CURRENCY_MISMATCH: Invoice and payment currencies must match.');
                $this->recalculate($invoice); if ($allocation > (int) $invoice->fresh()->outstanding_minor) throw new LogicException('SUBSCRIPTION_PAYMENT_OVERALLOCATION: Allocation exceeds invoice outstanding balance.');
            }
            foreach ($normalized as $allocation) SubscriptionPaymentAllocation::create(['subscription_payment_id'=>$payment->id,'subscription_invoice_id'=>$allocation['invoice_id'],'business_id'=>$payment->business_id,'amount_minor'=>$allocation['amount_minor']]);
            $payment->update(['status'=>SubscriptionPayment::STATUS_VERIFIED,'verified_at'=>$verifiedAt,'verified_by_type'=>'user','verified_by_id'=>$actorId]);
            foreach ($invoices as $invoice) $this->recalculate($invoice);
            $this->audit->record($payment->business_id, null, 'subscription_payment_verified', $actorId, ['status'=>SubscriptionPayment::STATUS_PENDING], ['payment_id'=>$payment->id,'status'=>SubscriptionPayment::STATUS_VERIFIED,'allocations'=>$normalized->all()]);
            $freshPayment = $payment->fresh('allocations');
            event(new \App\Domain\Billing\Events\MonthlyPaymentVerifiedEvent($freshPayment, $verifiedAt, $actorId));
            return $freshPayment;
        }, 3);
    }

    private function assertSafeForLateReanchor(
        SubscriptionInvoice $invoice,
        BusinessSubscription $subscription,
        SubscriptionPayment $payment,
        int $allocationAmount,
        \Carbon\CarbonImmutable $verifiedAt
    ): void {
        if ($invoice->invoice_status !== 'finalized') {
            throw new LogicException('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE: Target invoice is not finalized.');
        }

        if ((int) $invoice->settled_minor !== 0 || (int) $invoice->outstanding_minor !== (int) $invoice->final_payable_minor) {
            throw new LogicException('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE: Invoice has existing allocations or partial settlement.');
        }

        if ($allocationAmount !== (int) $invoice->final_payable_minor) {
            throw new LogicException('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE: Allocation amount does not cover the full invoice payable amount.');
        }

        if (in_array($subscription->status, ['cancelled', 'expired'], true)) {
            throw new LogicException('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE: Subscription is cancelled or expired.');
        }

        $periodStart = \Carbon\CarbonImmutable::instance($invoice->period_start);
        $hasLaterInvoice = SubscriptionInvoice::query()
            ->where('subscription_id', $subscription->id)
            ->where('period_start', '>', $periodStart)
            ->exists();
        if ($hasLaterInvoice) {
            throw new LogicException('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE: Later invoice already exists for this subscription.');
        }

        $hasOtherPending = SubscriptionPayment::query()
            ->where('business_id', $payment->business_id)
            ->where('id', '!=', $payment->id)
            ->where('status', SubscriptionPayment::STATUS_PENDING)
            ->exists();
        if ($hasOtherPending) {
            throw new LogicException('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE: Other pending payments create an ambiguous allocation.');
        }

        $contract = $this->contracts->resolveForBusinessAt($payment->business_id, $verifiedAt);
        if ($contract?->billing_model !== \App\Models\BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            throw new LogicException('SUBSCRIPTION_PAYMENT_LATE_REANCHOR_UNSAFE: Active billing contract is not monthly subscription.');
        }
    }

    public function reject(string $paymentId, string $reason, string $actorId): SubscriptionPayment { return $this->decide($paymentId, $reason, $actorId, false); }
    public function reverse(string $paymentId, string $reason, string $actorId): SubscriptionPayment { return $this->decide($paymentId, $reason, $actorId, true); }

    private function decide(string $paymentId, string $reason, string $actorId, bool $reverse): SubscriptionPayment
    {
        $reason = trim($reason); if ($reason === '') throw new InvalidArgumentException('SUBSCRIPTION_PAYMENT_REASON_REQUIRED: A reason is required.');
        return DB::transaction(function () use ($paymentId, $reason, $actorId, $reverse): SubscriptionPayment {
            $businessId = SubscriptionPayment::query()->whereKey($paymentId)->value('business_id');
            Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($paymentId);
            if ($reverse && $payment->status === SubscriptionPayment::STATUS_REVERSED) return $payment->fresh('allocations');
            if ($reverse ? $payment->status !== SubscriptionPayment::STATUS_VERIFIED : $payment->status !== SubscriptionPayment::STATUS_PENDING) throw new LogicException($reverse ? 'SUBSCRIPTION_PAYMENT_NOT_VERIFIED: Only verified payments can be reversed.' : 'SUBSCRIPTION_PAYMENT_NOT_PENDING: Only pending payments can be rejected.');
            if (! $reverse && $payment->allocations()->exists()) throw new LogicException('SUBSCRIPTION_PAYMENT_HAS_ALLOCATIONS: Allocated payments cannot be rejected.');
            // Lock allocations and invoices after the business/payment rows.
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
            if ($reverse) foreach ($invoices as $invoice) app(\App\Domain\Billing\BillingModelSwitchService::class)->cancelUnfundedScheduledSwitch($invoice, $actorId, $reason);
            $this->audit->record($payment->business_id, null, $reverse ? 'subscription_payment_reversed' : 'subscription_payment_rejected', $actorId, ['status'=>$reverse ? SubscriptionPayment::STATUS_VERIFIED : SubscriptionPayment::STATUS_PENDING], ['payment_id'=>$payment->id,'status'=>$payment->status,'reason'=>$reason]);
            $freshPayment = $payment->fresh('allocations');
            if ($reverse) {
                event(new \App\Domain\Billing\Events\MonthlyPaymentReversedEvent($freshPayment, $reason, now(), $actorId));
            } else {
                event(new \App\Domain\Billing\Events\MonthlyPaymentRejectedEvent($freshPayment, $reason, now(), $actorId));
            }
            return $freshPayment;
        }, 3);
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
