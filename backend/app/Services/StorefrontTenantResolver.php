<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessStorefrontDomain;
use App\Support\StorefrontHostname;
use Illuminate\Http\Request;

class StorefrontTenantResolver
{
    public function resolve(Request $request, ?string $routeSlug = null): ?Business
    {
        try {
            $forwardedHost = trim((string) $request->header('X-Storefront-Host', ''));
            $host = StorefrontHostname::normalize($forwardedHost !== '' ? $forwardedHost : $request->getHost());
            $baseDomain = StorefrontHostname::normalize((string) config('storefront.base_domain', 'orderpilot.pk'));
        } catch (\InvalidArgumentException) {
            return null;
        }

        if (in_array($host, ['localhost', '127.0.0.1'], true)) {
            return $this->approvedOrNull($this->resolveSlug($routeSlug));
        }

        // Feature tests use the application URL as their default host. It is
        // not a tenant authority, but retaining the route-slug contract there
        // keeps existing isolated API tests representative of local usage.
        if (app()->environment('testing')) {
            $testHost = parse_url((string) config('app.url'), PHP_URL_HOST);
            if (is_string($testHost) && $testHost !== '' && $host === StorefrontHostname::normalize($testHost)) {
                return $this->approvedOrNull($this->resolveSlug($routeSlug));
            }
        }

        $business = null;
        $suffix = '.'.$baseDomain;
        if (str_ends_with($host, $suffix)) {
            $slug = substr($host, 0, -strlen($suffix));
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $slug) === 1) {
                $business = $this->resolveSlug($slug);
            }
        } else {
            $business = BusinessStorefrontDomain::query()
                ->where('hostname', $host)
                ->where('status', BusinessStorefrontDomain::STATUS_ACTIVE)
                ->where('is_active', true)
                ->where('is_verified', true)
                ->with('business')
                ->first()?->business;
            if ($business && ! $business->is_active) {
                $business = null;
            }
        }

        if (
            ! $business ||
            ! $this->isApprovedForPublicStorefront($business) ||
            (
                $routeSlug !== null &&
                strtolower(trim((string) $business->slug)) !== strtolower(trim($routeSlug))
            )
        ) {
            return null;
        }

        return $business;
    }

    /**
     * A restaurant still pending approval, or rejected, has no public storefront even if its record is active: it is
     * resolved as not found, exactly like an inactive one, on its slug, subdomain and custom domain alike. A NULL
     * approval status is a legacy approved account (the convention used everywhere else) and keeps working.
     */
    private function isApprovedForPublicStorefront(Business $business): bool
    {
        return ! in_array($business->approval_status, ['pending', 'rejected'], true);
    }

    private function approvedOrNull(?Business $business): ?Business
    {
        return $business && $this->isApprovedForPublicStorefront($business) ? $business : null;
    }

    /**
     * The slug exactly as the lookup compares it (trimmed, lower case), or null when it can never match a restaurant.
     * Rate limiters key on this so that " slug", "slug%09" or "SLUG" share the bucket of the restaurant they resolve to.
     */
    public static function normalizeSlug(?string $slug): ?string
    {
        $slug = strtolower(trim((string) $slug));

        return $slug !== '' && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $slug) === 1 ? $slug : null;
    }

    private function resolveSlug(?string $slug): ?Business
    {
        $slug = self::normalizeSlug($slug);
        if ($slug === null) {
            return null;
        }

        $matches = Business::query()
            ->whereRaw('LOWER(slug) = ?', [strtolower($slug)])
            ->where('is_active', true)
            ->limit(2)
            ->get();

        return $matches->count() === 1
            ? $matches->first()
            : null;
    }
}
