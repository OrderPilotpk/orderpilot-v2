<?php

namespace App\Support\Testing;

use Closure;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fail-closed protection for destructive PostgreSQL test work (migrate:fresh, db:wipe, the PostgreSQL test suites).
 *
 * A target is "disposable" only if ALL of these hold; the first failures are reported and the target is refused:
 *   1. the connection is PostgreSQL on the loopback address, with plain string host/port (no read/write host lists);
 *   2. the port is inside the reserved throw-away range (55000-55999) — never 5432 or any other well-known service port;
 *   3. the database and user are the dedicated test names;
 *   4. NO connection URL is in play: the connection's `url` is empty and neither DB_URL nor DATABASE_URL is set in the
 *      environment (Laravel lets a URL override host, port, database and user, so verifying the separate fields would prove
 *      nothing about where Laravel really connects);
 *   5. the configuration is not cached (a cached config would ignore the variables the runner exported);
 *   6. the runner supplied a per-container token (DISPOSABLE_PG_TOKEN);
 *   7. the database itself carries the marker comment `orderpilot-disposable-test-db:<token>`, read both through an
 *      independent PDO connection built from the verified fields AND through the framework's own effective connection.
 *
 * Checks 1-6 are static: a rejected target is never connected to. Only a target that passes them is asked for its marker.
 *
 * Commands: for the destructive/schema Artisan commands the guard resolves the connection the command will REALLY use — the
 * `--database` option when given, otherwise the default — and validates that one. A SQLite `:memory:` target is allowed; a
 * PostgreSQL target must pass the full guard; any other or undefined connection is refused.
 */
final class DisposableDatabaseGuard
{
    public const DATABASE = 'orderpilot_concurrency_test';

    public const USERNAME = 'orderpilot_test';

    public const PORT_MIN = 55000;

    public const PORT_MAX = 55999;

    public const MARKER_PREFIX = 'orderpilot-disposable-test-db:';

    /** Commands that destroy data, or change the schema of whatever connection they run against. */
    public const GUARDED = [
        'migrate', 'migrate:install', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe', 'db:seed',
    ];

    /** Kept for callers that only care about data destruction. */
    public const DESTRUCTIVE = ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe'];

    /**
     * The process context the static checks need (real environment, not .env files).
     *
     * @return array{DB_URL: ?string, DATABASE_URL: ?string, config_cached: bool}
     */
    public static function context(?bool $configCached = null): array
    {
        $env = static function (string $key): ?string {
            $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

            return $value === false || $value === null ? null : (string) $value;
        };

        return [
            'DB_URL' => $env('DB_URL'),
            'DATABASE_URL' => $env('DATABASE_URL'),
            'config_cached' => $configCached ?? (function_exists('app') && app()->configurationIsCached()),
        ];
    }

    /** The runner's token, read from the real environment (works with a cached config too). */
    public static function token(): ?string
    {
        $value = $_SERVER['DISPOSABLE_PG_TOKEN'] ?? $_ENV['DISPOSABLE_PG_TOKEN'] ?? getenv('DISPOSABLE_PG_TOKEN');

        return $value === false || $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $connection  a `database.connections.*` style config
     * @param  array{DB_URL?: ?string, DATABASE_URL?: ?string, config_cached?: bool}  $context
     * @return list<string> reasons the target is refused (empty = static checks passed)
     */
    public static function staticViolations(array $connection, ?string $token, array $context = []): array
    {
        $violations = [];
        $driver = (string) ($connection['driver'] ?? '');
        $host = $connection['host'] ?? '';
        $port = $connection['port'] ?? 0;

        if ($driver !== 'pgsql') {
            $violations[] = "driver '{$driver}' is not pgsql";
        }
        if (! is_string($host) || ! in_array(strtolower(trim($host)), ['127.0.0.1', 'localhost', '::1'], true)) {
            $violations[] = 'host '.(is_string($host) ? "'{$host}'" : '(a list)').' is not a single loopback address';
        }
        $portNumber = is_numeric($port) ? (int) $port : 0;
        if ($portNumber < self::PORT_MIN || $portNumber > self::PORT_MAX) {
            $violations[] = "port {$portNumber} is outside the disposable range ".self::PORT_MIN.'-'.self::PORT_MAX;
        }
        if (($connection['database'] ?? null) !== self::DATABASE) {
            $violations[] = 'database is not '.self::DATABASE;
        }
        if (($connection['username'] ?? null) !== self::USERNAME) {
            $violations[] = 'username is not '.self::USERNAME;
        }
        if (trim((string) ($connection['url'] ?? '')) !== '') {
            $violations[] = 'the connection has a url, which can override host, port, database and user';
        }
        foreach (['DB_URL', 'DATABASE_URL'] as $key) {
            if (trim((string) ($context[$key] ?? '')) !== '') {
                $violations[] = "{$key} is set in the environment";
            }
        }
        foreach (['read', 'write'] as $key) {
            if (! empty($connection[$key])) {
                $violations[] = "the connection defines '{$key}' hosts that could redirect queries";
            }
        }
        if (! empty($context['config_cached'])) {
            $violations[] = 'the configuration is cached (run php artisan config:clear); a cached config ignores the runner\'s variables';
        }
        if ($token === null || strlen($token) < 16) {
            $violations[] = 'DISPOSABLE_PG_TOKEN is missing (start the database with scripts/disposable-pg-test.sh)';
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $connection
     * @param  Closure(): ?string  $markerProbe  returns the database comment; only called once the static checks pass
     * @param  array{DB_URL?: ?string, DATABASE_URL?: ?string, config_cached?: bool}  $context
     * @return list<string>
     */
    public static function violations(array $connection, ?string $token, Closure $markerProbe, array $context = []): array
    {
        $violations = self::staticViolations($connection, $token, $context);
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
     * @param  array{DB_URL?: ?string, DATABASE_URL?: ?string, config_cached?: bool}  $context
     *
     * @throws RuntimeException
     */
    public static function assertDisposable(array $connection, ?string $token, Closure $markerProbe, array $context = []): void
    {
        $violations = self::violations($connection, $token, $markerProbe, $context);
        if ($violations !== []) {
            throw new RuntimeException('Refusing to use this PostgreSQL target: '.implode('; ', $violations).'.');
        }
    }

    /**
     * Reads the marker through an independent PDO connection built only from the verified fields, and — when a framework
     * connection name is given — through the connection Laravel will really use. The two must agree; otherwise the returned
     * string is a mismatch that can never equal the token marker. Never called for a target that failed the static checks.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function liveProbe(array $connection, ?string $frameworkConnection = null): Closure
    {
        return static function () use ($connection, $frameworkConnection): ?string {
            $sql = "select shobj_description(oid, 'pg_database') from pg_database where datname = current_database()";
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $connection['host'], (int) $connection['port'], $connection['database']);
            $pdo = new \PDO($dsn, (string) $connection['username'], (string) ($connection['password'] ?? ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]);
            $value = $pdo->query($sql)->fetchColumn();
            $marker = $value === false || $value === null ? null : (string) $value;

            if ($frameworkConnection !== null) {
                $row = (array) (DB::connection($frameworkConnection)->selectOne($sql) ?? []);
                $effective = $row === [] ? null : (string) reset($row);
                if ($effective !== $marker) {
                    return 'effective connection differs from the verified target';
                }
            }

            return $marker;
        };
    }

    /**
     * Whether a PostgreSQL connection about to be opened must be verified: in a test environment, or whenever the EFFECTIVE
     * target database is the dedicated test database. Production and development connections pass through untouched.
     *
     * @param  array<string, mixed>  $effectiveConfig  the connection configuration after any URL has been merged in
     */
    public static function appliesToConnection(string $environment, array $effectiveConfig): bool
    {
        return in_array($environment, ['testing', 'pgsql.testing'], true) || ($effectiveConfig['database'] ?? null) === self::DATABASE;
    }

    /** The environments in which only disposable databases may be opened. */
    public const TEST_ENVIRONMENTS = ['testing', 'pgsql.testing'];

    /**
     * Refusal reasons for a NON-PostgreSQL connection about to be opened (the effective configuration). In a test environment
     * the only acceptable non-PostgreSQL database is an in-memory SQLite database: a SQLite file, MySQL/MariaDB or SQL Server
     * connection — however it was selected, e.g. by `--database` on a destructive Artisan command — is never opened.
     * Outside test environments this returns nothing (development and production behave exactly as before).
     *
     * @param  array<string, mixed>  $effectiveConfig
     * @return list<string>
     */
    public static function nonPostgresViolations(string $environment, array $effectiveConfig): array
    {
        if (! in_array($environment, self::TEST_ENVIRONMENTS, true)) {
            return [];
        }
        $driver = (string) ($effectiveConfig['driver'] ?? '');
        if ($driver === 'sqlite') {
            $database = (string) ($effectiveConfig['database'] ?? '');
            $memory = $database === ':memory:' || (str_starts_with($database, 'file:') && str_contains($database, 'mode=memory'));

            return $memory ? [] : ["SQLite database '{$database}' is not an in-memory database"];
        }

        return ["a '{$driver}' connection is not a disposable test database"];
    }

    /**
     * The connection name an Artisan command will actually use: its --database option, else the default connection.
     */
    public static function targetConnection(CommandStarting $event, string $defaultConnection): string
    {
        $option = $event->input->getParameterOption(['--database'], false, true);

        return is_string($option) && $option !== '' ? $option : $defaultConnection;
    }

    /**
     * Whether a console command must be checked at all: a guarded command in a test environment, or against the dedicated
     * test database name (or a URL, which could hide it) wherever it is.
     *
     * @param  array<string, mixed>|null  $target  the resolved target connection config (null = undefined connection)
     */
    public static function shouldGuardCommand(?string $command, string $environment, ?array $target, bool $explicitConnection = false): bool
    {
        if ($command === null || ! in_array($command, self::GUARDED, true)) {
            return false;
        }

        // An explicit --database that does not exist is always examined (and refused) rather than trusted.
        if ($target === null) {
            return $explicitConnection || in_array($environment, ['testing', 'pgsql.testing'], true);
        }
        if (in_array($environment, ['testing', 'pgsql.testing'], true)) {
            return true;
        }

        return ($target['database'] ?? null) === self::DATABASE || str_contains((string) ($target['url'] ?? ''), self::DATABASE);
    }

    /**
     * Validates the REAL target of a command. SQLite `:memory:` is allowed; PostgreSQL must pass the full guard; anything else
     * (another driver, an undefined connection) is refused. Nothing is contacted unless the static checks pass.
     *
     * @param  array<string, mixed>|null  $target
     * @param  array{DB_URL?: ?string, DATABASE_URL?: ?string, config_cached?: bool}  $context
     * @param  Closure(string): Closure(): ?string  $probeFor  builds the marker probe for the named connection (only invoked after static checks pass)
     * @return list<string>
     */
    public static function commandViolations(string $name, ?array $target, ?string $token, array $context, Closure $probeFor): array
    {
        if ($target === null) {
            return ["connection '{$name}' is not defined"];
        }
        $driver = (string) ($target['driver'] ?? '');
        if ($driver === 'sqlite') {
            return ($target['database'] ?? null) === ':memory:' && trim((string) ($target['url'] ?? '')) === '' && trim((string) ($context['DB_URL'] ?? '')) === ''
                ? []
                : ["connection '{$name}' is a SQLite database that is not :memory:, or has a url"];
        }
        if ($driver !== 'pgsql') {
            return ["connection '{$name}' uses driver '{$driver}', which is not a disposable test database"];
        }

        // violations() runs the static checks first and builds/calls the probe only when they pass.
        return array_map(static fn (string $v) => "connection '{$name}': {$v}", self::violations($target, $token, $probeFor($name), $context));
    }

    /**
     * Listener body for Illuminate's CommandStarting event.
     *
     * @param  Closure(string): ?array<string, mixed>  $configFor  returns the config of a named connection (null = undefined)
     * @param  array{DB_URL?: ?string, DATABASE_URL?: ?string, config_cached?: bool}  $context
     * @param  Closure(string, array<string, mixed>): Closure(): ?string|null  $probeFactory  test seam; defaults to the live probe
     */
    public static function guardCommand(CommandStarting $event, string $environment, string $defaultConnection, Closure $configFor, ?string $token, array $context = [], ?Closure $probeFactory = null): void
    {
        $name = self::targetConnection($event, $defaultConnection);
        $explicit = $name !== $defaultConnection || $event->input->getParameterOption(['--database'], false, true) !== false;
        $target = $configFor($name);
        if (! self::shouldGuardCommand($event->command, $environment, $target, $explicit)) {
            return;
        }

        $violations = self::commandViolations(
            $name, $target, $token, $context,
            static fn (string $n): Closure => $probeFactory !== null ? $probeFactory($n, (array) $configFor($n)) : self::liveProbe((array) $configFor($n), $n),
        );
        if ($violations !== []) {
            throw new RuntimeException('Refusing to run "'.$event->command.'": '.implode('; ', $violations).'.');
        }
    }
}
