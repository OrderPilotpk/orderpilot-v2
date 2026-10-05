<?php

namespace App\Support;

use InvalidArgumentException;

final class TableIdentifier
{
    public const MAX_LENGTH = 16;

    public static function isValid(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,16}$/D', $value) === 1;
    }

    public static function normalize(string $value): string
    {
        $normalized = trim($value);
        if (! self::isValid($normalized)) {
            throw new InvalidArgumentException('INVALID_TABLE_IDENTIFIER: Use letters, numbers, hyphens, or underscores only.');
        }

        return $normalized;
    }
}
