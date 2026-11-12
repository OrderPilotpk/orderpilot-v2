<?php

namespace App\Domain\CommercialBilling\Access;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use Throwable;

/**
 * One place that answers "what may this restaurant do right now?" for the trial / prepaid / weekly combinations.
 *
 * - A weekly-billed (legacy) restaurant keeps today's rule: an expired trial without a paid plan is locked out.
 * - A prepaid PAYG restaurant is never locked out by an expired trial. Its dashboard, billing, wallet top-ups, orders and
 *   inbox stay open, and its QR/Web ordering stays on (that ordering is commission-free). Only NEW paid WhatsApp AI orders
 *   depend on verified wallet funds.
 *
 * It reads existing services only and writes nothing. The order hold in the wallet remains the final atomic authority on
 * funds; the funds check here is an early, advisory gate for the bot, never a replacement for the hold.
 */
class BusinessAccessPolicy
{
    public const REASON_PENDING = 'ACCOUNT_PENDING_APPROVAL';

    public const REASON_REJECTED = 'ACCOUNT_REJECTED';

    public const REASON_SUSPENDED = 'ACCOUNT_SUSPENDED';

    public const REASON_TRIAL_ACTIVE = 'TRIAL_ACTIVE';

    public const REASON_PREPAID_FUNDED = 'PREPAID_FUNDED';

    public const REASON_PREPAID_NEEDS_TOPUP = 'PREPAID_TOP_UP_REQUIRED';

    public const REASON_LEGACY_TRIAL_EXPIRED = 'TRIAL_EXPIRED';

    public const REASON_ACTIVE = 'ACTIVE';

    /**
     * Features that belong to every approved, active prepaid PAYG restaurant. Prepaid has one pay-as-you-go model, not plan tiers, so
     * these come with the account: they depend neither on a legacy subscription plan nor on the wallet. The wallet only limits new
     * paid WhatsApp AI orders. Only an explicit SuperAdmin disable (metadata feature_overrides) takes one away.
     */
    public const PREPAID_CORE_FEATURES = ['analytics', 'knowledge_faqs'];

    /** The plan (or a SuperAdmin override) does not include the feature. */
    public const DENIED_NOT_ENTITLED = 'FEATURE_NOT_ENTITLED';

    /** The plan includes the feature, but an expired prepaid account has too little available wallet funds. */
    public const DENIED_RESTRICTED = 'PREMIUM_ACCESS_RESTRICTED';

    public function __construct(
        private readonly BillingModeService $modes,
        private readonly WalletService $wallet,
        private readonly PaygPricingResolver $payg,
    ) {}

    /** Approved and not suspended: the precondition for everything below. */
    public function isOperational(Business $business): bool
    {
        return (bool) $business->is_active && ($business->approval_status ?? 'approved') === 'approved';
    }

    public function isPrepaid(Business $business): bool
    {
        return $this->modes->isPrepaid((string) $business->id);
    }

    /** Whether the owner's dashboard, billing, wallet, orders and inbox are open. */
    public function canUseDashboard(Business $business): bool
    {
        if (! $this->isOperational($business)) {
            return false;
        }

        return ! $business->isTrialExpired() || $this->isPrepaid($business);
    }

    /** Whether the public web menu and table QR ordering are open (still subject to every other storefront rule). */
    public function canUseStorefront(Business $business): bool
    {
        if (! $business->isTrialExpired()) {
            return true;
        }

        return $this->isOperational($business) && $this->isPrepaid($business);
    }

    /**
     * Whether an expired-trial prepaid restaurant may take new paid AI orders: only with verified AVAILABLE funds (balance
     * minus open holds; a pending top-up is not funds) that cover the largest commission one order can cost. False for every
     * other kind of restaurant, so it only ever relaxes the expired-trial pause for prepaid restaurants.
     */
    public function expiredPrepaidMayTakeAiOrders(Business $business): bool
    {
        return $this->isOperational($business) && $this->isPrepaid($business) && $this->hasFundsForAnOrder($business);
    }

    /**
     * Why a paid feature is refused right now, or null when it is available. The plan decides first: a restaurant whose plan lacks
     * the feature is never told that wallet funds would unlock it. Only an expired-trial prepaid restaurant is paused for funds;
     * an active trial and a weekly restaurant keep exactly the entitlements their plan or override gives them.
     */
    public function premiumFeatureDenial(Business $business, string $feature): ?string
    {
        if (! $this->isOperational($business)) {
            return self::DENIED_RESTRICTED;
        }
        // Core features of an approved prepaid restaurant: available whatever the old plan says and whatever the wallet holds,
        // unless a SuperAdmin switched that feature off for this restaurant on purpose.
        if ($this->isPrepaidCoreFeature($business, $feature)) {
            return $this->explicitlyDisabled($business, $feature) ? self::DENIED_NOT_ENTITLED : null;
        }
        if (! $business->hasFeature($feature)) {
            return self::DENIED_NOT_ENTITLED;
        }

        return $this->premiumPaused($business) ? self::DENIED_RESTRICTED : null;
    }

    /** Whether this feature is a core feature of this restaurant: it is approved and active, prepaid, and the feature is on the core list. */
    public function isPrepaidCoreFeature(Business $business, string $feature): bool
    {
        return in_array($feature, self::PREPAID_CORE_FEATURES, true) && $this->isOperational($business) && $this->isPrepaid($business);
    }

    /**
     * The feature flag the dashboard shows for this restaurant. It is the same decision the API enforces, apart from the (separate)
     * wallet pause of other paid features. A legacy plan that omits a core feature is not an intentional restriction.
     */
    public function featureEnabled(Business $business, string $feature): bool
    {
        if ($this->isPrepaidCoreFeature($business, $feature)) {
            return ! $this->explicitlyDisabled($business, $feature);
        }

        return $business->hasFeature($feature);
    }

    /** True only for a deliberate SuperAdmin switch-off stored in the feature overrides, never for something a plan lacks. */
    private function explicitlyDisabled(Business $business, string $feature): bool
    {
        $metadata = $business->metadata;
        $override = is_array($metadata) ? ($metadata['feature_overrides'][$feature] ?? null) : null;
        if (is_array($override)) {
            return ($override['enabled'] ?? null) === false;
        }

        return $override !== null && ! (bool) $override;
    }

    /** An expired-trial prepaid restaurant without enough verified available funds: paid features are paused (operations are not). */
    public function premiumPaused(Business $business): bool
    {
        return $this->isPrepaid($business) && $business->isTrialExpired() && ! $this->hasFundsForAnOrder($business);
    }

    /** Available verified funds against the largest commission exposure of one order under the pricing in force. */
    public function hasFundsForAnOrder(Business $business): bool
    {
        return $this->wallet->summary((string) $business->id)['available_minor'] >= $this->maximumExposureMinor($business);
    }

    /**
     * The largest fee one order can be charged: the cap of the pricing in force. A pricing with no cap has no known maximum
     * (a minimum fee is not a maximum), so it, missing pricing and any failure return PHP_INT_MAX and fail closed.
     */
    public function maximumExposureMinor(Business $business): int
    {
        // During the free trial every order costs 0, so "funded" means: covers the first paid order once the trial ends.
        // (The 0% trial version has no cap and would otherwise always report an unknown, i.e. infinite, exposure.)
        $at = $business->trial_ends_at !== null && now()->lessThan($business->trial_ends_at) ? $business->trial_ends_at : now();
        try {
            $version = $this->payg->previewFor($business, $at);
        } catch (Throwable) {
            return PHP_INT_MAX;
        }
        $cap = $version?->maximum_fee_minor;
        if ($cap === null || (int) $cap < 1) {
            return PHP_INT_MAX;
        }

        return (int) $cap;
    }

    /**
     * A small, tenant-safe summary for the frontend. No amounts, no payment details.
     *
     * @return array{billing_mode: string, trial_state: string, wallet_state: string, new_ai_orders_permitted: bool, paid_features_restricted: bool, reason_code: string}
     */
    public function status(Business $business): array
    {
        $prepaid = $this->isPrepaid($business);
        $operational = $this->isOperational($business);
        $expired = $business->isTrialExpired();
        $trialState = $business->trial_ends_at === null ? 'none' : ($expired ? 'expired' : 'active');
        $funded = $prepaid && $this->hasFundsForAnOrder($business);
        $walletState = ! $prepaid ? 'not_applicable' : ($funded ? 'sufficient' : 'insufficient');

        $reason = match (true) {
            ($business->approval_status ?? 'approved') === 'pending' => self::REASON_PENDING,
            ($business->approval_status ?? 'approved') === 'rejected' => self::REASON_REJECTED,
            ! $business->is_active => self::REASON_SUSPENDED,
            $prepaid && $expired => $funded ? self::REASON_PREPAID_FUNDED : self::REASON_PREPAID_NEEDS_TOPUP,
            $expired => self::REASON_LEGACY_TRIAL_EXPIRED,
            $trialState === 'active' => self::REASON_TRIAL_ACTIVE,
            default => self::REASON_ACTIVE,
        };
        $dashboard = $this->canUseDashboard($business);

        return [
            'billing_mode' => $prepaid ? 'prepaid' : 'weekly',
            'trial_state' => $trialState,
            'wallet_state' => $walletState,
            'new_ai_orders_permitted' => $dashboard && $business->isAiEnabled(),
            'paid_features_restricted' => ! $operational || ! $dashboard || ($prepaid && $expired && ! $funded),
            'reason_code' => $reason,
        ];
    }
}
