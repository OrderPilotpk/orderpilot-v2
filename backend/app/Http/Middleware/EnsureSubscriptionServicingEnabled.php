<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rollout control for subscription money mutations (monthly billing Phase 3): while `commercial_billing.monthly.servicing_enabled`
 * is off, every payment mutation answers 409 SUBSCRIPTION_SERVICING_DISABLED. Reads are never gated.
 */
class EnsureSubscriptionServicingEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('commercial_billing.monthly.servicing_enabled')) {
            return ApiResponse::error('SUBSCRIPTION_SERVICING_DISABLED', 'Subscription billing is not being serviced right now.', 409);
        }

        return $next($request);
    }
}
