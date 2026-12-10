<?php

namespace App\Http\Middleware;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Enums\BusinessMemberRole;
use App\Models\BusinessMember;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBusinessRole
{
    /**
     * Handle an incoming request.
     *
     * @param  string  ...$roles  Allowed roles (e.g. 'owner', 'manager')
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return ApiResponse::error('UNAUTHENTICATED', 'Authentication required.', 401);
        }

        if ($user->isSuperAdmin()) {
            // The SuperAdmin bypass of the role check needs the same second factor as the SuperAdmin area (P4d).
            if ($user->superAdminNeedsTwoFactorSetup()) {
                return ApiResponse::error('TWO_FACTOR_SETUP_REQUIRED', 'Set up two-factor sign-in (authenticator app) to act inside a restaurant workspace.', 403);
            }

            return $next($request);
        }

        $business = CurrentBusinessResolver::get();

        if (! $business) {
            return ApiResponse::error(
                'TENANT_NOT_FOUND',
                'No valid workspace context found for this request. Please specify X-Business-Id.',
                400
            );
        }

        $member = $request->attributes->get('business_member');

        if (! $member) {
            $member = BusinessMember::where('business_id', $business->id)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->first();
        }

        if (! $member || ! $member->is_active) {
            return ApiResponse::error(
                'FORBIDDEN_WORKSPACE',
                'You do not have active access to this workspace.',
                403
            );
        }

        $userRole = $member->role instanceof BusinessMemberRole ? $member->role->value : (string) $member->role;

        // Flatten roles if passed with commas like 'owner,manager'
        $allowedRoles = [];
        foreach ($roles as $role) {
            foreach (explode(',', $role) as $subRole) {
                $trimmed = trim($subRole);
                if ($trimmed !== '') {
                    $allowedRoles[] = $trimmed;
                }
            }
        }

        // Platform admins are always granted owner-level equivalence
        if (in_array($userRole, [BusinessMemberRole::PLATFORM_ADMIN->value, BusinessMemberRole::PLATFORM_SUPER_ADMIN->value], true)) {
            return $next($request);
        }

        if (! in_array($userRole, $allowedRoles, true)) {
            return ApiResponse::error(
                'FORBIDDEN_ACTION',
                "Your role ({$userRole}) is not authorized to perform this action.",
                403
            );
        }

        return $next($request);
    }
}
