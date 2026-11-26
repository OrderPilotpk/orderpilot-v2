<?php

namespace App\Support;

/**
 * Services report refusals as "CODE: plain sentence". The API returns the code and the sentence separately
 * (the standard error envelope), so the raw code never reaches a person.
 */
final class ServiceMessage
{
    /** @return array{0: string, 1: string} [code, plain message] */
    public static function split(string $raw, string $fallbackCode = 'REQUEST_FAILED'): array
    {
        if (preg_match('/^([A-Z][A-Z0-9_]{2,}):\s*(.+)$/s', $raw, $m) === 1) {
            return [$m[1], trim($m[2])];
        }

        return [$fallbackCode, trim($raw)];
    }
}
