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

        return $next($request);
    }
}
