<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;

/** Authoritative access decision for the isolated Monthly billing domain. */
final class BusinessServiceAccessPolicy
{
    public const CAPABILITY_NEW_MANAGED_ORDER = 'new_managed_order';

    public const CAPABILITY_AI_AUTOMATION = 'ai_automation';

    public function __construct(private readonly BillingContractResolver $contracts, private readonly SubscriptionLifecycleService $lifecycle) {}

    /** @return array{allowed:bool,reason_code:?string,safe_message:?string} */
    public function decide(Business $business, string $capability, ?\Carbon\CarbonInterface $at = null): array
    {
        $at = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $contract = $this->contracts->resolveForBusinessAt($business->id, $at);

        if (! in_array($capability, [self::CAPABILITY_NEW_MANAGED_ORDER, self::CAPABILITY_AI_AUTOMATION], true)) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        if (! $business->is_active) {
            return [
                'allowed' => false,
                'reason_code' => 'BUSINESS_SUSPENDED',
                'safe_message' => MonthlySubscriptionAccessDeniedException::SAFE_MESSAGE,
            ];
        }

        $metadata = $business->metadata ?? [];
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true) ?? [];
        }
        $isFinancialHold = ($metadata['operational_hold'] ?? null) === 'financial'
            || ($metadata['suspension_type'] ?? null) === 'financial'
            || ($metadata['financial_hold'] ?? false) === true;

        if ($isFinancialHold) {
            return [
                'allowed' => false,
                'reason_code' => $contract?->billing_model === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION
                    ? 'MONTHLY_PAYMENT_REQUIRED'
                    : 'FINANCIAL_HOLD',
                'safe_message' => MonthlySubscriptionAccessDeniedException::SAFE_MESSAGE,
            ];
        }

        // Contractless and PPO businesses retain their established behavior. They are
        // never inferred to be Monthly from legacy trial/subscription columns.
        if ($contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        $subscription = BusinessSubscription::query()
            ->where('business_id', $business->id)
            ->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)
            ->orderByDesc('created_at')
            ->first();

        if ($subscription && $this->hasCurrentMonthlyAccess($subscription, $at)) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        return [
            'allowed' => false,
            'reason_code' => self::reasonFor($subscription?->status),
            'safe_message' => MonthlySubscriptionAccessDeniedException::SAFE_MESSAGE,
        ];
    }

    public function assertAllowed(Business $business, string $capability, ?\Carbon\CarbonInterface $at = null): void
    {
        $decision = $this->decide($business, $capability, $at);
        if (! $decision['allowed']) {
            throw new MonthlySubscriptionAccessDeniedException($decision['reason_code'].': '.$decision['safe_message']);
        }
    }

    public function usesMonthlyLifecycle(Business $business, ?\Carbon\CarbonInterface $at = null): bool
    {
        $at = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        return $this->contracts->resolveForBusinessAt($business->id, $at)?->billing_model
            === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION;
    }

    private static function reasonFor(?string $status): string
    {
        return in_array($status, ['suspended', 'grace_period', 'active', 'trialing'], true)
            ? 'MONTHLY_PAYMENT_REQUIRED'
            : 'MONTHLY_SUBSCRIPTION_REQUIRED';
    }

    private function hasCurrentMonthlyAccess(BusinessSubscription $subscription, CarbonImmutable $at): bool
    {
        // Scheduled cancellation at period boundary blocks access at/after boundary
        if ($subscription->cancel_at_period_end
            && $subscription->current_period_end !== null
            && $at->greaterThanOrEqualTo($subscription->current_period_end)) {
            return false;
        }

        // Terminal states never permit operational access
        if (in_array($subscription->status, ['cancelled', 'expired'], true)) {
            return false;
        }

        // Valid trial access is allowed before trial expiry.
        // At the exact expiry instant, trial-based access ends.
        // Missing or invalid trial-end dates must not grant unlimited trial access.
        if ($subscription->trial_started_at !== null
            && $subscription->trial_ends_at !== null
            && $at->greaterThanOrEqualTo($subscription->trial_started_at)
            && $at->lessThan($subscription->trial_ends_at)) {
            return $subscription->status === 'trialing';
        }

        // Missing trial-end cannot grant access
        if ($subscription->trial_ends_at === null) {
            return false;
        }

        // Paid-period access:
        // Grace status does not authorize unpaid new managed orders or AI automation.
        // Pending claims do not authorize operational access.
        // Operational paid access requires verified settlement of the applicable finalized invoice(s).
        return $this->isCoveredByVerifiedSettlement($subscription, $at);
    }

    private function isCoveredByVerifiedSettlement(BusinessSubscription $subscription, CarbonImmutable $at): bool
    {
        $paidStart = CarbonImmutable::instance($subscription->trial_ends_at);

        if ($at->lessThan($paidStart)) {
            return false;
        }

        $invoices = SubscriptionInvoice::query()
            ->where('business_id', $subscription->business_id)
            ->where('subscription_id', $subscription->id)
            ->where('invoice_status', 'finalized')
            ->where('currency', $subscription->currency)
            ->where('outstanding_minor', 0)
            ->where('period_start', '>=', $paidStart)
            ->orderBy('period_start')
            ->get(['period_start', 'period_end']);

        $cursor = $paidStart;
        foreach ($invoices as $invoice) {
            $periodStart = CarbonImmutable::instance($invoice->period_start);
            $periodEnd = CarbonImmutable::instance($invoice->period_end);

            if ($periodStart->notEqualTo($cursor) || $periodEnd->lessThanOrEqualTo($cursor)) {
                break;
            }

            $cursor = $periodEnd;

            if ($at->lessThan($cursor)) {
                return true;
            }
        }

        return false;
    }
}
