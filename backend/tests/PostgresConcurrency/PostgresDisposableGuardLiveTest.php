<?php

namespace Tests\PostgresConcurrency;

use App\Support\Testing\DisposableDatabaseGuard as Guard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The guard wired into the real Artisan kernel, against the verified throw-away container (run through
 * scripts/disposable-pg-test.sh). Only refusals are exercised through Artisan: each refused command is rejected by the
 * CommandStarting listener BEFORE it can run, so nothing destructive executes against any rejected target.
 */
class PostgresDisposableGuardLiveTest extends TestCase
{
    public function test_the_effective_connection_is_the_marked_container_and_has_no_url(): void
    {
        $config = (array) config('database.connections.pgsql');

        $this->assertSame('', trim((string) ($config['url'] ?? '')), 'no connection URL may be in effect');
        $this->assertSame([], Guard::staticViolations($config, Guard::token(), Guard::context(app()->configurationIsCached())));
        $row = (array) DB::connection()->selectOne("select shobj_description(oid, 'pg_database') as marker, current_database() as db from pg_database where datname = current_database()");
        $this->assertSame(Guard::MARKER_PREFIX.Guard::token(), $row['marker'], 'Laravel really is connected to the marked container');
        $this->assertSame(Guard::DATABASE, $row['db']);
    }

    public function test_destructive_commands_with_another_connection_are_refused_by_the_real_listener(): void
    {
        foreach (['other', 'mysql', 'sqlite'] as $connection) {
            foreach (['migrate:fresh', 'db:wipe', 'migrate:refresh', 'migrate:reset'] as $command) {
                try {
                    Artisan::call($command, ['--database' => $connection, '--force' => true]);
                    $this->fail("{$command} --database={$connection} must be refused");
                } catch (RuntimeException $e) {
                    $this->assertStringContainsString('Refusing to run', $e->getMessage());
                    $this->assertStringContainsString("connection '{$connection}'", $e->getMessage());
                }
            }
        }
    }

    public function test_the_container_that_passed_verification_is_still_untouched_by_the_refusals(): void
    {
        // Refused commands did not run: the schema and the marker are intact, and read-only commands are not guarded.
        $this->assertTrue(Schema::hasTable('migrations'));
        $this->assertSame(0, Artisan::call('migrate:status'));
    }
}
