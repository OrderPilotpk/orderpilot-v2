<?php

namespace Tests\Feature;

use App\Support\Testing\DisposableDatabaseGuard as Guard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Destructive Artisan commands, invoked through the REAL kernel (Artisan::call), under APP_ENV=testing — where Laravel
 * dispatches no CommandStarting event — must never open a database that is not disposable. The enforcement point is the
 * guarded connector of each driver. Every refusal here also proves the target was left alone: a SQLite file keeps its sentinel
 * row and gains no table, a missing file is not created, and server targets (unreachable on purpose) raise OUR refusal rather
 * than a connection error.
 */
class TestEnvironmentDatabaseGuardTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment(), 'this test documents the APP_ENV=testing situation');
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'op-guard-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return list<array{string, array<string, mixed>}> */
    private function refusedTargets(): array
    {
        return [
            // No foreign_key_constraints key: Laravel then never opens a connection for db:wipe and TRUNCATES the file directly.
            ['sqlite_file', ['driver' => 'sqlite', 'database' => $this->dir.DIRECTORY_SEPARATOR.'existing.sqlite', 'prefix' => '']],
            ['sqlite_file_fk', ['driver' => 'sqlite', 'database' => $this->dir.DIRECTORY_SEPARATOR.'existing.sqlite', 'prefix' => '', 'foreign_key_constraints' => true]],
            ['sqlite_missing', ['driver' => 'sqlite', 'database' => $this->dir.DIRECTORY_SEPARATOR.'missing.sqlite', 'prefix' => '', 'foreign_key_constraints' => true]],
            ['mysql_other', ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'prod', 'username' => 'u', 'password' => 'p', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '']],
            ['mariadb_other', ['driver' => 'mariadb', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'prod', 'username' => 'u', 'password' => 'p', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '']],
            ['sqlsrv_other', ['driver' => 'sqlsrv', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'prod', 'username' => 'u', 'password' => 'p', 'charset' => 'utf8', 'prefix' => '']],
        ];
    }

    private function sentinelFile(): string
    {
        $path = $this->dir.DIRECTORY_SEPARATOR.'existing.sqlite';
        $pdo = new PDO('sqlite:'.$path);
        $pdo->exec('create table sentinel (id integer primary key, note text)');
        $pdo->exec("insert into sentinel (note) values ('keep me')");

        return $path;
    }

    public function test_destructive_commands_with_another_connection_are_refused_before_anything_is_opened(): void
    {
        $this->sentinelFile();
        foreach ($this->refusedTargets() as [$name, $config]) {
            config(["database.connections.{$name}" => $config]);
        }

        foreach ($this->refusedTargets() as [$name]) {
            foreach (['migrate:fresh', 'db:wipe', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'migrate', 'db:seed'] as $command) {
                try {
                    Artisan::call($command, ['--database' => $name, '--force' => true]);
                    $this->fail("{$command} --database={$name} must be refused");
                } catch (RuntimeException $e) {
                    $this->assertStringContainsString('Refusing to connect', $e->getMessage(), "{$command} --database={$name}");
                }
            }
        }

        // Nothing was touched: the file database is intact and gained nothing; the missing file was not created.
        $pdo = new PDO('sqlite:'.$this->dir.DIRECTORY_SEPARATOR.'existing.sqlite');
        clearstatcache();
        $this->assertGreaterThan(0, filesize($this->dir.DIRECTORY_SEPARATOR.'existing.sqlite'), 'the file was not truncated');
        $this->assertSame([['keep me']], array_map(fn ($r) => [$r['note']], $pdo->query('select note from sentinel')->fetchAll(PDO::FETCH_ASSOC)));
        $this->assertSame(['sentinel'], $pdo->query("select name from sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertFileDoesNotExist($this->dir.DIRECTORY_SEPARATOR.'missing.sqlite');
    }

    public function test_a_connection_url_cannot_turn_the_memory_database_into_a_file(): void
    {
        $path = $this->sentinelFile();
        // The effective config after Laravel merged a sqlite URL: a file path in place of :memory:.
        config(['database.connections.url_file' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not an in-memory database');
        Artisan::call('db:wipe', ['--database' => 'url_file', '--force' => true]);
    }

    public function test_safe_in_memory_sqlite_operations_remain_functional(): void
    {
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]), 'default :memory:');
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('migrations'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--database' => 'sqlite', '--force' => true]), 'explicit --database naming the same memory connection');
        $this->assertSame(0, Artisan::call('migrate:status'));
        $this->assertSame(0, Artisan::call('db:wipe', ['--force' => true]));
    }

    public function test_the_connector_guard_does_not_apply_outside_test_environments(): void
    {
        foreach (['production', 'staging', 'local'] as $environment) {
            $this->assertSame([], Guard::nonPostgresViolations($environment, ['driver' => 'mysql', 'host' => 'db.internal']), $environment);
            $this->assertSame([], Guard::nonPostgresViolations($environment, ['driver' => 'sqlite', 'database' => '/data/app.sqlite']), $environment);
        }
        foreach (Guard::TEST_ENVIRONMENTS as $environment) {
            $this->assertSame([], Guard::nonPostgresViolations($environment, ['driver' => 'sqlite', 'database' => ':memory:']));
            $this->assertSame([], Guard::nonPostgresViolations($environment, ['driver' => 'sqlite', 'database' => 'file:x?mode=memory&cache=shared']));
            $this->assertNotSame([], Guard::nonPostgresViolations($environment, ['driver' => 'sqlite', 'database' => 'database/database.sqlite']));
            $this->assertNotSame([], Guard::nonPostgresViolations($environment, ['driver' => 'sqlite', 'database' => 'file:/data/x.sqlite']));
            $this->assertNotSame([], Guard::nonPostgresViolations($environment, ['driver' => 'mysql']));
        }
    }
}
