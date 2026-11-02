<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

final class NoTrialSubscriptionInitializer
{
    public function __construct(
        private readonly BillingContractResolver $contracts,
        private readonly CalendarBillingAnchor $anchor,
        private readonly SubscriptionAuditService $audit,
        private readonly SubscriptionInvoiceService $invoices
    ) {}

    public function initialize(
        Business|string $business,
        SubscriptionPlanVersion|string $planVersion,
        CarbonInterface $effectiveAt,
        ?string $actorId = null,
        ?string $policyVersion = null
    ): BusinessSubscription {
        $businessId = $business instanceof Business ? $business->id : $business;
        $planVersionId = $planVersion instanceof SubscriptionPlanVersion ? $planVersion->id : $planVersion;
        $start = CarbonImmutable::instance($effectiveAt);

        return DB::transaction(function () use ($businessId, $planVersionId, $start, $actorId, $policyVersion): BusinessSubscription {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();

            $policy = $policyVersion ?: (string) config('subscription_billing.policy_version', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
            if (! in_array($policy, [BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR, BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR], true)) {
                throw new LogicException("SUBSCRIPTION_BILLING_POLICY_INVALID: Unknown billing policy [{$policy}].");
            }

            $version = SubscriptionPlanVersion::query()
                ->whereKey($planVersionId)
                ->where('effective_from', '<=', $start)
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $start))
                ->firstOrFail();

            $contract = $this->contracts->resolveForBusinessAt($businessId, $start);
            if ($contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                throw new LogicException('SUBSCRIPTION_MONTHLY_CONTRACT_REQUIRED: A monthly billing contract is required at initialization.');
            }

            $timezone = $business->timezone ?: 'UTC';
            $localStart = $start->setTimezone($timezone);
            $anchorDay = $localStart->day;
            $periodEnd = $this->anchor->nextBoundary($start, $anchorDay, $timezone, true);

            $this->assertMonthlyCoverage($businessId, $start, $periodEnd);

            $existingCurrent = BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)
                ->lockForUpdate()
                ->first();

            if ($existingCurrent !== null) {
                if (
                    $existingCurrent->status === BusinessSubscription::STATUS_AWAITING_PAYMENT
                    && $existingCurrent->plan_version_id === $version->id
                    && $existingCurrent->current_period_start?->equalTo($start)
                ) {
                    $this->invoices->issueInitial($existingCurrent, $start, $actorId, $policy);

                    return $existingCurrent->fresh();
                }

                throw new LogicException('SUBSCRIPTION_CURRENT_EXISTS: Business already has a current monthly subscription.');
            }

            try {
                $subscription = BusinessSubscription::create([
                    'business_id' => $businessId,
                    'plan_id' => $version->plan_id,
                    'plan_version_id' => $version->id,
                    'status' => BusinessSubscription::STATUS_AWAITING_PAYMENT,
                    'currency' => $version->currency,
                    'trial_started_at' => null,
                    'trial_ends_at' => null,
                    'current_period_start' => $start,
                    'current_period_end' => $periodEnd,
                    'billing_anchor_day' => $anchorDay,
                    'cancel_at_period_end' => false,
                    'created_by' => $actorId,
                    'current_guard' => 'current',
                ]);
            } catch (QueryException $e) {
                if ($this->isUniqueViolation($e)) {
                    $existing = BusinessSubscription::query()
                        ->where('business_id', $businessId)
                        ->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)
                        ->first();
                    if (
                        $existing !== null
                        && $existing->status === BusinessSubscription::STATUS_AWAITING_PAYMENT
                        && $existing->plan_version_id === $version->id
                        && $existing->current_period_start?->equalTo($start)
                    ) {
                        $this->invoices->issueInitial($existing, $start, $actorId, $policy);

                        return $existing->fresh();
                    }
                    throw new LogicException('SUBSCRIPTION_CURRENT_EXISTS: Business already has a current monthly subscription.');
                }
                throw $e;
            }

            $this->audit->record($businessId, $subscription->id, 'subscription_created', $actorId, null, [
                'plan_version_id' => $version->id,
                'currency' => $version->currency,
                'policy_version' => $policy,
            ]);

            $this->audit->record($businessId, $subscription->id, 'subscription_no_trial_initialized', $actorId, null, [
                'plan_version_id' => $version->id,
                'current_period_start' => $start->toIso8601String(),
                'current_period_end' => $periodEnd->toIso8601String(),
                'billing_anchor_day' => $anchorDay,
                'policy_version' => $policy,
            ]);

            $this->invoices->issueInitial($subscription, $start, $actorId, $policy);

            return $subscription->fresh();
        });
    }

    private function assertMonthlyCoverage(string $businessId, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $cursor = $start;
        while ($cursor->lessThan($end)) {
            $contract = $this->contracts->resolveForBusinessAt($businessId, $cursor);
            if ($contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                throw new LogicException('SUBSCRIPTION_INVOICE_MONTHLY_CONTRACT_REQUIRED: Invoice period must be covered by a monthly contract.');
            }
            if ($contract->effective_until === null || $contract->effective_until->greaterThanOrEqualTo($end)) {
                return;
            }
            $cursor = CarbonImmutable::instance($contract->effective_until);
        }
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
