<?php

namespace App\Domain\MultiTenancy;

use App\Models\Business;

class CurrentBusinessResolver
{
    private static ?Business $business = null;

    public static function set(?Business $business): void
    {
        self::$business = $business;
    }

    public static function get(): ?Business
    {
        return self::$business;
    }

    public static function id(): ?string
    {
        return self::$business?->id;
    }

    public static function clear(): void
    {
        self::$business = null;
    }
}
