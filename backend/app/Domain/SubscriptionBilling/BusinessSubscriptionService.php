<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class BusinessSubscriptionService
{
    public function __construct(private readonly BillingContractResolver $contracts, private readonly CalendarBillingAnchor $anchor, private readonly SubscriptionAuditService $audit, private readonly SubscriptionInvoiceService $invoices) {}

    public function startTrial(string $businessId, string $planVersionId, CarbonInterface $startedAt, ?string $actorId = null, int $trialDays = 3): BusinessSubscription
    {
        if ($trialDays !== 3) { throw new InvalidArgumentException('SUBSCRIPTION_TRIAL_LENGTH_INVALID: Phase 3 supports the canonical three-day trial only.'); }
        return DB::transaction(function () use ($businessId, $planVersionId, $startedAt, $actorId, $trialDays): BusinessSubscription {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $start = CarbonImmutable::instance($startedAt);
            $contract = $this->contracts->resolveForBusinessAt($businessId, $start);
            if ($contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) { throw new LogicException('SUBSCRIPTION_MONTHLY_CONTRACT_REQUIRED: A monthly billing contract is required at trial start.'); }
            if (BusinessSubscription::query()->where('business_id', $businessId)->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)->exists()) { throw new LogicException('SUBSCRIPTION_CURRENT_EXISTS: Business already has a current monthly subscription.'); }
            $version = SubscriptionPlanVersion::query()->whereKey($planVersionId)->where('effective_from', '<=', $start)->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $start))->firstOrFail();
            $timezone = $business->timezone ?: 'UTC';
            $localStart = $start->setTimezone($timezone);
            $trialEnds = $localStart->addDays($trialDays)->utc();
            $periodEnd = $this->anchor->nextBoundary($trialEnds, $localStart->day, $timezone);
            $subscription = BusinessSubscription::create(['business_id'=>$businessId,'plan_id'=>$version->plan_id,'plan_version_id'=>$version->id,'status'=>'trialing','currency'=>$version->currency,'trial_started_at'=>$start,'trial_ends_at'=>$trialEnds,'current_period_start'=>$trialEnds,'current_period_end'=>$periodEnd,'billing_anchor_day'=>$localStart->day,'cancel_at_period_end'=>false,'created_by'=>$actorId,'current_guard'=>'current']);
            $this->audit->record($businessId, $subscription->id, 'subscription_created', $actorId, null, ['plan_version_id'=>$version->id,'currency'=>$version->currency]);
            $this->audit->record($businessId, $subscription->id, 'subscription_trial_started', $actorId, null, ['plan_version_id'=>$version->id,'trial_ends_at'=>$trialEnds->toIso8601String()]);
            $this->invoices->issueInitial($subscription, $start, $actorId);
            return $subscription->fresh();
        });
    }
}
