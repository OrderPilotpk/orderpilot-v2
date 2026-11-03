<?php

namespace App\Domain\Restaurant\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Shared cache for a restaurant's menu (categories, items, variants, add-ons, deals).
 *
 * Each business has a version token. Cached menu data is stored under that token, and any change to the menu
 * (the menu models call bump() when they are saved or deleted) replaces the token, so the next request rebuilds
 * the menu from the database. The time limit is only a safety net for a change that bypasses the models.
 */
final class MenuCache
{
    public const TTL_SECONDS = 600;

    public static function version(string $businessId): string
    {
        return (string) Cache::get(self::versionKey($businessId), '0');
    }

    public static function bump(?string $businessId): void
    {
        if ($businessId === null || $businessId === '') {
            return;
        }

        Cache::forever(self::versionKey($businessId), (string) Str::uuid());
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public static function remember(string $businessId, string $name, Closure $build): mixed
    {
        return Cache::remember(
            'menu:'.$businessId.':'.self::version($businessId).':'.$name,
            self::TTL_SECONDS,
            $build
        );
    }

    private static function versionKey(string $businessId): string
    {
        return 'menu:version:'.$businessId;
    }
}
