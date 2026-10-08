<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;

/** Authoritative access decision for the isolated Monthly billing domain. */
final class BusinessServiceAccessPolicy
{
    public const CAPABILITY_NEW_MANAGED_ORDER = 'new_managed_order';

    public const CAPABILITY_AI_AUTOMATION = 'ai_automation';

    public function __construct(private readonly BillingContractResolver $contracts) {}

    /** @return array{allowed:bool,reason_code:?string,safe_message:?string} */
    public function decide(Business $business, string $capability, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $contract = $this->contracts->resolveForBusinessAt($business->id, $at);

        // Contractless and PPO businesses retain their established behavior. They are
        // never inferred to be Monthly from legacy trial/subscription columns.
        if ($contract?->billing_model !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        if (! in_array($capability, [self::CAPABILITY_NEW_MANAGED_ORDER, self::CAPABILITY_AI_AUTOMATION], true)) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        $subscription = BusinessSubscription::query()
            ->where('business_id', $business->id)
            ->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)
            ->orderByDesc('created_at')
            ->first();

        if ($subscription && in_array($subscription->status, ['trialing', 'active', 'grace_period'], true)) {
            return ['allowed' => true, 'reason_code' => null, 'safe_message' => null];
        }

        return [
            'allowed' => false,
            'reason_code' => self::reasonFor($subscription?->status),
            'safe_message' => MonthlySubscriptionAccessDeniedException::SAFE_MESSAGE,
        ];
    }

    public function assertAllowed(Business $business, string $capability, ?CarbonImmutable $at = null): void
    {
        $decision = $this->decide($business, $capability, $at);
        if (! $decision['allowed']) {
            throw new MonthlySubscriptionAccessDeniedException($decision['reason_code'].': '.$decision['safe_message']);
        }
    }

    public function usesMonthlyLifecycle(Business $business, ?CarbonImmutable $at = null): bool
    {
        return $this->contracts->resolveForBusinessAt($business->id, $at ?? CarbonImmutable::now())?->billing_model
            === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION;
    }

    private static function reasonFor(?string $status): string
    {
        return $status === 'suspended' ? 'MONTHLY_PAYMENT_REQUIRED' : 'MONTHLY_SUBSCRIPTION_REQUIRED';
    }
}
