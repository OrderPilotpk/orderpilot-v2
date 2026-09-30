<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialBillingAdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_reads_real_global_and_business_commercial_data(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('admin');
        $this->pricing($business);

        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/overview')->assertOk()->assertJsonStructure(['data' => ['active_billed_businesses', 'billable_orders', 'gross_revenue', 'outstanding']]);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses')->assertOk()->assertJsonPath('data.0.id', $business->id);
        $pricingResponse = $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions')->assertOk()->assertJsonPath('data.0.percent', '10.00%');
        $this->assertIsString($pricingResponse->json('data.0.created_at'));
    }

    public function test_superadmin_order_detail_returns_business_scoped_historical_snapshots(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('detail');
        $otherBusiness = $this->business('other');
        $this->pricing($business);
        $this->pricing($otherBusiness);

        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Snapshot Customer', 'phone' => '+923001234567', 'email' => 'snapshot@example.com']);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'DETAIL-'.uniqid(),
            'status' => 'completed', 'fulfillment_type' => 'delivery', 'delivery_address' => 'Unit 7', 'area' => 'Lahore',
            'subtotal' => '100.00', 'delivery_fee' => '20.00', 'discount' => '0.00', 'total' => '120.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'table_number' => 'T-4', 'source' => 'web',
            'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => now(),
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => '100.00', 'quantity' => 1,
            'variant_name_snapshot' => 'Large', 'variant_price_adjustment' => '20.00',
            'add_ons_snapshot' => [['name' => 'Extra cheese', 'price' => '10.00']],
            'deal_snapshot' => ['name' => 'Lunch deal'], 'line_total' => '120.00',
        ]);
        $entry = app(CommercialOrderBillingService::class)->process($order->id);

        $response = $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/orders/'.$entry->id)->assertOk();
        $response->assertJsonPath('data.order.customer.name', 'Snapshot Customer')
            ->assertJsonPath('data.order.total.minor', 12000)
            ->assertJsonPath('data.order.items.0.name', 'Pizza')
            ->assertJsonPath('data.order.items.0.variant', 'Large')
            ->assertJsonPath('data.order.items.0.add_ons.0.name', 'Extra cheese')
            ->assertJsonPath('data.order.items.0.deal.name', 'Lunch deal')
            ->assertJsonPath('data.order.area', 'Lahore')
            ->assertJsonPath('data.commercial.pricing_version', 1)
            ->assertJsonPath('data.commercial.order_value.minor', 12000)
            ->assertJsonPath('data.commercial.eligible_value.minor', 14000)
            ->assertJsonPath('data.commercial.fee.minor', 1400);
        $this->assertStringNotContainsString('password', strtolower($response->getContent()));
        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$otherBusiness->id.'/orders/'.$entry->id)->assertNotFound();
    }

    public function test_non_superadmin_is_denied_and_status_change_is_audited(): void
    {
        $user = User::factory()->create();
        $business = $this->business('status');
        $this->actingAs($user)->getJson('/api/v1/superadmin/commercial-billing/overview')->assertForbidden();

        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin)->patchJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/billing-status', ['status' => 'paused', 'reason' => 'Collections review'])->assertOk()->assertJsonPath('data.status', 'paused');
        $this->assertDatabaseHas('commercial_audit_records', ['business_id' => $business->id, 'action' => 'billing_status_changed', 'reason' => 'Collections review']);
    }

    public function test_pricing_creation_is_versioned_and_overlap_is_rejected(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('pricing');
        $payload = ['effective_from' => now()->addMonth()->toIso8601String(), 'rate_basis_points' => 750, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR'];
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions', $payload)->assertCreated()->assertJsonPath('data.percent', '7.50%');
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions', $payload)->assertStatus(422)->assertJsonFragment(['message' => 'COMMERCIAL_PRICING_OVERLAP: Effective pricing periods cannot overlap for a business.']);
    }

    public function test_plan_and_byok_mutations_remain_disabled(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('locked');
        $this->actingAs($admin)->patchJson('/api/v1/superadmin/plans/fake', ['name' => 'Changed'])->assertStatus(410);
        $this->actingAs($admin)->patchJson('/api/v1/superadmin/businesses/'.$business->id.'/ai/provider', ['provider_mode' => 'business_api'])->assertStatus(410);
    }

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'Admin '.$suffix.' '.uniqid(), 'slug' => 'admin-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function pricing(Business $business): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, ['rate_basis_points' => 1000, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => now()->subDay()]);
    }
}
