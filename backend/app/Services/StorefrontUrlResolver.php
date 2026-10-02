<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessStorefrontDomain;
use InvalidArgumentException;

class StorefrontUrlResolver
{
    public function baseUrl(Business $business): string
    {
        $slug = strtolower(trim((string) $business->slug));
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $slug)) {
            throw new InvalidArgumentException('Business does not have a valid storefront slug.');
        }

        $domain = strtolower(trim((string) config('storefront.base_domain', 'orderpilot.pk')));
        if ($domain === '' || $domain === 'api.orderpilot.pk' || str_contains($domain, '/') || str_contains($domain, ':') || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain)) {
            throw new InvalidArgumentException('Storefront base domain is invalid.');
        }

        $scheme = strtolower(trim((string) config('storefront.scheme', 'https')));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Storefront URL scheme is invalid.');
        }

        $customDomain = BusinessStorefrontDomain::query()
            ->where('business_id', $business->id)
            ->where('status', BusinessStorefrontDomain::STATUS_ACTIVE)
            ->where('is_active', true)
            ->where('is_verified', true)
            ->where('is_primary', true)
            ->first()?->hostname;

        return "{$scheme}://" . ($customDomain ?: "{$slug}.{$domain}");
    }

    public function tableQrUrl(Business $business, string $tableNumber, string $tableToken): string
    {
        $query = http_build_query([
            'table' => $tableNumber,
            'table_token' => $tableToken,
        ], '', '&', PHP_QUERY_RFC3986);

        return $this->baseUrl($business) . '/?' . $query;
    }
}
