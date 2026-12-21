<?php

namespace App\Domain\CommercialBilling;

use Illuminate\Support\Facades\DB;

/**
 * Makes "has anyone claimed this payment reference?" and "claim it" one atomic step across restaurants and across the two
 * payment paths (weekly-statement payments and wallet top-ups). Both paths take this lock on the same key, inside their
 * own transaction and before they check or insert, so two claims of one bank transaction are processed one after the other
 * and the second sees the first. The lock is released automatically when the transaction ends.
 *
 * PostgreSQL (production and CI) uses a transaction-scoped advisory lock. Other drivers (the SQLite test database) have a
 * single writer, so no lock is needed.
 */
class ReferenceClaimLock
{
    /** The same key the top-up table stores as reference_key: method, then the reference without spaces or punctuation. */
    public static function key(string $method, string $reference): string
    {
        return strtolower(trim($method)).':'.strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $reference));
    }

    /** Waits for any other transaction claiming the same reference to finish, then returns the key. Call inside a transaction. */
    public function acquire(string $method, string $reference): string
    {
        $key = self::key($method, $reference);
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['payment-reference:'.$key]);
        }

        return $key;
    }

    /**
     * The same serialisation for a payment screenshot (its SHA-256): a subscription payment and a wallet top-up carrying one file, in any
     * restaurants, are claimed one after the other. Take it right after the reference lock (same rank in the lock order).
     */
    public function acquireProof(string $sha256): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['payment-proof:'.strtolower($sha256)]);
        }
    }
}
