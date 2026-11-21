<?php

namespace Tests;

use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Models\Business;
use App\Support\Testing\DisposableDatabaseGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Every restaurant is pay-as-you-go and is approved with a 14-day free trial and its PAYG pricing. With $paygFixtureDefaults on, a fixture that
     * creates an already-approved restaurant without trial dates gets exactly what approval would have given it, so its orders
     * follow the real PAYG path. Fixtures that set trial dates themselves, or are not approved, are left alone.
     */
    /** A test whose restaurants must be approved the way production approves them (14-day trial + PAYG price) sets this to true. */
    protected bool $paygFixtureDefaults = false;

    protected function setUp(): void
    {
        parent::setUp();

        Business::created(function (Business $business): void {
            if (! $this->paygFixtureDefaults) {
                return;
            }
            $business = Business::withoutGlobalScopes()->find($business->id) ?? $business; // picks up column defaults (approval_status)
            if ($business->approval_status !== 'approved' || $business->trial_started_at !== null || $business->trial_ends_at !== null) {
                return;
            }
            $approvedAt = now()->startOfSecond();
            $business->forceFill(['trial_started_at' => $approvedAt, 'trial_ends_at' => $approvedAt->copy()->addDays(14)])->saveQuietly();
            app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approvedAt, $approvedAt->copy()->addDays(14));
        });
    }

    public function createApplication()
    {
        $app = parent::createApplication();

        $driver = (string) $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$driver}.database");

        $isolated = ($driver === 'sqlite' && $database === ':memory:')
            || ($driver === 'pgsql' && is_string($database) && preg_match('/^orderpilot_[a-z0-9_]+_test$/i', $database) === 1);

        if ($driver === 'pgsql') {
            // Fail closed: a PostgreSQL test run needs the verified throw-away container, not just a plausible database name,
            // and no URL, cached config or read/write hosts may redirect it.
            static $verified = null;
            $connection = (array) $app['config']->get('database.connections.pgsql');
            $context = DisposableDatabaseGuard::context($app->configurationIsCached());
            $key = serialize([$connection, $context]);
            if ($verified !== $key) {
                DisposableDatabaseGuard::assertDisposable($connection, DisposableDatabaseGuard::token(), DisposableDatabaseGuard::liveProbe($connection, 'pgsql'), $context);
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
