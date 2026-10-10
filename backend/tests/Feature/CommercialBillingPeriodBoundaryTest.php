<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialBillingPeriodBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_commercial_overview_and_businesses_use_consistent_half_open_boundaries(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Boundary Store',
            'slug' => 'boundary-store',
            'type' => 'restaurant',
            'phone' => '+923001112233',
            'is_active' => true,
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 1000,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
            'effective_from' => '2026-01-01 00:00:00',
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Boundary Customer',
            'phone' => '+923001112233',
        ]);

        // Order 1: Inside period (2026-03-15 12:00:00Z)
        $orderInside = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-INSIDE-1',
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => '100.00',
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => '100.00',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => '2026-03-15 11:30:00',
            'completed_at' => '2026-03-15 12:00:00',
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $orderInside->id,
            'item_name_snapshot' => 'Food Item',
            'unit_price' => '100.00',
            'quantity' => 1,
            'line_total' => '100.00',
        ]);
        app(CommercialOrderBillingService::class)->process($orderInside->id);

        // Order 2: Exactly at boundary end (2026-04-01 00:00:00Z) - should be excluded under [start, end)
        $orderAtEnd = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-AT-END-1',
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => '200.00',
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => '200.00',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => '2026-03-31 23:30:00',
            'completed_at' => '2026-04-01 00:00:00',
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $orderAtEnd->id,
            'item_name_snapshot' => 'Excluded Food Item',
            'unit_price' => '200.00',
            'quantity' => 1,
            'line_total' => '200.00',
        ]);
        app(CommercialOrderBillingService::class)->process($orderAtEnd->id);

        $params = [
            'period_start' => '2026-03-01T00:00:00.000Z',
            'period_end' => '2026-04-01T00:00:00.000Z',
        ];

        // Overview
        $overview = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/overview?'.http_build_query($params))
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $overview['billable_orders']);
        $this->assertSame(10000, $overview['eligible_order_value']['minor']);

        // Businesses Table
        $businesses = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/businesses?'.http_build_query($params))
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $businesses);
        $this->assertSame(1, $businesses[0]['billable_orders']);
        $this->assertSame(10000, $businesses[0]['eligible_order_value']['minor']);
    }
}
