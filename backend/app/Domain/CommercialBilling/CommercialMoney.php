<?php

namespace App\Domain\CommercialBilling;

use InvalidArgumentException;

final class CommercialMoney
{
    public const SCALE = 2;

    public static function toMinor(mixed $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^\d+(?:\.\d+)?$/', $value)) {
            throw new InvalidArgumentException('COMMERCIAL_MONEY_INVALID: Money must be a non-negative decimal string.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = str_pad($fraction, 3, '0');
        $minor = ((int) $whole * 100) + (int) substr($fraction, 0, 2);
        if ((int) ($fraction[2] ?? '0') >= 5) {
            $minor++;
        }

        return $minor;
    }

    public static function multiplyBasisPoints(int $minor, int $basisPoints): int
    {
        if ($minor < 0 || $basisPoints < 0) {
            throw new InvalidArgumentException('COMMERCIAL_MONEY_INVALID: Money and rate must be non-negative.');
        }

        // Round Half Up to the nearest minor unit: numerator / 10,000.
        return intdiv(($minor * $basisPoints) + 5000, 10000);
    }

    public static function decimal(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
