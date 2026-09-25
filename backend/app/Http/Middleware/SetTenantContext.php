<?php

namespace App\Http\Middleware;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\Business;
use Closure;
use Illuminate\Http\Request;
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
            $business = Business::find($businessId);
        } elseif ($user = $request->user()) {
            // Default to the first active business the user belongs to
            $business = $user->businesses()
                ->wherePivot('is_active', true)
                ->where('businesses.is_active', true)
                ->first()
                ?? $user->businesses()->wherePivot('is_active', true)->first()
                ?? $user->businesses()->first();
        }

        // Fallback to primary active business in database if context is empty
        if (!$business) {
            $business = Business::where('is_active', true)->first() ?? Business::first();
        }

        CurrentBusinessResolver::set($business);
        $request->attributes->set('business', $business);

        $response = $next($request);

        // Always clean up to prevent leakage across requests in persistent workers (Octane/queue)
        CurrentBusinessResolver::clear();

        return $response;
    }
}
