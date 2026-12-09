<?php

namespace Tests\Feature;

use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevSeedMonthlyIntegrationCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_outside_local_and_testing_environments(): void
    {
        foreach (['production', 'staging'] as $env) {
            config(['app.env' => $env]);
            $this->artisan('dev:seed-monthly-integration', ['--password' => 'x-Test-1234'])->assertFailed();
        }
        $this->assertSame(0, Business::withoutGlobalScopes()->count());
    }

    public function test_it_seeds_through_the_services_in_a_testing_environment(): void
    {
        config(['app.env' => 'testing']);
        $this->artisan('dev:seed-monthly-integration', ['--password' => 'x-Test-1234', '--only' => 'lock,terms,payg'])->assertSuccessful();

        $terms = \App\Models\SubscriptionInvoice::query()->where('kind', 'renewal')->first();
        $this->assertNotNull($terms);
        $this->assertTrue((bool) $terms->terms_changed);
        $this->assertSame(3, Business::withoutGlobalScopes()->count());
    }
}
