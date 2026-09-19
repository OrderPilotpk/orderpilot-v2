<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Services\DeliveryZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CanonicalDeliveryFeeTest extends TestCase
{
    use RefreshDatabase;

    private DeliveryZoneService $deliveryService;
    private RestaurantCartService $cartService;
    private RestaurantOrderService $orderService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deliveryService = app(DeliveryZoneService::class);
        $this->cartService = app(RestaurantCartService::class);
        $this->orderService = app(RestaurantOrderService::class);
    }

    public function test_no_delivery_config_is_null_and_not_free(): void
    {
        $business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house',
            'type' => 'restaurant',
            'phone' => '+923001112233',
            'metadata' => [], // No delivery_fee, no delivery_zones
        ]);

        $quote = $this->deliveryService->quote($business, 'Saddar');
        $this->assertNull($quote['fee'], 'Unconfigured delivery fee must be null, not 0.00');
        $this->assertEquals('not_configured', $quote['status']);

        $resolvedFee = $this->cartService->resolveDeliveryFee($business, 'Saddar');
        $this->assertNull($resolvedFee, 'Cart service must return null when delivery is unconfigured');
    }

    public function test_explicit_zero_fee_is_free(): void
    {
        $business = Business::create([
            'name' => 'Free Delivery Grill',
            'slug' => 'free-delivery-grill',
            'type' => 'restaurant',
            'phone' => '+923001112234',
            'metadata' => [
                'delivery_fee' => 0.0,
            ],
        ]);

        $quote = $this->deliveryService->quote($business, 'Latifabad');
        $this->assertSame(0.0, $quote['fee'], 'Explicit 0.00 fee must resolve to free 0.00');
        $this->assertEquals('free', $quote['status']);

        $resolvedFee = $this->cartService->resolveDeliveryFee($business, 'Latifabad');
        $this->assertSame(0.0, $resolvedFee);
    }

    public function test_matched_zone_fee(): void
    {
        $business = Business::create([
            'name' => 'Zone Express',
            'slug' => 'zone-express',
            'type' => 'restaurant',
            'phone' => '+923001112235',
            'metadata' => [
                'delivery_fee' => 100.0,
                'delivery_zones' => [
                    [
                        'name' => 'Gulshan',
                        'fee' => 180.0,
                        'keywords' => ['gulshan', 'block 13'],
                    ],
                ],
            ],
        ]);

        $quote = $this->deliveryService->quote($business, 'Gulshan Block 13');
        $this->assertEquals(180.0, $quote['fee']);
        $this->assertEquals('zone_match', $quote['status']);
    }

    public function test_default_fee_when_no_zone_matched(): void
    {
        $business = Business::create([
            'name' => 'Default Fee Cafe',
            'slug' => 'default-fee-cafe',
            'type' => 'restaurant',
            'phone' => '+923001112236',
            'metadata' => [
                'delivery_fee' => 120.0,
                'delivery_zones' => [
                    [
                        'name' => 'Clifton',
                        'fee' => 200.0,
                        'keywords' => ['clifton'],
                    ],
                ],
            ],
        ]);

        $quote = $this->deliveryService->quote($business, 'North Nazimabad');
        $this->assertEquals(120.0, $quote['fee']);
        $this->assertEquals('no_zone_match', $quote['status']);
    }

    public function test_unmatched_zone_with_no_default_fee_returns_null(): void
    {
        $business = Business::create([
            'name' => 'Strict Zones Pizza',
            'slug' => 'strict-zones-pizza',
            'type' => 'restaurant',
            'phone' => '+923001112237',
            'metadata' => [
                // No default delivery_fee
                'delivery_zones' => [
                    [
                        'name' => 'DHA Phase 5',
                        'fee' => 250.0,
                        'keywords' => ['dha phase 5'],
                    ],
                ],
            ],
        ]);

        $quote = $this->deliveryService->quote($business, 'Malir Cantt');
        $this->assertNull($quote['fee']);
        $this->assertEquals('no_zone_match', $quote['status']);
    }

    public function test_null_config_order_rejection_in_manual_order(): void
    {
        $business = Business::create([
            'name' => 'Unconfigured Kitchen',
            'slug' => 'unconfigured-kitchen',
            'type' => 'restaurant',
            'phone' => '+923001112238',
            'metadata' => [
                'accept_orders_when_closed' => true,
            ],
        ]);

        $category = \App\Models\MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Mains',
        ]);

        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Biryani',
            'price' => 450.0,
            'is_available' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ali',
            'phone' => '+923009998877',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DELIVERY_NOT_CONFIGURED');

        $this->orderService->createManualOrder($business->id, [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Street 5, Area X',
            'items' => [
                [
                    'menu_item_id' => $item->id,
                    'name' => $item->name,
                    'price' => 450.0,
                    'quantity' => 1,
                ],
            ],
        ]);
    }

    public function test_pickup_order_does_not_require_delivery_pricing(): void
    {
        $business = Business::create([
            'name' => 'Pickup Only Cafe',
            'slug' => 'pickup-only-cafe',
            'type' => 'restaurant',
            'phone' => '+923001112239',
            'metadata' => [
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
                'accept_orders_when_closed' => true,
            ], // No delivery fee or zones configured
        ]);

        $category = \App\Models\MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Hot Drinks',
        ]);

        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Espresso',
            'price' => 350.0,
            'is_available' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Walk In Customer',
            'phone' => '+923007776655',
        ]);

        // Pickup order must succeed even when delivery fee is unconfigured
        $order = $this->orderService->createManualOrder($business->id, [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'pickup',
            'items' => [
                [
                    'menu_item_id' => $item->id,
                    'name' => $item->name,
                    'price' => 350.0,
                    'quantity' => 1,
                ],
            ],
        ]);

        $this->assertNotNull($order->id);
        $this->assertEquals('pickup', $order->fulfillment_type);
        $this->assertEquals(0.00, (float) $order->delivery_fee);
        $this->assertEquals(350.00, (float) $order->total);
    }

    public function test_delivery_quote_endpoint_returns_canonical_quote(): void
    {
        $business = Business::create([
            'name' => 'Pizza House',
            'slug' => 'pizza-house',
            'type' => 'restaurant',
            'phone' => '+923001112240',
            'metadata' => [
                'delivery_fee' => 120.00,
                'min_order_amount' => 500.00,
                'delivery_zones' => [
                    [
                        'id' => 'zone_gulberg',
                        'name' => 'Gulberg Zone',
                        'fee' => 180.00,
                        'min_order' => 1000.00,
                        'keywords' => ['gulberg', 'mm alam'],
                    ],
                ],
            ],
        ]);

        $user = \App\Models\User::factory()->create();
        $business->users()->attach($user->id, ['id' => (string) \Illuminate\Support\Str::uuid(), 'role' => 'owner']);

        // Matched zone
        $responseMatch = $this->actingAs($user)
            ->withHeaders(['X-Business-Id' => $business->id])
            ->postJson('/api/v1/restaurant/delivery-quote', [
                'area' => 'Gulberg III, Lahore',
            ]);

        $responseMatch->assertStatus(200)
            ->assertJsonPath('data.status', 'zone_match')
            ->assertJsonPath('data.fee', 180)
            ->assertJsonPath('data.min_order', 1000)
            ->assertJsonPath('data.matched_zone_name', 'Gulberg Zone');

        // Unmatched zone fallback to default fee
        $responseDefault = $this->actingAs($user)
            ->withHeaders(['X-Business-Id' => $business->id])
            ->postJson('/api/v1/restaurant/delivery-quote', [
                'area' => 'Model Town',
            ]);

        $responseDefault->assertStatus(200)
            ->assertJsonPath('data.status', 'no_zone_match')
            ->assertJsonPath('data.fee', 120)
            ->assertJsonPath('data.min_order', 500);
    }
}
