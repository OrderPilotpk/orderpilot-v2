<?php

namespace Tests\Unit;

use App\Support\Testing\DisposableDatabaseGuard as Guard;
use Closure;
use Illuminate\Console\Events\CommandStarting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Pure tests: no database is contacted, ever. Every rejection test also proves the probe (the only code that would open a
 * connection) was never invoked, i.e. a rejected host/port/database/URL/connection is never connected to.
 */
class DisposableDatabaseGuardTest extends TestCase
{
    private const TOKEN = '0123456789abcdef0123456789abcdef';

    /** @return array<string, mixed> */
    private function good(array $override = []): array
    {
        return array_merge(['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 55432, 'database' => 'orderpilot_concurrency_test', 'username' => 'orderpilot_test', 'password' => 'x', 'url' => ''], $override);
    }

    /** @return array<string, mixed> */
    private function memory(): array
    {
        return ['driver' => 'sqlite', 'database' => ':memory:', 'url' => ''];
    }

    private function event(string $command, array|string $argv = []): CommandStarting
    {
        $input = is_array($argv) && array_is_list($argv)
            ? new ArgvInput(array_merge(['artisan', $command], $argv))
            : new ArrayInput((array) $argv);

        return new CommandStarting($command, $input, new NullOutput);
    }

    /**
     * Runs guardCommand with the given connection table and a spy probe; returns [thrown message|null, probeWasCalled].
     *
     * @param  array<string, array<string, mixed>>  $connections
     * @return array{0: ?string, 1: bool}
     */
    private function guard(CommandStarting $event, string $env, string $default, array $connections, ?string $token = self::TOKEN, array $context = [], string $marker = Guard::MARKER_PREFIX.self::TOKEN): array
    {
        $called = false;
        $probeFactory = function () use (&$called, $marker): Closure {
            return function () use (&$called, $marker) {
                $called = true;

                return $marker;
            };
        };
        try {
            Guard::guardCommand($event, $env, $default, fn (string $n): ?array => $connections[$n] ?? null, $token, $context, $probeFactory);
        } catch (RuntimeException $e) {
            return [$e->getMessage(), $called];
        }

        return [null, $called];
    }

    // ---- static target checks --------------------------------------------------------------------------------------------

    /** @return array<string, array{0: array<string, mixed>, 1: ?string, 2: array<string, mixed>}> */
    public static function rejected(): array
    {
        $base = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 55432, 'database' => 'orderpilot_concurrency_test', 'username' => 'orderpilot_test', 'url' => ''];
        $t = self::TOKEN;

        return [
            'local service port 5432' => [array_merge($base, ['port' => 5432]), $t, []],
            'string port 5432' => [array_merge($base, ['port' => '5432']), $t, []],
            'other well-known port 5433' => [array_merge($base, ['port' => 5433]), $t, []],
            'port just below range' => [array_merge($base, ['port' => 54999]), $t, []],
            'port just above range' => [array_merge($base, ['port' => 56000]), $t, []],
            'missing port' => [array_diff_key($base, ['port' => 1]), $t, []],
            'remote host' => [array_merge($base, ['host' => 'db.example.com']), $t, []],
            'private network host' => [array_merge($base, ['host' => '10.0.0.5']), $t, []],
            'empty host' => [array_merge($base, ['host' => '']), $t, []],
            'host list' => [array_merge($base, ['host' => ['127.0.0.1', 'db.example.com']]), $t, []],
            'production-like database' => [array_merge($base, ['database' => 'orderpilot']), $t, []],
            'other test database name' => [array_merge($base, ['database' => 'orderpilot_other_test']), $t, []],
            'wrong user' => [array_merge($base, ['username' => 'postgres']), $t, []],
            'wrong driver' => [array_merge($base, ['driver' => 'mysql']), $t, []],
            'no token' => [$base, null, []],
            'short token' => [$base, 'abc', []],
            // DB_URL: safe individual fields, but a URL that Laravel would apply on top of them
            'connection url pointing at the local service' => [array_merge($base, ['url' => 'postgresql://orderpilot_test:x@127.0.0.1:5432/orderpilot_concurrency_test']), $t, []],
            'connection url pointing at another database' => [array_merge($base, ['url' => 'postgres://u:p@prod.example.com:5432/orderpilot']), $t, []],
            'DB_URL in the environment' => [$base, $t, ['DB_URL' => 'postgresql://u:p@127.0.0.1:5432/orderpilot']],
            'DATABASE_URL in the environment' => [$base, $t, ['DATABASE_URL' => 'postgres://u:p@prod/db']],
            'cached configuration' => [$base, $t, ['config_cached' => true]],
            'read hosts' => [array_merge($base, ['read' => ['host' => ['10.0.0.9']]]), $t, []],
            'write hosts' => [array_merge($base, ['write' => ['host' => ['10.0.0.9']]]), $t, []],
        ];
    }

    #[DataProvider('rejected')]
    public function test_a_rejected_target_is_refused_and_never_connected_to(array $connection, ?string $token, array $context): void
    {
        $probed = false;
        $probe = function () use (&$probed) {
            $probed = true;

            return Guard::MARKER_PREFIX.self::TOKEN;
        };

        $this->assertNotSame([], Guard::violations($connection, $token, $probe, $context));
        $this->assertFalse($probed, 'a rejected target must not be contacted');

        $this->expectException(RuntimeException::class);
        Guard::assertDisposable($connection, $token, $probe, $context);
    }

    public function test_empty_url_values_are_not_a_url(): void
    {
        $this->assertSame([], Guard::staticViolations($this->good(['url' => '']), self::TOKEN, ['DB_URL' => '', 'DATABASE_URL' => null, 'config_cached' => false]));
        $this->assertSame([], Guard::staticViolations($this->good(['url' => null]), self::TOKEN, ['DB_URL' => '  ']));
    }

    public function test_the_verified_container_is_accepted_only_with_the_matching_marker(): void
    {
        $this->assertSame([], Guard::violations($this->good(), self::TOKEN, fn () => Guard::MARKER_PREFIX.self::TOKEN));

        foreach ([null, '', 'orderpilot-disposable-test-db:other-token-0000000000', 'some unrelated comment', 'effective connection differs from the verified target'] as $marker) {
            $violations = Guard::violations($this->good(), self::TOKEN, fn () => $marker);
            $this->assertNotSame([], $violations, 'marker '.var_export($marker, true).' must be refused');
        }
    }

    public function test_an_unreachable_or_unidentifiable_target_is_refused(): void
    {
        $violations = Guard::violations($this->good(), self::TOKEN, function () {
            throw new RuntimeException('connection refused');
        });

        $this->assertStringContainsString('could not be identified', $violations[0]);
    }

    public function test_the_port_range_boundaries_are_inclusive(): void
    {
        foreach ([55000, 55999] as $port) {
            $this->assertSame([], Guard::staticViolations($this->good(['port' => $port]), self::TOKEN));
        }
    }

    // ---- which commands are guarded ---------------------------------------------------------------------------------------

    public function test_every_schema_or_destructive_command_is_guarded_in_test_contexts(): void
    {
        foreach (Guard::GUARDED as $command) {
            $this->assertTrue(Guard::shouldGuardCommand($command, 'pgsql.testing', $this->good()), $command);
            $this->assertTrue(Guard::shouldGuardCommand($command, 'testing', $this->memory()), $command);
            // Outside a test environment the dedicated test database name (or a URL naming it) is still never touched unverified.
            $this->assertTrue(Guard::shouldGuardCommand($command, 'local', $this->good()), $command);
            $this->assertTrue(Guard::shouldGuardCommand($command, 'local', ['driver' => 'pgsql', 'database' => 'x', 'url' => 'postgres://u@h/orderpilot_concurrency_test']), $command);
            // An explicit --database naming an undefined connection is always examined.
            $this->assertTrue(Guard::shouldGuardCommand($command, 'local', null, true), $command);
        }
        foreach (Guard::DESTRUCTIVE as $command) {
            $this->assertContains($command, Guard::GUARDED);
        }
        $this->assertFalse(Guard::shouldGuardCommand('migrate:status', 'pgsql.testing', $this->good()), 'read-only commands are not guarded');
        $this->assertFalse(Guard::shouldGuardCommand('migrate:fresh', 'local', ['driver' => 'pgsql', 'database' => 'dev_db', 'url' => '']), 'a developer database outside a test context is not ours to police');
        $this->assertFalse(Guard::shouldGuardCommand(null, 'testing', $this->good()));
    }

    // ---- the connection a command REALLY uses (negative controls) --------------------------------------------------------

    public function test_the_command_listener_refuses_migrate_fresh_on_port_5432_without_contacting_it(): void
    {
        [$error, $probed] = $this->guard($this->event('migrate:fresh'), 'pgsql.testing', 'pgsql', ['pgsql' => $this->good(['port' => 5432])]);

        $this->assertStringContainsString('outside the disposable range', (string) $error);
        $this->assertFalse($probed);
    }

    public function test_safe_individual_fields_with_an_unsafe_db_url_are_refused_without_contacting_anything(): void
    {
        $connections = ['pgsql' => $this->good(['url' => 'postgresql://orderpilot_test:x@127.0.0.1:5432/orderpilot_concurrency_test'])];

        [$error, $probed] = $this->guard($this->event('migrate:fresh'), 'pgsql.testing', 'pgsql', $connections);
        $this->assertStringContainsString('url', (string) $error);
        $this->assertFalse($probed, 'the unsafe target must not be contacted');

        // The same when the URL only arrives through the environment (config says nothing).
        [$error, $probed] = $this->guard($this->event('db:wipe'), 'pgsql.testing', 'pgsql', ['pgsql' => $this->good()], self::TOKEN, ['DB_URL' => 'postgres://u:p@prod.example.com:5432/orderpilot']);
        $this->assertStringContainsString('DB_URL', (string) $error);
        $this->assertFalse($probed);
    }

    public function test_default_sqlite_with_database_pgsql_does_not_bypass_the_guard(): void
    {
        $connections = ['sqlite' => $this->memory(), 'pgsql' => $this->good(['port' => 5432])];

        foreach ([['--database=pgsql'], ['--database', 'pgsql'], ['--force', '--database=pgsql']] as $argv) {
            [$error, $probed] = $this->guard($this->event('migrate:fresh', $argv), 'testing', 'sqlite', $connections);
            $this->assertStringContainsString("connection 'pgsql'", (string) $error, json_encode($argv));
            $this->assertFalse($probed);
        }
        [$error] = $this->guard($this->event('db:wipe', ['--database' => 'pgsql']), 'testing', 'sqlite', $connections);
        $this->assertNotNull($error, 'ArrayInput form');

        // Without the option the default SQLite :memory: target is fine.
        $this->assertSame([null, false], $this->guard($this->event('migrate:fresh'), 'testing', 'sqlite', $connections));
    }

    public function test_default_sqlite_with_database_pgsql_pointing_at_an_unmarked_database_is_refused_after_the_marker_check(): void
    {
        // Static checks pass (safe port, names, token) but the database is not the marked container.
        $connections = ['sqlite' => $this->memory(), 'pgsql' => $this->good()];
        [$error, $probed] = $this->guard($this->event('migrate:fresh', ['--database=pgsql']), 'testing', 'sqlite', $connections, self::TOKEN, [], 'a local service has no marker');

        $this->assertStringContainsString('no matching disposable marker', (string) $error);
        $this->assertTrue($probed, 'only a target that passed the static checks is asked for its marker');
    }

    public function test_a_verified_disposable_default_with_another_database_option_is_refused(): void
    {
        $connections = ['pgsql' => $this->good(), 'mysql' => ['driver' => 'mysql', 'database' => 'prod', 'url' => ''], 'sqlite_file' => ['driver' => 'sqlite', 'database' => '/data/prod.sqlite', 'url' => '']];

        foreach (['other', 'mysql', 'sqlite_file'] as $name) {
            [$error, $probed] = $this->guard($this->event('migrate:fresh', ["--database={$name}"]), 'pgsql.testing', 'pgsql', $connections);
            $this->assertNotNull($error, $name);
            $this->assertFalse($probed, "{$name}: the verified marker must not authorise a different connection");
        }
        $this->assertStringContainsString("connection 'other' is not defined", (string) $this->guard($this->event('migrate:fresh', ['--database=other']), 'pgsql.testing', 'pgsql', $connections)[0]);
    }

    public function test_missing_or_incorrect_token_and_marker_refuse_through_the_command_path(): void
    {
        $connections = ['pgsql' => $this->good()];

        [$error, $probed] = $this->guard($this->event('migrate:fresh'), 'pgsql.testing', 'pgsql', $connections, null);
        $this->assertStringContainsString('DISPOSABLE_PG_TOKEN is missing', (string) $error);
        $this->assertFalse($probed);

        [$error, $probed] = $this->guard($this->event('migrate:fresh'), 'pgsql.testing', 'pgsql', $connections, 'short');
        $this->assertNotNull($error);
        $this->assertFalse($probed);

        foreach ([Guard::MARKER_PREFIX.'a-different-token-000000000000', '', 'effective connection differs from the verified target'] as $marker) {
            [$error] = $this->guard($this->event('migrate:fresh'), 'pgsql.testing', 'pgsql', $connections, self::TOKEN, [], $marker);
            $this->assertStringContainsString('marker', (string) $error);
        }
    }

    public function test_the_correct_disposable_container_still_works(): void
    {
        $connections = ['pgsql' => $this->good(['port' => 55123])];

        foreach (['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe', 'migrate', 'db:seed'] as $command) {
            $this->assertSame([null, true], $this->guard($this->event($command), 'pgsql.testing', 'pgsql', $connections), $command);
        }
        // An explicit option naming the very same, verified connection is the same target.
        $this->assertSame([null, true], $this->guard($this->event('migrate:fresh', ['--database=pgsql', '--force']), 'pgsql.testing', 'pgsql', $connections));
    }

    public function test_the_effective_connection_must_agree_with_the_verified_fields(): void
    {
        // The probe built by liveProbe() returns a mismatch string when the framework connection reports another marker;
        // that string can never equal the token marker, so the target is refused.
        $violations = Guard::violations($this->good(), self::TOKEN, fn () => 'effective connection differs from the verified target');

        $this->assertStringContainsString('no matching disposable marker', $violations[0]);
    }
}
