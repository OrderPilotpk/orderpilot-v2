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
use LogicException;

final class BusinessSubscriptionService
{
    public const TRIAL_DAYS = 14;
    public const POLICY_V1_PRORATED_SIGNUP_ANCHOR = 'v1_prorated_signup_anchor';
    public const POLICY_V2_FULL_MONTH_TRIAL_ANCHOR = 'v2_full_month_trial_anchor';

    public function __construct(
        private readonly BillingContractResolver $contracts,
        private readonly CalendarBillingAnchor $anchor,
        private readonly SubscriptionAuditService $audit,
        private readonly SubscriptionInvoiceService $invoices,
        private readonly NoTrialSubscriptionInitializer $noTrialInitializer
    ) {}

    public function startTrial(
        string $businessId,
        string $planVersionId,
        CarbonInterface $startedAt,
        ?string $actorId = null,
        ?string $policyVersion = null
    ): BusinessSubscription {
        return DB::transaction(function () use ($businessId, $planVersionId, $startedAt, $actorId, $policyVersion): BusinessSubscription {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $start = CarbonImmutable::instance($startedAt);
            $contract = $this->contracts->resolveForBusinessAt($businessId, $start);
            if ($contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                throw new LogicException('SUBSCRIPTION_MONTHLY_CONTRACT_REQUIRED: A monthly billing contract is required at trial start.');
            }
            if (BusinessSubscription::query()->where('business_id', $businessId)->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)->exists()) {
                throw new LogicException('SUBSCRIPTION_CURRENT_EXISTS: Business already has a current monthly subscription.');
            }
            $version = SubscriptionPlanVersion::query()->whereKey($planVersionId)->where('effective_from', '<=', $start)->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $start))->firstOrFail();
            $timezone = $business->timezone ?: 'UTC';
            $localStart = $start->setTimezone($timezone);
            $localTrialEnds = $localStart->addDays(self::TRIAL_DAYS);
            $trialEnds = $localTrialEnds->utc();

            $policy = $policyVersion ?: (string) config('subscription_billing.policy_version', self::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
            if (! in_array($policy, [self::POLICY_V1_PRORATED_SIGNUP_ANCHOR, self::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR], true)) {
                throw new LogicException("SUBSCRIPTION_BILLING_POLICY_INVALID: Unknown billing policy [{$policy}].");
            }

            if ($policy === self::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR) {
                $anchorDay = $localTrialEnds->day;
                $periodEnd = $this->anchor->nextBoundary($trialEnds, $anchorDay, $timezone, true);
            } else {
                $anchorDay = $localStart->day;
                $periodEnd = $this->anchor->nextBoundary($trialEnds, $anchorDay, $timezone, false);
            }

            $subscription = BusinessSubscription::create([
                'business_id' => $businessId,
                'plan_id' => $version->plan_id,
                'plan_version_id' => $version->id,
                'status' => 'trialing',
                'currency' => $version->currency,
                'trial_started_at' => $start,
                'trial_ends_at' => $trialEnds,
                'current_period_start' => $trialEnds,
                'current_period_end' => $periodEnd,
                'billing_anchor_day' => $anchorDay,
                'cancel_at_period_end' => false,
                'created_by' => $actorId,
                'current_guard' => 'current',
            ]);
            $this->audit->record($businessId, $subscription->id, 'subscription_created', $actorId, null, [
                'plan_version_id' => $version->id,
                'currency' => $version->currency,
                'policy_version' => $policy,
            ]);
            $this->audit->record($businessId, $subscription->id, 'subscription_trial_started', $actorId, null, [
                'plan_version_id' => $version->id,
                'trial_ends_at' => $trialEnds->toIso8601String(),
                'policy_version' => $policy,
            ]);
            $this->invoices->issueInitial($subscription, $start, $actorId, $policy);

            return $subscription->fresh();
        });
    }

    public function initializeNoTrial(
        Business|string $business,
        SubscriptionPlanVersion|string $planVersion,
        CarbonInterface $effectiveAt,
        ?string $actorId = null,
        ?string $policyVersion = null
    ): BusinessSubscription {
        return $this->noTrialInitializer->initialize($business, $planVersion, $effectiveAt, $actorId, $policyVersion);
    }
}
