<?php

namespace App\Http\Middleware;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireCapability
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next, string $capability): Response
    {
        $business = CurrentBusinessResolver::get();

        if (!$business) {
            return ApiResponse::error('TENANT_NOT_FOUND', 'Workspace context required.', 400);
        }

        $user = $request->user();
        if ($user && $user->isSuperAdmin()) {
            return $next($request);
        }

        if (!$business->hasCapability($capability)) {
            return ApiResponse::error(
                'CAPABILITY_UNSUPPORTED',
                "This workspace does not support the '{$capability}' capability.",
                403
            );
        }

        return $next($request);
    }
}
