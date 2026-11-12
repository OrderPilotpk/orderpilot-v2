<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\CommercialBillingPlatformSetting;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Approving a restaurant gives it its commercial pricing from the platform template: free (rate 0) during the
 * trial, the template rate afterwards. A restaurant that already has a price keeps it, and a missing template is
 * reported to the SuperAdmin instead of silently leaving the restaurant unpriced.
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function template(int $basisPoints = 200): void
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

    private function approve(Business $business, int $trialDays = 3)
    {
        return $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", ['plan_id' => 'business', 'trial_days' => $trialDays]);
    }

    private function versions(Business $business)
    {
        return BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->orderBy('version')->get();
    }

    public function test_approval_creates_a_free_trial_price_and_then_the_template_rate(): void
    {
        $this->template(200);
        $business = $this->pendingBusiness('Priced Grill');
        Carbon::setTestNow('2026-11-10 12:00:00');

        $this->approve($business, 3)->assertOk()->assertJsonPath('data.commercial_pricing', 'applied');

        [$free, $paid] = $this->versions($business)->all();
        $this->assertSame(0, $free->rate_basis_points);
        $this->assertSame('2026-11-10 12:00:00', $free->effective_from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-13 12:00:00', $free->effective_until->format('Y-m-d H:i:s'));
        $this->assertSame(200, $paid->rate_basis_points);
        $this->assertSame('2026-11-13 12:00:00', $paid->effective_from->format('Y-m-d H:i:s'));
        $this->assertNull($paid->effective_until);
        $this->assertEquals(['whatsapp_ai', 'table_qr', 'web'], $paid->billable_sources);
        $this->assertSame('after_discount', $paid->discount_treatment);
        $this->assertSame('PKR', $paid->currency);
    }

    public function test_without_a_trial_only_the_template_rate_is_created(): void
    {
        $this->template(300);
        $business = $this->pendingBusiness('No Trial Grill');

        $this->approve($business, 0)->assertOk();

        $versions = $this->versions($business);
        $this->assertCount(1, $versions);
        $this->assertSame(300, $versions->first()->rate_basis_points);
    }

    public function test_orders_in_the_trial_cost_nothing_and_later_orders_are_charged(): void
    {
        $this->template(1000); // 10 percent
        $business = $this->pendingBusiness('Fee Grill');
        Carbon::setTestNow('2026-11-10 12:00:00');
        $this->approve($business, 3)->assertOk();

        $trialOrder = $this->completedOrder($business, Carbon::parse('2026-11-11 13:00:00'));
        $laterOrder = $this->completedOrder($business, Carbon::parse('2026-11-14 13:00:00'));
        Carbon::setTestNow('2026-11-15 12:00:00');
        Artisan::call('commercial:reconcile-order-billing');

        $fee = fn (RestaurantOrder $o) => OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $o->id)->first();
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $fee($trialOrder)->billing_status);
        $this->assertSame(0, $fee($trialOrder)->fee_amount_minor);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $fee($laterOrder)->billing_status);
        $this->assertSame(1000, $fee($laterOrder)->fee_amount_minor, '10 percent of 100.00');
    }

    public function test_a_restaurant_that_already_has_a_price_keeps_it(): void
    {
        $this->template(200);
        $business = $this->pendingBusiness('Custom Grill');
        app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 500, 'billable_sources' => ['web'], 'eligible_value_components' => ['total'],
            'discount_treatment' => 'before_discount', 'currency' => 'PKR', 'effective_from' => now()->subDay(),
        ]);

        $this->approve($business)->assertOk()->assertJsonPath('data.commercial_pricing', 'already_priced');

        $versions = $this->versions($business);
        $this->assertCount(1, $versions);
        $this->assertSame(500, $versions->first()->rate_basis_points);
    }

    /** Phase 2 (D3): a second approval is a conflict; it neither adds prices nor restarts the trial. */
    public function test_approving_again_is_refused_and_adds_no_prices(): void
    {
        $this->template(200);
        $business = $this->pendingBusiness('Twice Grill');

        $this->approve($business)->assertOk();
        $trialEnd = $business->fresh()->trial_ends_at->toIso8601String();
        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_ALREADY_APPROVED');

        $this->assertCount(2, $this->versions($business));
        $this->assertSame($trialEnd, $business->fresh()->trial_ends_at->toIso8601String());
    }

    /** Phase 2 (T03): with no template the restaurant cannot be priced, so it is not approved and nothing is saved. */
    public function test_a_missing_template_refuses_the_approval_and_leaves_the_business_pending(): void
    {
        $business = $this->pendingBusiness('Unpriced Grill');

        $response = $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');

        $this->assertStringContainsString('template is not configured', $response->json('error.message'));
        $this->assertCount(0, $this->versions($business));
        $fresh = $business->fresh();
        $this->assertSame('pending', $fresh->approval_status);
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertNull($fresh->trial_ends_at);
        $this->assertNull($fresh->trial_started_at);
    }

    public function test_an_incomplete_template_counts_as_not_configured(): void
    {
        CommercialBillingPlatformSetting::updateOrCreate(['id' => CommercialBillingPlatformSetting::SINGLETON_ID], ['default_rate_basis_points' => 200, 'default_billable_sources' => null, 'default_eligible_components' => null, 'default_discount_treatment' => null]);
        $business = $this->pendingBusiness('Half Grill');

        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');
        $this->assertCount(0, $this->versions($business));
        $this->assertSame('pending', $business->fresh()->approval_status);
    }

    private function completedOrder(Business $business, Carbon $completedAt): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer '.uniqid(), 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'AP-'.uniqid(), 'status' => 'completed',
            'fulfillment_type' => 'delivery', 'subtotal' => '80.00', 'delivery_fee' => '20.00', 'discount' => '0.00', 'total' => '100.00',
            'payment_method' => 'cod', 'payment_status' => 'paid', 'source' => 'web', 'is_test' => false,
            'placed_at' => $completedAt->copy()->subMinutes(30), 'completed_at' => $completedAt,
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Food item', 'unit_price' => '80.00', 'quantity' => 1, 'line_total' => '80.00']);

        return $order;
    }
}
