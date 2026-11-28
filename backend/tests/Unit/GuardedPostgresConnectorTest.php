<?php

namespace Tests\Unit;

use App\Support\Testing\DisposableDatabaseGuard as Guard;
use App\Support\Testing\GuardedPostgresConnector;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The connector is the choke point that works in EVERY environment (Laravel dispatches no CommandStarting event when
 * APP_ENV=testing). Here it is exercised without any database: `open()` — the only code that would contact a server — is
 * replaced by a spy, so every refusal also proves the target was never contacted.
 */
class GuardedPostgresConnectorTest extends TestCase
{
    private const TOKEN = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        putenv('DISPOSABLE_PG_TOKEN='.self::TOKEN);
        $_SERVER['DISPOSABLE_PG_TOKEN'] = self::TOKEN;
        foreach (['DB_URL', 'DATABASE_URL'] as $key) {
            putenv($key);
            unset($_SERVER[$key], $_ENV[$key]);
        }
    }

    protected function tearDown(): void
    {
        putenv('DISPOSABLE_PG_TOKEN');
        unset($_SERVER['DISPOSABLE_PG_TOKEN']);
        foreach (['DB_URL', 'DATABASE_URL'] as $key) {
            putenv($key);
            unset($_SERVER[$key], $_ENV[$key]);
        }
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function good(array $override = []): array
    {
        return array_merge(['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 55432, 'database' => 'orderpilot_concurrency_test', 'username' => 'orderpilot_test', 'password' => 'x'], $override);
    }

    private function connector(string $env, ?string $marker = Guard::MARKER_PREFIX.self::TOKEN, bool $cached = false): object
    {
        return new class($env, $marker, $cached) extends GuardedPostgresConnector
        {
            public int $opened = 0;

            public function __construct(private string $env, private ?string $marker, private bool $cached) {}

            protected function open(array $config): PDO
            {
                $this->opened++;
                $pdo = new PDO('sqlite::memory:');
                $pdo->exec('create table pg_database (oid integer, datname text, marker text)');
                // The connector asks Postgres for the comment; emulate by registering a function with the same result shape.
                $marker = $this->marker;
                $pdo->sqliteCreateFunction('shobj_description', fn () => $marker);
                $pdo->sqliteCreateFunction('current_database', fn () => 'orderpilot_concurrency_test');
                $pdo->exec("insert into pg_database values (1, 'orderpilot_concurrency_test', null)");

                return $pdo;
            }

            protected function environment(): string
            {
                return $this->env;
            }

            protected function configurationCached(): bool
            {
                return $this->cached;
            }
        };
    }

    public function test_an_unsafe_effective_target_is_refused_before_any_contact_in_every_test_environment(): void
    {
        // The EFFECTIVE config after Laravel merged a DB_URL: safe-looking fields replaced by the URL's host/port/database.
        $effectiveFromUnsafeUrl = $this->good(['host' => 'prod.example.com', 'port' => 5432, 'database' => 'orderpilot']);

        foreach (['testing', 'pgsql.testing'] as $env) {
            foreach ([$this->good(['port' => 5432]), $effectiveFromUnsafeUrl, $this->good(['database' => 'orderpilot_other_test']), $this->good(['host' => '10.1.1.1'])] as $config) {
                $connector = $this->connector($env);
                try {
                    $connector->connect($config);
                    $this->fail('must be refused');
                } catch (RuntimeException $e) {
                    $this->assertStringContainsString('Refusing to connect', $e->getMessage());
                }
                $this->assertSame(0, $connector->opened, "{$env}: a refused target must never be opened");
            }
        }
    }

    public function test_a_db_url_in_the_environment_is_refused_even_when_the_effective_fields_look_safe(): void
    {
        $_SERVER['DB_URL'] = 'postgres://u:p@127.0.0.1:55432/orderpilot_concurrency_test';
        $connector = $this->connector('testing');

        try {
            $connector->connect($this->good());
            $this->fail('must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('DB_URL is set', $e->getMessage());
        }
        $this->assertSame(0, $connector->opened);
    }

    public function test_missing_token_cached_config_and_read_write_hosts_are_refused_without_contact(): void
    {
        putenv('DISPOSABLE_PG_TOKEN');
        unset($_SERVER['DISPOSABLE_PG_TOKEN']);
        $a = $this->connector('testing');
        $this->expectRefusal(fn () => $a->connect($this->good()), 'DISPOSABLE_PG_TOKEN is missing');
        $this->assertSame(0, $a->opened);

        $_SERVER['DISPOSABLE_PG_TOKEN'] = self::TOKEN;
        $b = $this->connector('testing', cached: true);
        $this->expectRefusal(fn () => $b->connect($this->good()), 'configuration is cached');
        $this->assertSame(0, $b->opened);

        $c = $this->connector('testing');
        $this->expectRefusal(fn () => $c->connect($this->good(['read' => ['host' => ['10.0.0.1']]])), "defines 'read'");
        $this->assertSame(0, $c->opened);
    }

    public function test_a_statically_safe_target_without_the_matching_marker_is_opened_then_dropped(): void
    {
        foreach ([null, '', 'a local service has no marker', Guard::MARKER_PREFIX.'other-token-000000000000'] as $marker) {
            $connector = $this->connector('pgsql.testing', $marker);
            $this->expectRefusal(fn () => $connector->connect($this->good()), 'no matching disposable marker');
        }
    }

    public function test_the_verified_disposable_container_connects(): void
    {
        $connector = $this->connector('pgsql.testing');

        $this->assertInstanceOf(PDO::class, $connector->connect($this->good()));
        $this->assertSame(1, $connector->opened);
    }

    public function test_outside_test_contexts_the_connector_is_a_transparent_pass_through(): void
    {
        // Production / development databases are not ours to police: no token, port 5432, any name.
        putenv('DISPOSABLE_PG_TOKEN');
        unset($_SERVER['DISPOSABLE_PG_TOKEN']);
        foreach (['production', 'staging', 'local'] as $env) {
            $connector = $this->connector($env);
            $connector->connect(['driver' => 'pgsql', 'host' => 'db.internal', 'port' => 5432, 'database' => 'orderpilot', 'username' => 'app']);
            $this->assertSame(1, $connector->opened, $env);
        }
        // ...except the dedicated test database name, which is never opened unverified, wherever it is.
        $connector = $this->connector('production');
        $this->expectRefusal(fn () => $connector->connect($this->good(['port' => 5432])), 'Refusing to connect');
        $this->assertSame(0, $connector->opened);
    }

    private function expectRefusal(\Closure $call, string $contains): void
    {
        try {
            $call();
            $this->fail('expected a refusal containing: '.$contains);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
        }
    }
}
