<?php

namespace Tests\Feature\MonthlyPhase3\Payments;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The local-only monthly seeder: refused outside local/testing, and it builds its restaurants through the real services. */
class DevSeedMonthlySubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_dev_seeder_refuses_to_run_outside_local_and_testing(): void
    {
        foreach (['production', 'staging'] as $env) {
            config(['app.env' => $env]);
            $this->artisan('dev:seed-monthly-subscription', ['--password' => 'x'])->assertFailed();
        }
        $this->assertSame(0, Business::query()->count());
    }

    public function test_the_dev_seeder_builds_active_grace_and_expired_restaurants_through_the_real_services(): void
    {
        $this->artisan('dev:seed-monthly-subscription', ['--password' => 'x', '--tag' => 'ut'])->assertSuccessful();

        $states = [];
        foreach (['active', 'grace', 'expired'] as $scenario) {
            $owner = User::query()->where('email', "owner-{$scenario}-ut@example.test")->firstOrFail();
            $business = Business::query()->findOrFail(BusinessMember::query()->where('user_id', $owner->id)->value('business_id'));
            $json = $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->getJson('/api/v1/billing/subscription')->assertOk()->json('data');
            $states[$scenario] = $json['subscription']['state'];
            $this->assertTrue($json['subscription']['flags']['invoice_open'], "{$scenario} has an open invoice to pay");
        }
        $this->assertSame(['active' => 'active', 'grace' => 'grace', 'expired' => 'expired'], $states);
    }
}
