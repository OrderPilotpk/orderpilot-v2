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

        if (! $isolated) {
            throw new \RuntimeException(sprintf(
                'Tests refused unsafe database configuration: driver=%s database=%s',
                $driver,
                is_scalar($database) ? (string) $database : get_debug_type($database),
            ));
        }

        return $app;
    }
}
