<?php

namespace App\Http\Middleware;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\BusinessMember;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBusinessMember
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $business = CurrentBusinessResolver::get();

        if (!$business) {
            return ApiResponse::error(
                'TENANT_NOT_FOUND',
                'No valid workspace context found for this request. Please specify X-Business-Id.',
                400
            );
        }

        $user = $request->user();

        if (!$user) {
            return ApiResponse::error('UNAUTHENTICATED', 'Authentication required.', 401);
        }

        $member = BusinessMember::where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if (!$member && !$user->isSuperAdmin()) {
            return ApiResponse::error(
                'FORBIDDEN_WORKSPACE',
                'You do not have access to this workspace.',
                403
            );
        }

        if (!$business->is_active && !$user->isSuperAdmin()) {
            if ($business->isPendingApproval()) {
                return ApiResponse::error(
                    'REGISTRATION_PENDING',
                    "Your account registration for '{$business->name}' is pending SuperAdmin approval. Access will be enabled once approved.",
                    403
                );
            }

            return ApiResponse::error(
                'BUSINESS_SUSPENDED',
                'This business account has been suspended by administration. Access is disabled.',
                403
            );
        }

        if ($business->isTrialExpired() && !$user->isSuperAdmin()) {
            return ApiResponse::error(
                'TRIAL_EXPIRED',
                "Your 3-day trial period for '{$business->name}' has expired. Please contact SuperAdmin at admin@orderpilot.pk to purchase a plan.",
                403
            );
        }

        if (!$member && $user->isSuperAdmin()) {
            $member = BusinessMember::where('business_id', $business->id)
                ->where('role', 'owner')
                ->first();
        }

        $request->attributes->set('business_member', $member);

        return $next($request);
    }
}
