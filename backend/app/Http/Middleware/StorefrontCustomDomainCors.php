<?php

namespace App\Http\Middleware;

use App\Models\BusinessStorefrontDomain;
use App\Support\StorefrontHostname;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StorefrontCustomDomainCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->header('Origin');

        // Only public storefront endpoints participate in custom domain CORS
        if (!$origin || !$request->is('api/v1/storefront*')) {
            return $next($request);
        }

        $scheme = parse_url($origin, PHP_URL_SCHEME);
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);

        // In deployed environments (non-local, non-testing), Origin must be HTTPS and have no non-standard port
        if (!app()->environment('local', 'testing')) {
            if ($scheme !== 'https') {
                return $next($request);
            }
            if ($port !== null && $port !== 443) {
                return $next($request);
            }
        }

        if (!is_string($host) || $host === '') {
            return $next($request);
        }

        try {
            $normalizedHost = StorefrontHostname::normalize($host);
        } catch (\InvalidArgumentException) {
            return $next($request);
        }

        // For browser requests transmitting both Origin and X-Storefront-Host, ensure they agree
        $storefrontHostHeader = $request->header('X-Storefront-Host');
        if ($storefrontHostHeader) {
            try {
                $normalizedHeaderHost = StorefrontHostname::normalize($storefrontHostHeader);
                if ($normalizedHeaderHost !== $normalizedHost) {
                    // Origin and X-Storefront-Host disagree; reject custom CORS
                    return $next($request);
                }
            } catch (\InvalidArgumentException) {
                return $next($request);
            }
        }

        // Domain must be authoritative, active, and verified
        $isActiveStorefrontDomain = BusinessStorefrontDomain::query()
            ->where('hostname', $normalizedHost)
            ->where('status', BusinessStorefrontDomain::STATUS_ACTIVE)
            ->where('is_active', true)
            ->where('is_verified', true)
            ->exists();

        if (!$isActiveStorefrontDomain) {
            return $next($request);
        }

        if ($request->isMethod('OPTIONS')) {
            return response('', 204)
                ->header('Access-Control-Allow-Origin', $origin)
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, X-Storefront-Host, X-Order-Tracking-Token')
                ->header('Access-Control-Allow-Credentials', 'true')
                ->header('Access-Control-Max-Age', '86400')
                ->header('Vary', 'Origin');
        }

        $response = $next($request);
        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Access-Control-Allow-Credentials', 'true');
        $response->headers->set('Vary', 'Origin');

        return $response;
    }
}
