<?php

namespace App\Support;

final class OrderTrackingToken
{
    public static function issue(): array
    {
        $token = bin2hex(random_bytes(32));

        return [
            'plain' => $token,
            'hash' => self::hash($token),
        ];
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function matches(string $token, ?string $storedHash): bool
    {
        return $storedHash !== null && hash_equals($storedHash, self::hash($token));
    }
}
