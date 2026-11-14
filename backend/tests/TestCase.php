<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $driver = (string) $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$driver}.database");

        $isolated = ($driver === 'sqlite' && $database === ':memory:')
            || ($driver === 'pgsql' && is_string($database) && preg_match('/^orderpilot_[a-z0-9_]+_test$/i', $database) === 1);

        if ($driver === 'pgsql' && $isolated) {
            // Fail closed: a PostgreSQL test run needs the verified throw-away container, not just a plausible database name.
            static $verified = null;
            $connection = (array) $app['config']->get('database.connections.pgsql');
            $key = serialize([$connection['host'] ?? null, $connection['port'] ?? null, $connection['database'] ?? null]);
            if ($verified !== $key) {
                \App\Support\Testing\DisposableDatabaseGuard::assertDisposable($connection, env('DISPOSABLE_PG_TOKEN'), \App\Support\Testing\DisposableDatabaseGuard::liveProbe($connection));
                $verified = $key;
            }
        }

        if (! $isolated) {
            throw new \RuntimeException(sprintf(
                'Tests refused unsafe database configuration: driver=%s database=%s',
                $driver,
                is_scalar($database) ? (string) $database : get_debug_type($database),
            ));
        }

        return $app;
    }

    /**
     * Bind AiLlmClient to GeminiLlmClient for non-provider-routing feature tests
     * that utilize Http::fake(['generativelanguage.googleapis.com/*']) fixtures.
     */
    protected function bindDeterministicGeminiRuntimeForNonProviderTest(): void
    {
        $this->app->bind(
            \App\Domain\AI\Contracts\AiLlmClient::class,
            \App\Domain\AI\Clients\GeminiLlmClient::class
        );
    }
}
