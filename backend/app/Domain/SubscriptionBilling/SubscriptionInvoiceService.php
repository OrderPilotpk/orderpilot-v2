<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use LogicException;

final class SubscriptionInvoiceService
{
    public function __construct(private readonly CommercialReceivingAccountService $receivingAccounts, private readonly SubscriptionAuditService $audit) {}

    public function issueInitial(BusinessSubscription $subscription, CarbonInterface $issuedAt, ?string $actorId = null): SubscriptionInvoice
    {
        return $this->issue($subscription, CarbonImmutable::instance($subscription->current_period_start), CarbonImmutable::instance($subscription->current_period_end), CarbonImmutable::instance($issuedAt), CarbonImmutable::instance($subscription->trial_ends_at), $actorId);
    }

    public function issueRenewal(BusinessSubscription $subscription, CarbonInterface $issuedAt, CarbonInterface $periodEnd, ?string $actorId = null): SubscriptionInvoice
    {
        $issuedAt = CarbonImmutable::instance($issuedAt);
        $dueAt = CarbonImmutable::instance($subscription->current_period_end);
        if ($issuedAt->lessThan($dueAt->subDays(5))) { throw new LogicException('SUBSCRIPTION_INVOICE_TOO_EARLY: Renewal invoices may be issued only in the five-day advance window.'); }
        return $this->issue($subscription, $dueAt, CarbonImmutable::instance($periodEnd), $issuedAt, $dueAt, $actorId);
    }

    private function issue(BusinessSubscription $subscription, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, CarbonImmutable $issuedAt, CarbonImmutable $dueAt, ?string $actorId): SubscriptionInvoice
    {
        try {
            return DB::transaction(function () use ($subscription, $periodStart, $periodEnd, $issuedAt, $dueAt, $actorId): SubscriptionInvoice {
            $sub = BusinessSubscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $existing = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->where('period_start', $periodStart)->where('period_end', $periodEnd)->first();
            if ($existing) { return $existing; }
            $version = $sub->planVersion()->firstOrFail();
            $amount = $version->price_minor;
            $invoice = SubscriptionInvoice::create(['business_id'=>$sub->business_id,'subscription_id'=>$sub->id,'invoice_number'=>'SUB-'.Str::upper(Str::random(20)),'plan_version_id'=>$version->id,'period_start'=>$periodStart,'period_end'=>$periodEnd,'amount_minor'=>$amount,'adjustments_minor'=>0,'final_payable_minor'=>$amount,'settled_minor'=>0,'outstanding_minor'=>$amount,'currency'=>$version->currency,'invoice_status'=>'finalized','collection_status'=>'unpaid','issued_at'=>$issuedAt,'due_at'=>$dueAt,'finalized_at'=>$issuedAt,'plan_snapshot'=>['plan_id'=>$version->plan_id,'version'=>$version->version,'price_minor'=>$version->price_minor,'currency'=>$version->currency,'staff_limit'=>$version->staff_limit,'features'=>$version->features_snapshot],'receiving_accounts_snapshot'=>$this->receivingAccounts->getActiveSnapshot()]);
            $this->audit->record($sub->business_id, $sub->id, 'subscription_invoice_issued', $actorId, null, ['invoice_id'=>$invoice->id,'period_start'=>$periodStart->toIso8601String(),'period_end'=>$periodEnd->toIso8601String(),'amount_minor'=>$amount]);
            return $invoice;
            });
        } catch (QueryException $exception) {
            // The period unique key is the final concurrency boundary. A competing issuer is an idempotent retry.
            $existing = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('period_start', $periodStart)->where('period_end', $periodEnd)->first();
            if ($existing !== null) { return $existing; }
            throw $exception;
        }
    }
}
