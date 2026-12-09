<?php

namespace App\Domain\CommercialBilling\Access;

use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Payg\PaygChannels;
use App\Models\Business;

/**
 * Phase 8: the ONE explanation of whether WhatsApp AI takes new orders and, if not, why — the effective state the bot obeys
 * (Business::isAiEnabled()), not the general account status. The reasons are checked in the order that makes them true
 * blockers, so a top-up is offered as the fix ONLY when insufficient verified funds are the sole thing in the way:
 *
 *   1. the AI entitlement is not allowed (account not operational, SuperAdmin switch-off, legacy plan) → its own reason;
 *   2. the owner switched AI off                                                                     → AI_REQUESTED_DISABLED;
 *   3. PAYG after the trial and the pricing cannot be read (topping up would not help)               → PRICING_UNAVAILABLE;
 *   4. PAYG after the trial and available funds below the admission floor                            → PREPAID_TOP_UP_REQUIRED;
 *   5. anything else that keeps a legacy restaurant's bot off (expired trial or subscription)        → ADMIN_OVERRIDE_DISABLED
 *      (the wording /workspace already used; legacy semantics unchanged).
 *
 * Read-only. The exact commission of each order is still held at creation; this only explains the bot's state.
 */
final class AiOrderStatusResolver
{
    public const REASON_REQUESTED_DISABLED = 'AI_REQUESTED_DISABLED';

    public function __construct(
        private readonly BusinessAccessPolicy $access,
        private readonly EntitlementResolver $entitlements,
    ) {}

    /** @return array{enabled: bool, reason_code: ?string, top_up_resolves: bool} */
    public function resolve(Business $business): array
    {
        if ($business->isAiEnabled()) {
            return ['enabled' => true, 'reason_code' => null, 'top_up_resolves' => false];
        }

        $payg = $this->access->isPrepaid($business);
        $entitlement = $this->entitlements->resolve($business, 'ai_bot');
        if (! $entitlement->allowed()) {
            $reason = $payg || $this->access->isMonthly($business)
                ? ($entitlement->reasonCode ?? 'FEATURE_NOT_ENTITLED')
                : (empty($business->plan) ? 'PLAN_NOT_CONFIGURED' : 'FEATURE_NOT_ENTITLED');

            return ['enabled' => false, 'reason_code' => $reason, 'top_up_resolves' => false];
        }
        if (! $business->aiRequestedActive()) {
            return ['enabled' => false, 'reason_code' => self::REASON_REQUESTED_DISABLED, 'top_up_resolves' => false];
        }
        if ($payg && $business->isTrialExpired() && $this->access->isChannelCharged($business, PaygChannels::WHATSAPP)) {
            if ($this->access->admissionFloorMinor($business) === null) {
                return ['enabled' => false, 'reason_code' => BusinessAccessPolicy::REASON_PRICING_UNAVAILABLE, 'top_up_resolves' => false];
            }
            if (! $this->access->hasFundsForAnOrder($business)) {
                return ['enabled' => false, 'reason_code' => BusinessAccessPolicy::REASON_PREPAID_NEEDS_TOPUP, 'top_up_resolves' => true];
            }
        }

        return ['enabled' => false, 'reason_code' => 'ADMIN_OVERRIDE_DISABLED', 'top_up_resolves' => false];
    }
}
