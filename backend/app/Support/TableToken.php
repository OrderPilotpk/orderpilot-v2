<?php

namespace App\Support;

/**
 * HMAC-based table token for securing QR code order placement.
 *
 * Token encodes business_id + table_number + token version so customers
 * cannot tamper with the URL or continue using a rotated credential.
 */
class TableToken
{
    /**
     * Generate a signed table token.
     */
    public static function generate(string $businessId, string $tableNumber, int $version = 1): string
    {
        $payload = "{$businessId}|table_{$tableNumber}|version_{$version}";

        return hash_hmac('sha256', $payload, config('app.key'));
    }

    /**
     * Verify a table token matches the expected business + table combo.
     */
    public static function verify(string $token, string $businessId, string $tableNumber, int $version = 1): bool
    {
        $expected = self::generate($businessId, $tableNumber, $version);

        return hash_equals($expected, $token);
    }
}
