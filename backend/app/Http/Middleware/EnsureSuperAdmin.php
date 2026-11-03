<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperAdmin
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->isSuperAdmin()) {
            return ApiResponse::error(
                'FORBIDDEN_SUPERADMIN',
                'Access denied. Superadmin privileges required.',
                403
            );
        }

        // A superadmin who has not set up the authenticator yet can only reach the setup screen.
        if (config('security.superadmin.two_factor_required') && ! $user->hasTwoFactorEnabled()) {
            return ApiResponse::error(
                'TWO_FACTOR_SETUP_REQUIRED',
                'Set up two-factor sign-in (authenticator app) to use the superadmin area.',
                403
            );
        }

        return $next($request);
    }
}
