<?php

namespace App\Domain\AI\Pricing;

use InvalidArgumentException;

final class DecimalMath
{
    public const SCALE = 12;

    public static function add(string $left, string $right, int $scale = self::SCALE): string
    {
        return bcadd(self::decimal($left), self::decimal($right), $scale);
    }

    public static function subtract(string $left, string $right, int $scale = self::SCALE): string
    {
        return bcsub(self::decimal($left), self::decimal($right), $scale);
    }

    public static function multiply(string $left, string $right, int $scale = self::SCALE): string
    {
        return bcadd(bcmul(self::decimal($left), self::decimal($right), $scale + 12), '0', $scale);
    }

    public static function percentage(string $amount, string $percent, int $scale = self::SCALE): string
    {
        return bcdiv(bcmul(self::decimal($amount), self::decimal($percent), $scale + 12), '100', $scale);
    }

    public static function multiplyPerMillion(int $tokens, string $rate): string
    {
        if ($tokens < 0) {
            throw new InvalidArgumentException('Token counts cannot be negative.');
        }

        return bcdiv(
            bcmul((string) $tokens, self::decimal($rate), 24),
            '1000000',
            self::SCALE
        );
    }

    public static function normalize(string $value, int $scale = self::SCALE): string
    {
        return bcadd(self::decimal($value), '0', $scale);
    }

    public static function toMinorUnitsHalfUp(string $amount, int $minorScale = 2): int
    {
        if ($minorScale < 0 || $minorScale > 6) {
            throw new InvalidArgumentException('Minor-unit scale is outside the supported range.');
        }
        $decimal = self::decimal($amount);
        $negative = bccomp($decimal, '0', self::SCALE) < 0;
        if ($negative) {
            $decimal = ltrim($decimal, '-');
        }
        $factor = bcpow('10', (string) $minorScale, 0);
        $scaled = bcmul($decimal, $factor, self::SCALE + 2);

        $minor = (int) bcadd($scaled, '0.5', 0);

        return $negative ? -$minor : $minor;
    }

    private static function decimal(string $value): string
    {
        $value = trim($value);
        if ($value === '' || ! preg_match('/^-?(?:\d+\.?\d*|\.\d+)$/', $value)) {
            throw new InvalidArgumentException('Invalid decimal value.');
        }

        if (! function_exists('bcadd')) {
            throw new InvalidArgumentException('BCMath extension is required for provider pricing.');
        }

        return $value;
    }
}
