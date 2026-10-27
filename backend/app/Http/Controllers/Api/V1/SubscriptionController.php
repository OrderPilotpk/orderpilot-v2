<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    /**
     * Display current active subscription, plan tier, features, and staff quota for the current business.
     */
    public function show(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        
        $activeSub = $business->activeSubscription()->with('plan')->first();
        $staffSeatService = app(\App\Domain\SubscriptionBilling\BusinessStaffSeatService::class);

        if ($activeSub) {
            $plan = $activeSub->plan;
            $activeSubPayload = [
                'id' => $activeSub->id,
                'status' => $activeSub->status,
                'billing_cycle' => $activeSub->billing_cycle,
                'amount' => $plan ? $plan->price_monthly : $activeSub->amount,
                'currency' => $activeSub->currency,
                'starts_at' => $activeSub->starts_at?->toISOString(),
                'current_period_ends_at' => $activeSub->current_period_ends_at?->toISOString(),
                'trial_ends_at' => $activeSub->trial_ends_at?->toISOString(),
                'payment_method' => $activeSub->payment_method,
                'plan' => $plan ? [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'slug' => $plan->slug,
                    'price_monthly' => $plan->price_monthly,
                    'max_staff_users' => $plan->max_staff_users,
                    'features' => $plan->features,
                    'description' => $plan->description,
                ] : null,
            ];
        } else {
            $monthlySub = $business->monthlySubscriptions()
                ->whereIn('status', \App\Models\BusinessSubscription::NON_TERMINAL_STATUSES)
                ->with('planVersion.plan')
                ->latest('created_at')
                ->first();

            if ($monthlySub) {
                $version = $monthlySub->planVersion;
                $plan = $version?->plan;
                $activeSubPayload = [
                    'id' => $monthlySub->id,
                    'status' => $monthlySub->status,
                    'billing_cycle' => 'monthly',
                    'amount' => $version ? (float) ($version->price_minor / 100) : 0,
                    'currency' => $monthlySub->currency,
                    'starts_at' => $monthlySub->trial_started_at?->toISOString() ?? $monthlySub->current_period_start?->toISOString(),
                    'current_period_ends_at' => $monthlySub->current_period_end?->toISOString(),
                    'trial_ends_at' => $monthlySub->trial_ends_at?->toISOString(),
                    'payment_method' => 'manual',
                    'plan' => $plan ? [
                        'id' => $plan->id,
                        'name' => $plan->name,
                        'slug' => $plan->slug,
                        'price_monthly' => $version ? (float) ($version->price_minor / 100) : (float) $plan->price_monthly,
                        'max_staff_users' => $version?->staff_limit ?? $plan->max_staff_users,
                        'features' => $version?->features_snapshot ?? $plan->features,
                        'description' => $plan->description,
                    ] : null,
                ];
            } else {
                $activeSubPayload = null;
            }
        }

        $staffUsersCount = $staffSeatService->getActiveStaffCount($business);
        $maxStaffUsers = $staffSeatService->getStaffLimit($business);

        return ApiResponse::success([
            'subscription' => $activeSubPayload,
            'usage' => [
                'staff_users' => [
                    'used' => $staffUsersCount,
                    'max' => $maxStaffUsers,
                    'available' => max(0, $maxStaffUsers - $staffUsersCount),
                ],
            ],
        ]);
    }

    /**
     * List all public active subscription plans for pricing selection.
     */
    public function plans(): JsonResponse
    {
        $plans = Plan::where('is_active', true)
            ->where('is_public', true)
            ->get();

        return ApiResponse::success(['plans' => $plans]);
    }
}
