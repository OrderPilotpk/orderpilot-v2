<?php

namespace App\Support\Testing;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\SqlServerConnection;
use RuntimeException;

/**
 * Refuses, in a test environment, to even CREATE a connection to anything but in-memory SQLite (PostgreSQL has its own,
 * stricter connector). Laravel dispatches no CommandStarting event under APP_ENV=testing and some destructive operations never
 * open a connection at all — `db:wipe` on a SQLite file truncates the file directly — so the check cannot wait for a connector.
 * A connection object is created before any command can use it (`DB::connection($name)`), from the EFFECTIVE configuration
 * (a URL already merged in), which makes this the earliest reliable point for every driver and every way of selecting a
 * connection (`--database`, `DB::connection()`, a URL). Outside test environments it only constructs the stock class.
 */
final class TestEnvironmentConnectionGuard
{
    private const CLASSES = [
        'sqlite' => SQLiteConnection::class,
        'mysql' => MySqlConnection::class,
        'mariadb' => MariaDbConnection::class,
        'sqlsrv' => SqlServerConnection::class,
    ];

    public static function register(): void
    {
        foreach (self::CLASSES as $driver => $class) {
            Connection::resolverFor($driver, self::resolver($class, static fn (): string => (string) app()->environment()));
        }
    }

    /**
     * @param  class-string<Connection>  $class
     * @param  Closure(): string  $environment
     */
    public static function resolver(string $class, Closure $environment): Closure
    {
        return static function ($connection, $database, $prefix, array $config) use ($class, $environment) {
            $violations = DisposableDatabaseGuard::nonPostgresViolations($environment(), $config);
            if ($violations !== []) {
                throw new RuntimeException('Refusing to connect: '.implode('; ', $violations).'. Test environments may only use an in-memory SQLite database or the disposable PostgreSQL container.');
            }

            return new $class($connection, $database, $prefix, $config);
        };
    }
}
