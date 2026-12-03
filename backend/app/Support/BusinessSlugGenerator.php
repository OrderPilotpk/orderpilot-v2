<?php

namespace App\Support;

use App\Models\Business;
use Illuminate\Support\Str;

class BusinessSlugGenerator
{
    private const RESERVED_SLUGS = [
        'app',
        'api',
        'admin',
        'superadmin',
        'staging',
        'dev',
        'test',
        'demo',
        'www',
        'mail',
        'smtp',
        'cdn',
        'static',
        'assets',
        'media',
        'files',
        'kds',
        'kitchen',
        'pos',
        'store',
        'shop',
        'order',
        'orders',
        'billing',
        'support',
        'help',
        'docs',
        'status',
        'auth',
        'login',
        'signup',
        'orderpilot',
    ];

    public static function generate(string $businessName, ?string $city = null): string
    {
        $base = rtrim(substr(strtolower(Str::slug($businessName)), 0, 50), '-');
        if ($base === '') {
            $base = 'business';
        }

        if (self::isAvailable($base)) {
            return $base;
        }

        if ($city !== null && trim($city) !== '') {
            $citySlug = rtrim(substr(strtolower(Str::slug($city)), 0, 12), '-');
            if ($citySlug !== '') {
                $withCity = "{$base}-{$citySlug}";
                if (self::isAvailable($withCity)) {
                    return $withCity;
                }
            }
        }

        for ($suffix = 2; $suffix <= 20; $suffix++) {
            $candidate = "{$base}-{$suffix}";
            if (self::isAvailable($candidate)) {
                return $candidate;
            }
        }

        do {
            $candidate = "{$base}-".strtolower(Str::random(4));
        } while (! self::isAvailable($candidate));

        return $candidate;
    }

    private static function isAvailable(string $slug): bool
    {
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            return false;
        }

        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $slug) !== 1) {
            return false;
        }

        return ! Business::withTrashed()->where('slug', $slug)->exists();
    }
}
