<?php

namespace App\Support\Testing;

use Illuminate\Database\Connectors\PostgresConnector;
use PDO;
use RuntimeException;

/**
 * The single choke point for every PostgreSQL connection of the application.
 *
 * Laravel does NOT dispatch CommandStarting when APP_ENV=testing, and an Artisan command can select any connection with
 * --database, so a command listener alone can be bypassed. This connector is called with the EFFECTIVE configuration (the
 * connection URL, if any, has already been merged into host/port/database/user) and it runs only when the application is in
 * a test environment or the target is the dedicated test database. In that case:
 *   1. the effective configuration must pass the static disposable checks — otherwise nothing is contacted and it throws;
 *   2. only then is the connection opened, and the marker is read through the very connection that was opened; if it does
 *      not equal the runner's token the connection is dropped and it throws.
 * Outside those contexts (production, development) it is a transparent pass-through.
 */
class GuardedPostgresConnector extends PostgresConnector
{
    /** @param  array<string, mixed>  $config */
    public function connect(array $config)
    {
        if (! DisposableDatabaseGuard::appliesToConnection($this->environment(), $config)) {
            return $this->open($config);
        }

        $token = DisposableDatabaseGuard::token();
        $violations = DisposableDatabaseGuard::staticViolations($config, $token, DisposableDatabaseGuard::context($this->configurationCached()));
        if ($violations !== []) {
            throw new RuntimeException('Refusing to connect to this PostgreSQL target: '.implode('; ', $violations).'.');
        }

        $pdo = $this->open($config);
        $marker = $pdo->query("select shobj_description(oid, 'pg_database') from pg_database where datname = current_database()")->fetchColumn();
        if (! is_string($marker) || ! hash_equals(DisposableDatabaseGuard::MARKER_PREFIX.$token, $marker)) {
            unset($pdo);
            throw new RuntimeException('Refusing to use this PostgreSQL connection: the database has no matching disposable marker (it is not the throw-away container).');
        }

        return $pdo;
    }

    /** Opens the connection exactly as the framework does. Separate so tests can prove a refused target is never opened. */
    protected function open(array $config): PDO
    {
        return parent::connect($config);
    }

    protected function environment(): string
    {
        return (string) app()->environment();
    }

    protected function configurationCached(): bool
    {
        return app()->configurationIsCached();
    }
}
