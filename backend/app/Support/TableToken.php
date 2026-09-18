<?php

namespace App\Support;

/**
 * HMAC-based table token for securing QR code order placement.
 *
 * Token encodes business_id + table_number so customers cannot
 * tamper with the URL to place orders on a different restaurant
 * or a different table.
 */
class TableToken
{
    /**
     * Generate a signed table token.
     */
    public static function generate(string $businessId, string $tableNumber): string
    {
        $payload = "{$businessId}|table_{$tableNumber}";
        return hash_hmac('sha256', $payload, config('app.key'));
    }

    /**
     * Verify a table token matches the expected business + table combo.
     */
    public static function verify(string $token, string $businessId, string $tableNumber): bool
    {
        $expected = self::generate($businessId, $tableNumber);
        return hash_equals($expected, $token);
    }
}
