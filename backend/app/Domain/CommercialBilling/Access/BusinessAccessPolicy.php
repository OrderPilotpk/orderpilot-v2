<?php

namespace App\Domain\CommercialBilling\Access;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Payg\PaygChannelPolicy;
use App\Domain\CommercialBilling\Payg\PaygChannels;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use Throwable;

/**
 * One place that answers "what may this restaurant do right now?" for the trial / prepaid / weekly combinations.
 *
 * - A weekly-billed (legacy) restaurant keeps today's rule: an expired trial without a paid plan is locked out.
 * - A prepaid PAYG restaurant is never locked out by an expired trial. Its dashboard, billing, wallet top-ups, orders and
 *   inbox stay open. A channel the SuperAdmin does not charge (PaygChannelPolicy: WhatsApp, web menu, dine-in) is never gated by
 *   the wallet; a charged channel takes NEW orders only while verified wallet funds cover an order.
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

    /** A monthly restaurant seen by a build without monthly enforcement: access stays open (rollback safety net, not a customer policy). */
    public const REASON_MONTHLY_COMPATIBILITY = 'MONTHLY_COMPATIBILITY';

    public const REASON_ACTIVE = 'ACTIVE';

    /** Monthly subscription states that change what the restaurant may do (spec §10.3). Login, billing and inbox stay open in both. */
    public const REASON_SUBSCRIPTION_GRACE = 'SUBSCRIPTION_GRACE';

    public const REASON_SUBSCRIPTION_INACTIVE = 'SUBSCRIPTION_INACTIVE';

    /** PAYG after the trial, but the restaurant's pricing cannot be read: topping up would not help, so it is not "top up". */
    public const REASON_PRICING_UNAVAILABLE = 'PRICING_UNAVAILABLE';

    /**
     * Kept for compatibility (Phase 2/3 callers and tests). Since Phase 6 the full core list is FeatureCatalog (TIER_CORE), resolved by
     * EntitlementResolver; these two remain core there.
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
        private readonly EntitlementResolver $entitlements,
        private readonly ?PaygChannelPolicy $channelPolicy = null,
    ) {}

    private function channels(): PaygChannelPolicy
    {
        return $this->channelPolicy ?? app(PaygChannelPolicy::class);
    }

    /** Approved and not suspended: the precondition for everything below. */
    public function isOperational(Business $business): bool
    {
        return (bool) $business->is_active && ($business->approval_status ?? 'approved') === 'approved';
    }

    public function isPrepaid(Business $business): bool
    {
        return $this->modes->isPrepaid((string) $business->id);
    }

    public function isMonthly(Business $business): bool
    {
        return $business->exists && $this->modes->isMonthly((string) $business->id);
    }

    /** The derived subscription state of a monthly restaurant, or null (not monthly, or no subscription: the Phase 1 compatibility behaviour). */
    public function subscriptionStatus(Business $business): ?\App\Domain\CommercialBilling\Subscriptions\SubscriptionStatus
    {
        return $this->isMonthly($business) ? app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader::class)->statusFor($business) : null;
    }

    /** Premium features whose stored history stays readable (never writable) after a monthly subscription ends (spec §10.3). */
    public const HISTORY_READ_FEATURES = ['analytics', 'knowledge_faqs'];

    /**
     * Whether an expired or cancelled monthly restaurant may still READ the stored data of a premium feature its last plan included
     * (analytics history, knowledge sources). Writes and every AI use of that data stay refused by the entitlement.
     */
    public function monthlyHistoryReadable(Business $business, string $feature): bool
    {
        $status = $this->subscriptionStatus($business);
        if ($status === null || ! $status->inactive() || ! in_array($feature, self::HISTORY_READ_FEATURES, true) || ! $this->isOperational($business)) {
            return false;
        }
        $features = \App\Models\SubscriptionPlanVersion::query()->whereKey($status->entitledVersionId)->value('features');

        return in_array($feature, (array) (is_string($features) ? json_decode($features, true) : $features), true);
    }

    /**
     * Spec §10.3: an expired or cancelled monthly subscription stops NEW orders on every channel, including manual dashboard orders.
     * Never true for PAYG, legacy weekly, a monthly restaurant without a subscription, or any order that was already accepted.
     */
    public function monthlyNewOrdersStopped(Business $business): bool
    {
        return $this->subscriptionStatus($business)?->inactive() === true;
    }

    /**
     * A monthly restaurant seen by a build that does not enforce plans (the Phase 1 rollback floor): access stays open after the trial
     * so that no customer is locked out by a rollback. It is a technical safety net, never a normal access policy: it needs an approved,
     * active restaurant (suspension and security restrictions always win) and it grants nothing the entitlement layer denies.
     */
    public function monthlyCompatibilityOpen(Business $business): bool
    {
        return $this->isOperational($business) && $this->modes->isMonthly((string) $business->id);
    }

    /** Whether the owner's dashboard, billing, wallet, orders and inbox are open. */
    public function canUseDashboard(Business $business): bool
    {
        if (! $this->isOperational($business)) {
            return false;
        }

        return ! $business->isTrialExpired() || $this->isPrepaid($business) || $this->monthlyCompatibilityOpen($business);
    }

    /** Whether the public web menu and table QR ordering are open (still subject to every other storefront rule). */
    public function canUseStorefront(Business $business): bool
    {
        if (! $business->isTrialExpired()) {
            return true;
        }

        return $this->isOperational($business) && ($this->isPrepaid($business) || $this->monthlyCompatibilityOpen($business));
    }

    /**
     * Whether an expired-trial prepaid restaurant may take new paid AI orders: only with verified AVAILABLE funds (balance
     * minus open holds; a pending top-up is not funds) that reach the admission floor (admissionFloorMinor). False for every
     * other kind of restaurant, so it only ever relaxes the expired-trial pause for prepaid restaurants.
     */
    public function expiredPrepaidMayTakeAiOrders(Business $business): bool
    {
        // A WhatsApp channel the SuperAdmin does not charge never needs wallet funds.
        return $this->isOperational($business) && $this->isPrepaid($business)
            && (! $this->isChannelCharged($business, PaygChannels::WHATSAPP) || $this->hasFundsForAnOrder($business));
    }

    /** Whether a channel is charged commission for this restaurant (PaygChannelPolicy), by the pricing a new order would pin now. */
    public function isChannelCharged(Business $business, string $channel): bool
    {
        return $this->channels()->isCharged($business, $channel);
    }

    /**
     * Where one channel stands for this restaurant: is it charged, and does it take new orders right now? `open` is false ONLY
     * for a charged channel of a prepaid restaurant whose trial ended and whose verified available funds cannot cover an order.
     * A free channel, a weekly restaurant and a restaurant still in its free trial are always open. No amounts are exposed.
     *
     * @return array{key: string, label: string, charged: bool, open: bool, reason?: string}
     */
    public function channelStatus(Business $business, string $channel): array
    {
        $charged = $this->isChannelCharged($business, $channel);
        $status = ['key' => $channel, 'label' => PaygChannels::label($channel), 'charged' => $charged, 'open' => true];
        if (! $charged || ! $this->isPrepaid($business) || ! $business->isTrialExpired() || $this->hasFundsForAnOrder($business)) {
            return $status;
        }

        return array_merge($status, ['open' => false, 'reason' => $this->admissionFloorMinor($business) === null ? self::REASON_PRICING_UNAVAILABLE : self::REASON_PREPAID_NEEDS_TOPUP]);
    }

    /** @return list<array{key: string, label: string, charged: bool, open: bool, reason?: string}> */
    public function channelStatuses(Business $business): array
    {
        return array_map(fn (string $channel) => $this->channelStatus($business, $channel), PaygChannels::keys());
    }

    /** Whether a public web / dine-in channel takes new orders now: the commercial access policy AND the funds rule of a charged channel. */
    public function publicChannelOpen(Business $business, string $channel, bool $policyOpen): bool
    {
        if (! $policyOpen || ! $business->isTrialExpired()) {
            return $policyOpen; // nothing to read: a restaurant still in its free trial is never paused by the wallet
        }

        return $this->channelStatus($business, $channel)['open'];
    }

    /**
     * Why a feature route is refused right now, or null when it is available. The canonical entitlement decides
     * (EntitlementResolver, Phase 6): an allowed state (core / trial / paid add-on) passes; not purchased, administratively
     * denied or unavailable is FEATURE_NOT_ENTITLED. A restaurant that is not approved and active is PREMIUM_ACCESS_RESTRICTED.
     * The wallet is not an entitlement input: it only gates new paid WhatsApp AI orders (admission floor below).
     */
    public function premiumFeatureDenial(Business $business, string $feature): ?string
    {
        if (! $this->isOperational($business)) {
            return self::DENIED_RESTRICTED;
        }

        return $this->entitlements->allows($business, $feature) ? null : self::DENIED_NOT_ENTITLED;
    }

    /**
     * Why a paid feature is closed, as one of four distinct causes (null when it is open): `subscription_inactive` (the paid period
     * ended), `not_in_plan` (the plan never included it), `admin_restricted` (the account is restricted or OrderPilot switched it off)
     * or `unavailable` (not built). The dashboard words each differently; the HTTP code stays the stable one.
     */
    public function denialCause(Business $business, string $feature): ?string
    {
        if (! $this->isOperational($business)) {
            return 'admin_restricted';
        }
        $e = $this->entitlements->resolve($business, $feature);
        if ($e->allowed()) {
            return null;
        }

        return match ($e->reasonCode) {
            EntitlementResolver::REASON_SUBSCRIPTION_INACTIVE => 'subscription_inactive',
            EntitlementResolver::REASON_ADMIN_DISABLED, EntitlementResolver::REASON_NOT_OPERATIONAL => 'admin_restricted',
            EntitlementResolver::REASON_NOT_IMPLEMENTED, EntitlementResolver::REASON_UNKNOWN => 'unavailable',
            default => 'not_in_plan',
        };
    }

    /**
     * The public restaurant page is closed for guests when the plan does not include it or OrderPilot switched it off. A lapsed
     * subscription does NOT close it: the menu stays readable and new orders are paused by their own rules.
     */
    public function publicStorefrontClosed(Business $business): bool
    {
        $cause = $this->denialCause($business, 'public_storefront');

        return $cause !== null && $cause !== 'subscription_inactive';
    }

    /** Whether this feature is a core feature of this restaurant: it is approved and active, prepaid, and the feature is on the core list. */
    public function isPrepaidCoreFeature(Business $business, string $feature): bool
    {
        return in_array($feature, self::PREPAID_CORE_FEATURES, true) && $this->isOperational($business) && $this->isPrepaid($business);
    }

    /** The feature flag the dashboard shows: exactly the canonical entitlement the API enforces. */
    public function featureEnabled(Business $business, string $feature): bool
    {
        return $this->entitlements->allows($business, $feature);
    }

    /** An expired-trial prepaid restaurant without enough verified available funds: paid features are paused (operations are not). */
    public function premiumPaused(Business $business): bool
    {
        return $this->isPrepaid($business) && $business->isTrialExpired() && ! $this->hasFundsForAnOrder($business);
    }

    /**
     * Whether verified AVAILABLE funds reach the admission floor of the pricing in force. This is the early gate for the bot
     * only. The exact commission of each order is held atomically when that order is created
     * (WalletOrderLifecycle::reserveForOrder, under the wallet row lock), and an order the wallet cannot cover is refused on
     * its own. The dashboard, billing and every other order stay open.
     */
    public function hasFundsForAnOrder(Business $business): bool
    {
        $floor = $this->admissionFloorMinor($business);

        return $floor !== null && $this->wallet->summary((string) $business->id)['available_minor'] >= $floor;
    }

    /**
     * The least available funds a NEW paid order could need under the pricing in force (billing contract C-6). This is the
     * bot's early gate only, so it is the SMALLEST positive fee any order can cost, never the largest: a capped price's cap
     * is the most an order can cost and says nothing about a cheaper order (a restaurant with PKR 30 can still take an order
     * whose exact commission is PKR 10). The exact fee of each order is then held atomically when the order is created, and
     * an order the wallet cannot cover is refused alone.
     *  - a price that can charge something: its minimum fee, or 1 paisa (capped and uncapped alike; caps are unchanged and
     *    still bound every fee);
     *  - a price that cannot charge anything (0% with no minimum, or a cap of 0): 0;
     *  - no price, or the pricing cannot be read: null. Nothing can be priced, so no paid order is admitted. There is no
     *    synthetic "infinite" exposure.
     * During the free trial every order costs 0, so the floor is that of the first paid order once the trial ends.
     */
    public function admissionFloorMinor(Business $business): ?int
    {
        $at = $business->trial_ends_at !== null && now()->lessThan($business->trial_ends_at) ? $business->trial_ends_at : now();
        try {
            $version = $this->payg->previewFor($business, $at);
        } catch (Throwable) {
            return null;
        }
        if ($version === null) {
            return null;
        }
        if ($this->channels()->chargedChannels($version) === []) {
            return 0; // no channel is charged: no order needs funds
        }
        $minimum = max(0, (int) ($version->minimum_fee_minor ?? 0));
        $cap = $version->maximum_fee_minor === null ? null : (int) $version->maximum_fee_minor;
        if (($cap !== null && $cap <= 0) || ((int) $version->rate_basis_points === 0 && $minimum === 0)) {
            return 0;
        }

        return max(1, $cap === null ? $minimum : min($minimum, $cap));
    }

    /**
     * A small, tenant-safe summary for the frontend. No amounts, no payment details.
     *
     * @return array{billing_mode: string, trial_state: string, wallet_state: string, new_ai_orders_permitted: bool, paid_features_restricted: bool, reason_code: string}
     */
    public function status(Business $business): array
    {
        $prepaid = $this->isPrepaid($business);
        $monthly = ! $prepaid && $this->modes->isMonthly((string) $business->id);
        $operational = $this->isOperational($business);
        $expired = $business->isTrialExpired();
        $trialState = $business->trial_ends_at === null ? 'none' : ($expired ? 'expired' : 'active');
        $priced = ! $prepaid || $this->admissionFloorMinor($business) !== null;
        $funded = $prepaid && $this->hasFundsForAnOrder($business);
        $walletState = ! $prepaid ? 'not_applicable' : ($funded ? 'sufficient' : 'insufficient');

        $reason = match (true) {
            ($business->approval_status ?? 'approved') === 'pending' => self::REASON_PENDING,
            ($business->approval_status ?? 'approved') === 'rejected' => self::REASON_REJECTED,
            ! $business->is_active => self::REASON_SUSPENDED,
            $monthly && $expired => self::REASON_MONTHLY_COMPATIBILITY,
            $prepaid && $expired && ! $priced => self::REASON_PRICING_UNAVAILABLE,
            $prepaid && $expired => $funded ? self::REASON_PREPAID_FUNDED : self::REASON_PREPAID_NEEDS_TOPUP,
            $expired => self::REASON_LEGACY_TRIAL_EXPIRED,
            $trialState === 'active' => self::REASON_TRIAL_ACTIVE,
            default => self::REASON_ACTIVE,
        };
        $dashboard = $this->canUseDashboard($business);
        $subscription = $monthly ? $this->subscriptionStatus($business) : null;
        if ($subscription !== null && $operational && $reason !== self::REASON_PENDING) {
            $reason = match (true) {
                $subscription->state === \App\Domain\CommercialBilling\Subscriptions\SubscriptionState::GRACE => self::REASON_SUBSCRIPTION_GRACE,
                $subscription->inactive() => self::REASON_SUBSCRIPTION_INACTIVE,
                default => $reason,
            };
        }

        return [
            'billing_mode' => $prepaid ? 'prepaid' : ($monthly ? 'monthly' : 'weekly'),
            'trial_state' => $trialState,
            'wallet_state' => $walletState,
            'new_ai_orders_permitted' => $dashboard && $business->isAiEnabled(),
            'paid_features_restricted' => ! $operational || ! $dashboard || ($prepaid && $expired && ! $funded) || ($subscription?->inactive() === true),
            'reason_code' => $reason,
        ];
    }
}
