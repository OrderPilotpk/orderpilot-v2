<?php

namespace App\Http\Middleware;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\Business;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class SetTenantContext
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $businessId = $request->header('X-Business-Id')
            ?? $request->header('X-Workspace-Id')
            ?? $request->query('business_id');

        $business = null;

        if ($businessId) {
            // An id that is not even shaped like a uuid names no business. PostgreSQL would raise an error for it
            // (an HTTP 500); asking for it is the same as asking for a business that does not exist.
            $business = Str::isUuid((string) $businessId) ? Business::find($businessId) : null;
        } elseif ($user = $request->user()) {
            // Default to the first active business the user belongs to
            $business = $user->businesses()
                ->wherePivot('is_active', true)
                ->where('businesses.is_active', true)
                ->first()
                ?? $user->businesses()->wherePivot('is_active', true)->first()
                ?? $user->businesses()->first();
        }

        CurrentBusinessResolver::set($business);
        $request->attributes->set('business', $business);

        $response = $next($request);

        // Always clean up to prevent leakage across requests in persistent workers (Octane/queue)
        CurrentBusinessResolver::clear();

        return $response;
    }
}
