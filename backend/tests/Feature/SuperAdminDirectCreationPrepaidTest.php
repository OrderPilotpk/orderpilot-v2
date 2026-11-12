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
use Tests\Support\ConfiguresCommercialPricingTemplate;
use Tests\TestCase;

/** A restaurant a SuperAdmin creates and activates directly gets the same commercial set-up as an approved registration. */
class SuperAdminDirectCreationPrepaidTest extends TestCase
{
    use ConfiguresCommercialPricingTemplate;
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

    public function test_with_the_rollout_on_a_directly_created_restaurant_is_prepaid_with_valid_pricing(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);

        $id = $this->create('on@example.com')->assertStatus(201)->json('data.id');
        $business = Business::findOrFail($id);
        $modes = app(BillingModeService::class);

        $this->assertSame('approved', $business->approval_status);
        $this->assertTrue($modes->isPrepaid($id));
        $this->assertSame('prepaid_payg', $modes->readiness($id)['mode']);

        $versions = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $id)->orderBy('effective_from')->get();
        $this->assertCount(2, $versions);
        $this->assertSame(['payg_trial', 'payg_global'], $versions->pluck('pricing_source')->all());
        $this->assertSame(0, (int) $versions[0]->rate_basis_points);
        $this->assertGreaterThan(0, (int) $versions[1]->rate_basis_points);
        $this->assertSame(1, DB::table('subscriptions')->where('business_id', $id)->where('status', 'trialing')->count());
        $this->assertSame(1, DB::table('business_members')->where('business_id', $id)->where('role', 'owner')->count());
    }

    /** Phase 2 (T03): with the rollout off a direct creation is a weekly approval, so it must be priced from the template. */
    public function test_with_the_rollout_off_a_directly_created_restaurant_is_weekly_and_priced_from_the_template(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $this->configureWeeklyPricingTemplate(250);

        $id = $this->create('off@example.com')->assertStatus(201)->json('data.id');

        $this->assertSame('approved', Business::findOrFail($id)->approval_status);
        $this->assertFalse(app(BillingModeService::class)->isPrepaid($id));
        $this->assertSame(0, DB::table('business_billing_modes')->where('business_id', $id)->count());
        $this->assertSame([0, 250], BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $id)->orderBy('version')->pluck('rate_basis_points')->map(fn ($r) => (int) $r)->all());
        $this->assertSame(1, DB::table('subscriptions')->where('business_id', $id)->where('status', 'trialing')->where('amount', 0)->count());
    }

    /** Phase 2 (T03): with the rollout off and no template, nothing is created (before Phase 2: an approved, unpriced business). */
    public function test_with_the_rollout_off_and_no_template_the_creation_is_refused_and_leaves_nothing_behind(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $businesses = Business::withoutGlobalScopes()->count();

        $this->create('unpriced@example.com')->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');

        $this->assertNothingCreated('unpriced@example.com', $businesses);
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
        config(['commercial_billing.prepaid_enabled' => true]);
        BusinessBillingPricingVersion::creating(function (): void {
            throw new \RuntimeException('pricing store unavailable');
        });
        $businesses = Business::withoutGlobalScopes()->count();

        $this->create('fail@example.com')->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');

        $this->assertNothingCreated('fail@example.com', $businesses);
    }

    public function test_a_failure_after_the_prices_are_written_is_rolled_back_whole(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        // The prices are written, then recording the prepaid mode fails: no price, no mode, no owner, no business may remain.
        BusinessBillingMode::creating(function (): void {
            throw new \RuntimeException('mode store unavailable');
        });
        $businesses = Business::withoutGlobalScopes()->count();

        $this->create('half@example.com')->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');

        $this->assertNothingCreated('half@example.com', $businesses);
    }

    public function test_a_pending_creation_is_untouched_by_the_prepaid_setup(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);

        $id = $this->create('pending@example.com', activate: false)->assertStatus(201)->json('data.id');

        $this->assertSame('pending', Business::findOrFail($id)->approval_status);
        $this->assertFalse(app(BillingModeService::class)->isPrepaid($id));
        $this->assertSame(0, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $id)->count());
    }

    public function test_registration_and_approval_still_make_a_prepaid_restaurant_and_existing_restaurants_are_not_touched(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $legacy = Business::create(['name' => 'Old Diner', 'slug' => 'old-diner', 'type' => 'restaurant', 'is_active' => true, 'approval_status' => 'approved']);
        $legacyVersions = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $legacy->id)->count();

        config(['commercial_billing.prepaid_enabled' => true]);
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Reg Owner', 'email' => 'reg@example.com', 'password' => 'Password123!', 'business_name' => 'Reg Diner',
            'business_type' => 'restaurant', 'address' => 'Plot 24, Qasimabad, Hyderabad', 'phone' => '+923001112255',
        ])->assertStatus(201);
        $registered = Business::where('name', 'Reg Diner')->firstOrFail();
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$registered->id}/approve")->assertOk();
        $this->create('direct@example.com')->assertStatus(201);

        $this->assertTrue(app(BillingModeService::class)->isPrepaid($registered->id));
        $this->assertFalse(app(BillingModeService::class)->isPrepaid($legacy->id));
        $this->assertSame($legacyVersions, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $legacy->id)->count());
    }
}
