<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Entitlements\Entitlement;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Plan;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * The restaurant's commercial arrangement, as it really is (Phase 6). Backward compatible: the `subscription` and `usage` keys
 * and their field names are kept (the dashboard reads `subscription.status`).
 *
 * - PAYG (prepaid): there is no plan subscription and no recurring fee. `billing_model: payg`, amount 0, the real trial end,
 *   `plan: null`, and the canonical feature entitlements. A zero-amount compatibility row (contract S-2) is never shown as a
 *   plan, a price or a paid period.
 * - Legacy weekly: the stored subscription row with its STORED amount (not the plan's list price).
 * - No subscription row: `status: none`, nothing invented (no default plan, price or 30-day period).
 */
class SubscriptionController extends Controller
{
    public function __construct(private readonly EntitlementResolver $entitlements) {}

    public function show(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $payg = $this->entitlements->isPaygCohort($business);
        $entitlements = array_map(fn (Entitlement $e) => $e->toArray(), $this->entitlements->forBusiness($business));

        if ($payg) {
            $trialActive = $business->isTrialActive();
            $subscription = [
                'id' => 'payg-'.$business->id,
                'status' => $trialActive ? 'trialing' : 'active',
                'billing_model' => 'payg',
                'billing_cycle' => 'payg',
                'amount' => 0,
                'currency' => $business->currency ?? 'PKR',
                'starts_at' => $business->trial_started_at?->toISOString(),
                'current_period_ends_at' => null,
                'trial_ends_at' => $business->trial_ends_at?->toISOString(),
                'payment_method' => 'wallet',
                'plan' => null,
                'note' => 'Pay as you go: no plan subscription and no recurring fee. A commission is charged per completed order after the free trial.',
            ];
        } else {
            $activeSub = $business->activeSubscription()->with('plan')->first();
            $plan = $activeSub?->plan;
            $subscription = $activeSub ? [
                'id' => $activeSub->id,
                'status' => $activeSub->status,
                'billing_model' => 'legacy_weekly',
                'billing_cycle' => $activeSub->billing_cycle,
                'amount' => (float) $activeSub->amount,
                'currency' => $activeSub->currency,
                'starts_at' => $activeSub->starts_at?->toISOString(),
                'current_period_ends_at' => $activeSub->current_period_ends_at?->toISOString(),
                'trial_ends_at' => $activeSub->trial_ends_at?->toISOString(),
                'payment_method' => $activeSub->payment_method,
                'plan' => $plan ? $this->planPayload($plan) : null,
            ] : [
                'id' => null,
                'status' => 'none',
                'billing_model' => 'legacy_weekly',
                'billing_cycle' => null,
                'amount' => 0,
                'currency' => $business->currency ?? 'PKR',
                'starts_at' => null,
                'current_period_ends_at' => null,
                'trial_ends_at' => $business->trial_ends_at?->toISOString(),
                'payment_method' => null,
                'plan' => null,
            ];
        }

        $staffUsersCount = $business->members()->where('is_active', true)->count();
        // Not enforced anywhere; shown only for a legacy plan that defines it.
        $maxStaffUsers = $subscription['plan']['max_staff_users'] ?? null;

        return ApiResponse::success([
            'subscription' => $subscription,
            'entitlements' => $entitlements,
            'usage' => [
                'staff_users' => [
                    'used' => $staffUsersCount,
                    'max' => $maxStaffUsers,
                    'available' => $maxStaffUsers === null ? null : max(0, $maxStaffUsers - $staffUsersCount),
                ],
            ],
        ]);
    }

    /** Legacy plans for legacy weekly restaurants. A PAYG restaurant has no plans to choose from. */
    public function plans(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if ($business instanceof Business && $this->entitlements->isPaygCohort($business)) {
            return ApiResponse::success(['plans' => [], 'billing_model' => 'payg']);
        }

        return ApiResponse::success([
            'plans' => Plan::where('is_active', true)->where('is_public', true)->get(),
            'billing_model' => 'legacy_weekly',
        ]);
    }

    /** @return array<string, mixed> */
    private function planPayload(Plan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'price_monthly' => $plan->price_monthly,
            'max_staff_users' => $plan->max_staff_users,
            'features' => $plan->features,
            'description' => $plan->description,
        ];
    }
}
