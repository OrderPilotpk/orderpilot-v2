<?php

namespace App\Http\Middleware;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards one paid feature (for example analytics or knowledge_faqs) on a real API route. Used only on those routes, never as a
 * blanket rule: orders, inbox, wallet, QR/Web and billing never pass through it.
 *
 * Both refusals are 403 with stable codes the dashboard treats as "this feature is locked", never as "your session is invalid".
 */
class RequirePremiumFeature
{
    public function __construct(private readonly BusinessAccessPolicy $policy) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $business = CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('TENANT_NOT_FOUND', 'Workspace context required.', 400);
        }

        // SuperAdmin authorization is unchanged.
        if ($request->user()?->isSuperAdmin()) {
            return $next($request);
        }

        $denial = $this->policy->premiumFeatureDenial($business, $feature);
        if ($denial !== null) {
            return self::refusal($denial);
        }

        return $next($request);
    }

    public static function refusal(string $code): Response
    {
        $message = $code === BusinessAccessPolicy::DENIED_NOT_ENTITLED
            ? 'This feature is not included in your current plan.'
            : 'Premium access is paused. Add verified wallet funds to restore eligible features.';

        return ApiResponse::error($code, $message, 403);
    }
}
