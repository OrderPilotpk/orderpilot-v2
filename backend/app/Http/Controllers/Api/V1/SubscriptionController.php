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

        // Fallback or default plan object if database subscription record is missing
        if (!$activeSub) {
            $planName = $business->metadata['plan'] ?? 'Pro';
            $plan = Plan::where('name', $planName)->first() ?? Plan::where('id', 'plan-pro')->first();
            
            $activeSubPayload = [
                'id' => 'sub-default-' . $business->id,
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'amount' => $plan ? $plan->price_monthly : 12999,
                'currency' => $plan ? $plan->currency : 'PKR',
                'starts_at' => $business->created_at?->toISOString(),
                'current_period_ends_at' => now()->addDays(30)->toISOString(),
                'trial_ends_at' => null,
                'payment_method' => 'manual',
                'plan' => $plan ? [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'slug' => $plan->slug,
                    'price_monthly' => $plan->price_monthly,
                    'max_staff_users' => $plan->max_staff_users,
                    'features' => $plan->features,
                    'description' => $plan->description,
                ] : [
                    'id' => 'plan-pro',
                    'name' => 'Pro',
                    'slug' => 'pro',
                    'price_monthly' => 12999,
                    'max_staff_users' => 5,
                    'features' => [
                        'baileys_gateway' => true,
                        'meta_cloud_api' => true,
                        'ai_bot' => true,
                        'catalog_sync' => true,
                        'order_placement' => true,
                        'analytics' => true,
                        'knowledge_faqs' => true,
                    ],
                    'description' => 'Full AI automated bot, Meta Coex, and analytics',
                ],
            ];
        } else {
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
        }

        $staffUsersCount = $business->members()->where('is_active', true)->count();
        $maxStaffUsers = $activeSubPayload['plan']['max_staff_users'] ?? 5;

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
