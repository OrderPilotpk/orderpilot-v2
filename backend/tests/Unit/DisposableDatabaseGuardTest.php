<?php

namespace Tests\Unit;

use App\Support\Testing\DisposableDatabaseGuard as Guard;
use Illuminate\Console\Events\CommandStarting;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Pure tests: no database is contacted. Every rejection test also proves the live probe was never invoked, i.e. a rejected
 * host/port/database is never connected to.
 */
class DisposableDatabaseGuardTest extends TestCase
{
    private const TOKEN = '0123456789abcdef0123456789abcdef';

    private function good(array $override = []): array
    {
        return array_merge(['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 55432, 'database' => 'orderpilot_concurrency_test', 'username' => 'orderpilot_test', 'password' => 'x'], $override);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: ?string}> */
    public static function rejected(): array
    {
        $base = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 55432, 'database' => 'orderpilot_concurrency_test', 'username' => 'orderpilot_test'];

        return [
            'local service port 5432' => [array_merge($base, ['port' => 5432]), self::TOKEN],
            'string port 5432' => [array_merge($base, ['port' => '5432']), self::TOKEN],
            'other well-known port 5433' => [array_merge($base, ['port' => 5433]), self::TOKEN],
            'port just below range' => [array_merge($base, ['port' => 54999]), self::TOKEN],
            'port just above range' => [array_merge($base, ['port' => 56000]), self::TOKEN],
            'missing port' => [array_diff_key($base, ['port' => 1]), self::TOKEN],
            'remote host' => [array_merge($base, ['host' => 'db.example.com']), self::TOKEN],
            'private network host' => [array_merge($base, ['host' => '10.0.0.5']), self::TOKEN],
            'empty host' => [array_merge($base, ['host' => '']), self::TOKEN],
            'production-like database' => [array_merge($base, ['database' => 'orderpilot']), self::TOKEN],
            'other test database name' => [array_merge($base, ['database' => 'orderpilot_other_test']), self::TOKEN],
            'wrong user' => [array_merge($base, ['username' => 'postgres']), self::TOKEN],
            'wrong driver' => [array_merge($base, ['driver' => 'mysql']), self::TOKEN],
            'no token' => [$base, null],
            'short token' => [$base, 'abc'],
        ];
    }

    /** @dataProvider rejected */
    public function test_a_rejected_target_is_refused_and_never_connected_to(array $connection, ?string $token): void
    {
        $probed = false;
        $probe = function () use (&$probed) {
            $probed = true;

            return Guard::MARKER_PREFIX.self::TOKEN;
        };

        $this->assertNotSame([], Guard::violations($connection, $token, $probe));
        $this->assertFalse($probed, 'a rejected target must not be contacted');

        $this->expectException(RuntimeException::class);
        Guard::assertDisposable($connection, $token, $probe);
    }

    public function test_the_verified_container_is_accepted_only_with_the_matching_marker(): void
    {
        $this->assertSame([], Guard::violations($this->good(), self::TOKEN, fn () => Guard::MARKER_PREFIX.self::TOKEN));

        foreach ([null, '', 'orderpilot-disposable-test-db:other-token-0000000000', 'some unrelated comment'] as $marker) {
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

    public function test_destructive_commands_are_guarded_in_test_contexts_and_for_the_test_database_name(): void
    {
        $local = ['database' => 'orderpilot_concurrency_test'];
        foreach (Guard::DESTRUCTIVE as $command) {
            $this->assertTrue(Guard::shouldGuardCommand($command, 'pgsql.testing', 'pgsql', ['database' => 'anything']), $command);
            $this->assertTrue(Guard::shouldGuardCommand($command, 'testing', 'pgsql', ['database' => 'anything']), $command);
            // Even outside a test environment, the dedicated test database name is never wiped unverified.
            $this->assertTrue(Guard::shouldGuardCommand($command, 'local', 'pgsql', $local), $command);
        }
        $this->assertFalse(Guard::shouldGuardCommand('migrate', 'pgsql.testing', 'pgsql', $local), 'additive migrate is not destructive');
        $this->assertFalse(Guard::shouldGuardCommand('migrate:fresh', 'testing', 'sqlite', ['database' => ':memory:']), 'sqlite :memory: is unaffected');
        $this->assertFalse(Guard::shouldGuardCommand(null, 'testing', 'pgsql', $local));
    }

    public function test_the_command_listener_refuses_migrate_fresh_on_port_5432_without_connecting(): void
    {
        $event = new CommandStarting('migrate:fresh', new ArrayInput([]), new NullOutput);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the disposable range');
        // The static checks fail first, so no connection to 5432 is attempted (liveProbe is never invoked).
        Guard::guardCommand($event, 'pgsql.testing', 'pgsql', $this->good(['port' => 5432]), self::TOKEN);
    }
}
