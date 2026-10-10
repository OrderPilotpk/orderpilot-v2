<?php

namespace Tests;

use App\Domain\Billing\BillingContractService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function provisionPayPerOrderContract(Business $business, ?CarbonInterface $effectiveFrom = null): void
    {
        app(BillingContractService::class)->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            $effectiveFrom ?? now()->subYear(),
            'Explicit PPO contract for commercial billing test fixture',
        );
    }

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
