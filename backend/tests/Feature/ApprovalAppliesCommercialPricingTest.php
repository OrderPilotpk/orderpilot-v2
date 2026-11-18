<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\CommercialBillingPlatformSetting;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Approving a NEW restaurant makes it wallet-funded PAYG: free (rate 0) for the 14-day trial, the PAYG terms afterwards. If PAYG
 * onboarding is unavailable or the pricing cannot be created, the approval is refused whole (never a weekly-billed restaurant),
 * and an existing weekly restaurant is untouched.
 */
class ApprovalAppliesCommercialPricingTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        $this->superAdmin = User::factory()->create(['is_superadmin' => true]);
        config(['commercial_billing.prepaid_enabled' => true]);   // new restaurants are onboarded on wallet-funded PAYG only
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function weeklyTemplate(int $basisPoints = 200): void
    {
        CommercialBillingPlatformSetting::updateOrCreate(['id' => CommercialBillingPlatformSetting::SINGLETON_ID], [
            'default_rate_basis_points' => $basisPoints,
            'default_billable_sources' => ['whatsapp_ai', 'table_qr', 'web'],
            'default_eligible_components' => ['items', 'delivery'],
            'default_discount_treatment' => 'after_discount',
            'pdf_generation_enabled' => false,
            'reminders_enabled' => true,
        ]);
    }

    private function pendingBusiness(string $name): Business
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Owner '.$name, 'email' => strtolower(str_replace(' ', '', $name)).'@example.com', 'password' => 'Password123!',
            'business_name' => $name, 'business_type' => 'restaurant', 'address' => 'Plot 22, Saddar, Hyderabad',
            'phone' => '+9230011'.random_int(10000, 99999),
        ])->assertStatus(201);

        return Business::where('name', $name)->firstOrFail();
    }

    private function approve(Business $business, int $trialDays = 14)
    {
        return $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", ['plan_id' => 'business', 'trial_days' => $trialDays]);
    }

    private function versions(Business $business)
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('version')->get();
    }

    private function modes(Business $business): int
    {
        return DB::table('business_billing_modes')->where('business_id', $business->id)->count();
    }

    public function test_approval_creates_a_free_trial_price_and_then_the_payg_terms(): void
    {
        $business = $this->pendingBusiness('Priced Grill');
        Carbon::setTestNow('2026-11-10 12:00:00');

        $this->approve($business)->assertOk()->assertJsonPath('data.commercial_pricing', 'applied');

        [$free, $paid] = $this->versions($business)->all();
        $this->assertSame(['payg_trial', 0], [$free->pricing_source, $free->rate_basis_points]);
        $this->assertSame('2026-11-10 12:00:00', $free->effective_from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-24 12:00:00', $free->effective_until->format('Y-m-d H:i:s'));
        $this->assertSame('payg_global', $paid->pricing_source);
        $this->assertGreaterThan(0, $paid->rate_basis_points);
        $this->assertSame('2026-11-24 12:00:00', $paid->effective_from->format('Y-m-d H:i:s'));
        $this->assertNull($paid->effective_until);
        $this->assertSame('PKR', $paid->currency);
        $this->assertSame(1, DB::table('business_billing_modes')->where('business_id', $business->id)->where('mode', 'prepaid_payg')->count());
    }

    /** PAYG-only: a registration that already has pricing is never silently approved onto weekly billing. */
    public function test_a_pending_restaurant_that_already_has_a_price_is_refused_not_approved_onto_weekly_billing(): void
    {
        $business = $this->pendingBusiness('Custom Grill');
        app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 500, 'billable_sources' => ['web'], 'eligible_value_components' => ['total'],
            'discount_treatment' => 'before_discount', 'currency' => 'PKR', 'effective_from' => now()->subDay(),
        ]);

        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'PAYG_ONBOARDING_UNAVAILABLE');

        $this->assertSame('pending', $business->fresh()->approval_status);
        $this->assertCount(1, $this->versions($business));
        $this->assertSame(0, $this->modes($business));
    }

    /** Phase 2 (D3): a second approval is a conflict; it neither adds prices nor restarts the trial. */
    public function test_approving_again_is_refused_and_adds_no_prices(): void
    {
        $business = $this->pendingBusiness('Twice Grill');

        $this->approve($business)->assertOk();
        $trialEnd = $business->fresh()->trial_ends_at->toIso8601String();
        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_ALREADY_APPROVED');

        $this->assertCount(2, $this->versions($business));
        $this->assertSame($trialEnd, $business->fresh()->trial_ends_at->toIso8601String());
    }

    /** With the rollout off the approval is refused whole: no trial, no price, no mode, still pending (no weekly fallback). */
    public function test_with_payg_onboarding_off_the_approval_is_refused_and_nothing_is_written(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $this->weeklyTemplate();                                      // even a configured weekly template is never used for a new restaurant
        $business = $this->pendingBusiness('Unpriced Grill');

        $response = $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'PAYG_ONBOARDING_UNAVAILABLE');

        $this->assertStringContainsString('pay-as-you-go', $response->json('error.message'));
        $this->assertCount(0, $this->versions($business));
        $fresh = $business->fresh();
        $this->assertSame(['pending', false, null, null], [$fresh->approval_status, (bool) $fresh->is_active, $fresh->trial_started_at, $fresh->trial_ends_at]);
        $this->assertSame(0, DB::table('subscriptions')->where('business_id', $business->id)->count());
        $this->assertSame(0, $this->modes($business));
    }

    /** Missing pricing (the price store fails) rolls the whole approval back. */
    public function test_a_pricing_failure_rolls_the_whole_approval_back(): void
    {
        $business = $this->pendingBusiness('Failing Grill');
        BusinessBillingPricingVersion::creating(function (): void {
            throw new \RuntimeException('pricing store unavailable');
        });

        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');

        $fresh = $business->fresh();
        $this->assertSame(['pending', false, null], [$fresh->approval_status, (bool) $fresh->is_active, $fresh->trial_ends_at]);
        $this->assertCount(0, $this->versions($business));
        $this->assertSame(0, $this->modes($business));
        $this->assertSame(0, DB::table('subscriptions')->where('business_id', $business->id)->count());
    }

    /** An EXISTING weekly restaurant is untouched: same mode, prices and trial dates after a refused repeat approval. */
    public function test_an_existing_weekly_restaurant_is_unchanged(): void
    {
        config(['commercial_billing.prepaid_enabled' => false]);
        $legacy = Business::create(['name' => 'Old Diner', 'slug' => 'old-diner-'.uniqid(), 'type' => 'restaurant', 'is_active' => true, 'approval_status' => 'approved', 'trial_ends_at' => now()->subYear()]);
        app(CommercialPricingVersionService::class)->create($legacy->id, [
            'rate_basis_points' => 200, 'billable_sources' => ['web'], 'eligible_value_components' => ['total'],
            'discount_treatment' => 'before_discount', 'currency' => 'PKR', 'effective_from' => now()->subYear(),
        ]);
        $before = [$legacy->fresh()->toArray(), $this->versions($legacy)->toArray()];

        $this->approve($legacy)->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_ALREADY_APPROVED');

        $this->assertSame($before, [$legacy->fresh()->toArray(), $this->versions($legacy)->toArray()]);
        $this->assertSame(0, $this->modes($legacy));
    }
}
