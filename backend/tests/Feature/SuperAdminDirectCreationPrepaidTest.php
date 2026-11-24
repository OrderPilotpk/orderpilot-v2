<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A restaurant a SuperAdmin creates and activates directly gets the same commercial set-up as an approved registration. */
class SuperAdminDirectCreationPrepaidTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Plan::create([
            'id' => 'plan-business', 'name' => 'Business', 'slug' => 'business', 'price_monthly' => 99.00, 'price_yearly' => 990.00, 'currency' => 'PKR',
            'max_staff_users' => 10, 'max_monthly_conversations' => 10000, 'features' => [], 'is_active' => true, 'is_public' => true,
        ]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    private function create(string $email, bool $activate = true)
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/superadmin/businesses', [
            'name' => 'Direct Owner', 'email' => $email, 'password' => 'Password123!', 'business_name' => 'Direct Diner '.uniqid(),
            'business_type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'activate_immediately' => $activate, 'plan_id' => 'business',
        ]);
    }

    /** Creating a pending registration (no activation) stays available while the rollout is off. */
    public function test_with_the_rollout_off_a_pending_direct_creation_is_still_possible(): void
    {

        $id = $this->create('offpending@example.com', activate: false)->assertStatus(201)->json('data.id');

        $this->assertSame('pending', Business::findOrFail($id)->approval_status);
        $this->assertSame(0, DB::table('business_billing_pricing_versions')->where('business_id', $id)->count());
    }

    public function test_a_pending_direct_creation_gets_no_trial_and_no_pricing_until_it_is_approved(): void
    {
        $id = $this->create('pending-only@example.com', activate: false)->assertStatus(201)->json('data.id');

        $business = Business::findOrFail($id);
        $this->assertSame('pending', $business->approval_status);
        $this->assertNull($business->trial_started_at);
        $this->assertSame(0, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $id)->count());
    }

    private function assertNothingCreated(string $email, int $businesses): void
    {
        $this->assertSame($businesses, Business::withoutGlobalScopes()->count());
        $this->assertSame(0, User::where('email', $email)->count());
        foreach (['subscriptions', 'business_members', 'business_hours', 'business_billing_modes', 'business_billing_pricing_versions'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    public function test_a_failed_pricing_setup_rejects_the_creation_and_leaves_nothing_behind(): void
    {
        BusinessBillingPricingVersion::creating(function (): void {
            throw new \RuntimeException('pricing store unavailable');
        });
        $businesses = Business::withoutGlobalScopes()->count();

        $this->create('fail@example.com')->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');

        $this->assertNothingCreated('fail@example.com', $businesses);
    }

}
