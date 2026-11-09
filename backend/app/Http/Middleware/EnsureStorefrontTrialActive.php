<?php

namespace App\Http\Middleware;

use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Services\PlatformSettingsService;
use App\Services\StorefrontTenantResolver;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Once a restaurant's free trial has ended (and it has no paid plan), its web menu and its table QR ordering stop
 * working. The customer gets a clear answer, with the OrderPilot contact so the owner can activate a plan.
 */
class EnsureStorefrontTrialActive
{
    public function __construct(
        private readonly StorefrontTenantResolver $tenants,
        private readonly PlatformSettingsService $platform,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('slug');
        $business = $this->tenants->resolve($request, is_string($slug) ? $slug : null);

        if ($business && $business->isTrialExpired() && ! app(BusinessAccessPolicy::class)->canUseStorefront($business)) {
            return ApiResponse::error(
                'TRIAL_EXPIRED',
                'Online ordering is paused because the free trial of this restaurant has ended.',
                403,
                [
                    'restaurant_name' => (string) $business->name,
                    'support_whatsapp' => $this->platform->getSupportWhatsappDigits(),
                    'support_email' => $this->platform->getSupportEmail(),
                ]
            );
        }

        return $next($request);
    }
}
