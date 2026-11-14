<?php

namespace App\Support\Testing;

use Closure;
use Illuminate\Console\Events\CommandStarting;
use RuntimeException;

/**
 * Fail-closed protection for destructive PostgreSQL test work (migrate:fresh, db:wipe, the PostgreSQL test suites).
 *
 * A target is "disposable" only if ALL of these hold; the first failure refuses it:
 *   1. the connection is PostgreSQL on the loopback address;
 *   2. the port is inside the reserved throw-away range (55000-55999) — never 5432 or any other well-known service port;
 *   3. the database and user are the dedicated test names;
 *   4. the runner supplied a per-container token (DISPOSABLE_PG_TOKEN);
 *   5. the database itself carries a marker comment holding that same token (set by the runner when it created the
 *      container). A local PostgreSQL service, a shared database or a restored dump has no such marker.
 *
 * Checks 1-4 are static: a rejected target is never connected to. Only a target that passes them is asked for its marker
 * (one read-only SELECT).
 */
final class DisposableDatabaseGuard
{
    public const DATABASE = 'orderpilot_concurrency_test';

    public const USERNAME = 'orderpilot_test';

    public const PORT_MIN = 55000;

    public const PORT_MAX = 55999;

    public const MARKER_PREFIX = 'orderpilot-disposable-test-db:';

    /** Commands that destroy data. */
    public const DESTRUCTIVE = ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe'];

    /**
     * @param  array<string, mixed>  $connection  a `database.connections.pgsql` style config
     * @return list<string> reasons the target is refused (empty = static checks passed)
     */
    public static function staticViolations(array $connection, ?string $token): array
    {
        $violations = [];
        $driver = (string) ($connection['driver'] ?? '');
        $host = strtolower(trim((string) ($connection['host'] ?? '')));
        $port = (int) ($connection['port'] ?? 0);

        if ($driver !== 'pgsql') {
            $violations[] = "driver '{$driver}' is not pgsql";
        }
        if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            $violations[] = "host '{$host}' is not loopback";
        }
        if ($port < self::PORT_MIN || $port > self::PORT_MAX) {
            $violations[] = "port {$port} is outside the disposable range ".self::PORT_MIN.'-'.self::PORT_MAX;
        }
        if (($connection['database'] ?? null) !== self::DATABASE) {
            $violations[] = 'database is not '.self::DATABASE;
        }
        if (($connection['username'] ?? null) !== self::USERNAME) {
            $violations[] = 'username is not '.self::USERNAME;
        }
        if ($token === null || strlen($token) < 16) {
            $violations[] = 'DISPOSABLE_PG_TOKEN is missing (start the database with scripts/disposable-pg-test.sh)';
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $connection
     * @param  Closure(): ?string  $markerProbe  returns the database comment; only called once the static checks pass
     * @return list<string>
     */
    public static function violations(array $connection, ?string $token, Closure $markerProbe): array
    {
        $violations = self::staticViolations($connection, $token);
        if ($violations !== []) {
            return $violations;
        }

        try {
            $marker = $markerProbe();
        } catch (\Throwable $e) {
            return ['the database could not be identified: '.$e->getMessage()];
        }

        return hash_equals(self::MARKER_PREFIX.$token, (string) $marker)
            ? []
            : ['the database has no matching disposable marker (it is not the throw-away container)'];
    }

    /**
     * @param  array<string, mixed>  $connection
     *
     * @throws RuntimeException
     */
    public static function assertDisposable(array $connection, ?string $token, Closure $markerProbe): void
    {
        $violations = self::violations($connection, $token, $markerProbe);
        if ($violations !== []) {
            throw new RuntimeException('Refusing to use this PostgreSQL target: '.implode('; ', $violations).'.');
        }
    }

    /**
     * Reads the marker from the live connection. Never called for a target that failed the static checks.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function liveProbe(array $connection): Closure
    {
        return static function () use ($connection): ?string {
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $connection['host'], (int) $connection['port'], $connection['database']);
            $pdo = new \PDO($dsn, (string) $connection['username'], (string) ($connection['password'] ?? ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]);
            $value = $pdo->query("select shobj_description(oid, 'pg_database') from pg_database where datname = current_database()")->fetchColumn();

            return $value === false || $value === null ? null : (string) $value;
        };
    }

    /**
     * Whether a console command must be checked: a destructive command against PostgreSQL in a test context, or against
     * the dedicated test database name wherever it is.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function shouldGuardCommand(?string $command, string $environment, string $defaultDriver, array $connection): bool
    {
        if ($command === null || ! in_array($command, self::DESTRUCTIVE, true) || $defaultDriver !== 'pgsql') {
            return false;
        }

        return in_array($environment, ['testing', 'pgsql.testing'], true) || ($connection['database'] ?? null) === self::DATABASE;
    }

    /**
     * Listener body for Illuminate's CommandStarting event.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function guardCommand(CommandStarting $event, string $environment, string $defaultDriver, array $connection, ?string $token): void
    {
        if (self::shouldGuardCommand($event->command, $environment, $defaultDriver, $connection)) {
            self::assertDisposable($connection, $token, self::liveProbe($connection));
        }
    }
}
