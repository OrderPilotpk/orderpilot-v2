<?php

namespace App\Support;

use InvalidArgumentException;

final class StorefrontHostname
{
    public static function normalize(string $hostname): string
    {
        $value = rtrim(strtolower(trim($hostname)), '.');
        if ($value === '' || preg_match('/[\x00-\x20\x7f]/', $value) === 1
            || str_contains($value, '://') || str_contains($value, '/')
            || str_contains($value, '?') || str_contains($value, '#')
            || str_contains($value, ':')
            || preg_match('/^[.\-]|[.\-]$/', $value) === 1
            || preg_match('/\.\.|--/', $value) === 1
            || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid storefront hostname.');
        }

        return $value;
    }
}
