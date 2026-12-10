<?php

namespace App\Domain\CommercialBilling\Entitlements;

/**
 * A short-lived read snapshot for ONE read-only unit of work (today: building the GET /auth/me response, which resolves the entitlement of
 * every feature of every restaurant). While a snapshot is open, the lookups the entitlement decision repeats for every feature (the
 * commercial model, the subscription and its periods, the plan version, the grants, the add-on catalog and purchases, the legacy active
 * subscription) are read once and remembered by key; outside a snapshot nothing is remembered, so every other caller (writes, jobs, the
 * WhatsApp bot, tests that change data between calls) always sees live data.
 *
 * Rules that keep it safe: it is opened only around code that performs no writes; it is closed in `finally`; it is never nested into a
 * different request (state is static per PHP process and PHP-FPM serves one request at a time; an Octane worker closes it after each unit).
 */
final class EntitlementSnapshot
{
    /** @var array<string, mixed>|null null = no snapshot open */
    private static ?array $memo = null;

    private static int $depth = 0;

    /** @template T @param callable(): T $work @return T */
    public static function run(callable $work): mixed
    {
        if (self::$depth === 0) {
            self::$memo = [];
        }
        self::$depth++;
        try {
            return $work();
        } finally {
            self::$depth--;
            if (self::$depth === 0) {
                self::$memo = null;
            }
        }
    }

    public static function active(): bool
    {
        return self::$memo !== null;
    }

    /** @template T @param callable(): T $load @return T the remembered value while a snapshot is open (null values included), else a fresh load */
    public static function remember(string $key, callable $load): mixed
    {
        if (self::$memo === null) {
            return $load();
        }
        if (! array_key_exists($key, self::$memo)) {
            self::$memo[$key] = $load();
        }

        return self::$memo[$key];
    }
}
