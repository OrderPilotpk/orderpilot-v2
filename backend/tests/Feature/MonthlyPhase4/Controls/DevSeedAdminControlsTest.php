<?php

namespace Tests\Feature\MonthlyPhase4\Controls;

use App\Models\Business;
use App\Models\BusinessSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The local-only controls seeder: refused outside local/testing, and its subscriptions come from the real service. */
class DevSeedAdminControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_refuses_outside_local_and_testing(): void
    {
        foreach (['production', 'staging'] as $env) {
            config(['app.env' => $env]);
            $this->artisan('dev:seed-monthly-admin-controls')->assertFailed();
        }
        $this->assertSame(0, Business::query()->count());
    }

    public function test_seeds_one_unsubscribed_monthly_two_covered_monthly_and_one_payg_restaurant_once(): void
    {
        $this->artisan('dev:seed-monthly-admin-controls', ['--tag' => 'ut'])->assertSuccessful();
        $this->assertSame(4, Business::query()->where('name', 'like', 'ut %')->count());
        $this->assertSame(2, BusinessSubscription::query()->count());
        $this->assertSame(2, \App\Models\SubscriptionPeriod::query()->where('source', 'complimentary')->count());
        $this->artisan('dev:seed-monthly-admin-controls', ['--tag' => 'ut'])->assertFailed();          // never seeds twice
        $this->assertSame(4, Business::query()->where('name', 'like', 'ut %')->count());
    }
}
