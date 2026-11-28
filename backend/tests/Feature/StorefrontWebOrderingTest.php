<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontWebOrderingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private MenuItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create([
            'name' => 'Latifabad Kitchen', 'slug' => 'latifabad-kitchen', 'type' => 'restaurant', 'is_active' => true,
            'metadata' => [
                'delivery_fee' => 200,
                'opening_time' => '00:00', 'closing_time' => '00:00',
                'delivery_zones' => [['id' => 'latifabad', 'name' => 'Latifabad (Units 1-12)', 'fee' => 100, 'keywords' => ['latifabad']]],
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
            ],
        ]);
        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Meals', 'sort_order' => 1]);
        $this->item = MenuItem::create(['business_id' => $this->business->id, 'category_id' => $category->id, 'name' => 'Family Platter', 'price' => 1760, 'is_available' => true]);
    }

    public function test_menu_does_not_invent_a_rating_or_stock_photo_for_a_restaurant_without_them(): void
    {
        $this->getJson('/api/v1/storefront/latifabad-kitchen/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.rating', null)
            ->assertJsonPath('data.restaurant.imageUrl', null)
            ->assertJsonPath('data.restaurant.heroImageUrl', null);

        $this->business->update(['metadata' => array_merge($this->business->metadata ?? [], ['rating' => 4.5])]);

        $this->getJson('/api/v1/storefront/latifabad-kitchen/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.rating', 4.5);
    }

    public function test_latifabad_quote_order_and_tracking_share_the_persisted_financial_snapshot(): void
    {
        $address = 'House 456/c unit 5 latifabad hyderabad';
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', ['delivery_address' => $address])
            ->assertOk()->assertJsonPath('data.fee', 100)->assertJsonPath('data.area', 'Latifabad (Units 1-12)');

        $created = $this->place(['delivery_address' => $address, 'idempotency_key' => 'latifabad-quote']);
        $created->assertCreated()->assertJsonPath('data.subtotal', 1760)->assertJsonPath('data.deliveryFee', 100)->assertJsonPath('data.discount', 0)->assertJsonPath('data.total', 1860)->assertJsonPath('data.fulfillmentType', 'delivery');
        $order = RestaurantOrder::findOrFail($created->json('data.id'));
        $this->assertSame('web', $order->source); $this->assertSame('delivery', $order->fulfillment_type); $this->assertSame('new', $order->status);
        $this->assertSame(1760.0, (float) $order->subtotal); $this->assertSame(100.0, (float) $order->delivery_fee); $this->assertSame(1860.0, (float) $order->total);
        $this->assertSame($address, $order->delivery_address); $this->assertSame('Latifabad (Units 1-12)', $order->area);

        $this->getJson('/api/v1/storefront/orders/'.$order->id.'/status', ['X-Order-Tracking-Token' => $created->json('data.trackingToken')])
            ->assertOk()->assertJsonPath('data.subtotal', 1760)->assertJsonPath('data.deliveryFee', 100)->assertJsonPath('data.discount', 0)->assertJsonPath('data.total', 1860)->assertJsonPath('data.deliveryAddress', $address)->assertJsonPath('data.area', 'Latifabad (Units 1-12)');
        $this->getJson('/api/v1/storefront/orders/'.$order->id.'/status')->assertNotFound();
        $this->getJson('/api/v1/storefront/orders/'.$order->id.'/status', ['X-Order-Tracking-Token' => 'wrong'])->assertNotFound();
    }

    public function test_default_fee_fallback_pickup_and_idempotency_are_safe(): void
    {
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', ['delivery_address' => 'Unmatched neighbourhood'])
            ->assertOk()->assertJsonPath('data.fee', 200);
        $first = $this->place(['delivery_address' => 'Unmatched neighbourhood', 'idempotency_key' => 'default-fee'])->assertCreated()->assertJsonPath('data.deliveryFee', 200)->assertJsonPath('data.total', 1960);
        $this->place(['delivery_address' => 'Unmatched neighbourhood', 'idempotency_key' => 'default-fee'])->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, RestaurantOrder::where('business_id', $this->business->id)->count());

        $pickup = $this->place(['fulfillment_type' => 'pickup', 'idempotency_key' => 'pickup'])->assertCreated()
            ->assertJsonPath('data.fulfillmentType', 'pickup')->assertJsonPath('data.deliveryFee', 0)->assertJsonPath('data.total', 1760);
        $this->getJson('/api/v1/storefront/orders/'.$pickup->json('data.id').'/status', ['X-Order-Tracking-Token' => $pickup->json('data.trackingToken')])
            ->assertOk()->assertJsonPath('data.fulfillmentType', 'pickup')->assertJsonPath('data.deliveryFee', 0);
    }

    public function test_public_area_cannot_spoof_a_cheaper_delivery_zone(): void
    {
        $payload = ['delivery_address' => 'Outside service zone, Hyderabad', 'area' => 'latifabad'];
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', $payload)
            ->assertOk()->assertJsonPath('data.fee', 200);
        $this->place($payload + ['idempotency_key' => 'forged-area'])->assertCreated()
            ->assertJsonPath('data.deliveryFee', 200)->assertJsonPath('data.total', 1960);
    }

    public function test_the_area_the_customer_picked_decides_between_two_zones_named_in_the_address(): void
    {
        $this->business->update(['metadata' => array_merge($this->business->metadata, ['delivery_zones' => [
            ['id' => 'lat', 'name' => 'Latifabad', 'fee' => 150, 'min_order' => 500, 'keywords' => ['latifabad']],
            ['id' => 'qas', 'name' => 'Qasimabad', 'fee' => 300, 'min_order' => 1000, 'keywords' => ['qasimabad']],
        ]])]);
        $address = 'Qasimabad Road, Latifabad';

        // Without the chosen area the address names two zones with different fees: unchanged behaviour, no quote.
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', ['delivery_address' => $address])->assertStatus(422)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');
        $this->place(['delivery_address' => $address, 'idempotency_key' => 'no-area'])->assertStatus(422)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        // With it (any letter case) the exact zone is used.
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', ['delivery_address' => $address, 'area' => 'Latifabad'])
            ->assertOk()->assertJsonPath('data.fee', 150)->assertJsonPath('data.area', 'Latifabad')->assertJsonPath('data.minimumOrder', 500);
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', ['delivery_address' => $address, 'area' => 'LATIFABAD'])
            ->assertOk()->assertJsonPath('data.fee', 150);
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', ['delivery_address' => $address, 'area' => 'qasimabad'])
            ->assertOk()->assertJsonPath('data.fee', 300)->assertJsonPath('data.area', 'Qasimabad')->assertJsonPath('data.minimumOrder', 1000);

        $created = $this->place(['delivery_address' => $address, 'area' => 'Latifabad', 'idempotency_key' => 'with-area'])->assertCreated()
            ->assertJsonPath('data.deliveryFee', 150)->assertJsonPath('data.area', 'Latifabad')->assertJsonPath('data.total', 1910);
        $this->assertSame('Latifabad', RestaurantOrder::findOrFail($created->json('data.id'))->area);

        // An area the address does not mention, or one that is no zone, never changes the result.
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', ['delivery_address' => $address, 'area' => 'Nowhere'])->assertStatus(422);
        $this->postJson('/api/v1/storefront/latifabad-kitchen/delivery-quote', ['delivery_address' => 'Some Street, Hyderabad', 'area' => 'Latifabad'])
            ->assertOk()->assertJsonPath('data.fee', 200);
    }

    public function test_web_deal_snapshots_canonical_components(): void
    {
        $variant = MenuItemVariant::create(['business_id' => $this->business->id, 'item_id' => $this->item->id, 'name' => 'Large', 'price_override' => 1760]);
        $deal = MenuDeal::create(['business_id' => $this->business->id, 'name' => 'Family Deal', 'price' => 1500, 'is_available' => true]);
        MenuDealItem::create(['menu_deal_id' => $deal->id, 'menu_item_id' => $this->item->id, 'variant_id' => $variant->id, 'quantity' => 2, 'special_instructions' => 'Share plates']);

        $response = $this->place(['items' => [['menu_deal_id' => $deal->id, 'quantity' => 1, 'expected_unit_price' => 1500]], 'idempotency_key' => 'web-deal']);
        $response->assertCreated()->assertJsonPath('data.status', 'new')->assertJsonPath('data.items.0.dealComponents.0.item_name', 'Family Platter')->assertJsonPath('data.items.0.dealComponents.0.variant_name', 'Large');
        $item = RestaurantOrder::findOrFail($response->json('data.id'))->items()->firstOrFail();
        $this->assertSame((string) $deal->id, (string) $item->menu_deal_id);
        $this->assertSame('Family Deal', $item->deal_snapshot['name']);
        $this->assertSame('Share plates', $item->deal_snapshot['items'][0]['special_instructions']);
    }

    public function test_stale_web_deal_component_is_rejected_without_creating_an_order(): void
    {
        $deal = MenuDeal::create(['business_id' => $this->business->id, 'name' => 'Stale Deal', 'price' => 1500, 'is_available' => true]);
        MenuDealItem::create(['menu_deal_id' => $deal->id, 'menu_item_id' => $this->item->id, 'quantity' => 1]);
        $this->item->update(['is_available' => false]);
        $this->place(['items' => [['menu_deal_id' => $deal->id, 'quantity' => 1, 'expected_unit_price' => 1500]], 'idempotency_key' => 'stale-deal'])
            ->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame(0, RestaurantOrder::where('business_id', $this->business->id)->count());
    }

    public function test_storefront_menu_exposes_channel_availability_flags(): void
    {
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], [
                'delivery_enabled' => false,
                'takeaway_enabled' => true,
            ]),
        ]);

        $this->getJson('/api/v1/storefront/latifabad-kitchen/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.deliveryEnabled', false)
            ->assertJsonPath('data.restaurant.takeawayEnabled', true);
    }

    public function test_disabled_delivery_rejects_new_orders_with_403(): void
    {
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], [
                'delivery_enabled' => false,
            ]),
        ]);

        $this->place(['fulfillment_type' => 'delivery', 'idempotency_key' => 'disabled-delivery'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'DELIVERY_DISABLED');
    }

    public function test_disabled_takeaway_rejects_new_orders_with_403(): void
    {
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], [
                'takeaway_enabled' => false,
            ]),
        ]);

        $this->place(['fulfillment_type' => 'pickup', 'idempotency_key' => 'disabled-pickup'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TAKEAWAY_DISABLED');
    }

    public function test_reenabling_channel_permits_successful_order_and_idempotency_remains_intact(): void
    {
        // 1. Create order when delivery is enabled
        $created = $this->place(['fulfillment_type' => 'delivery', 'idempotency_key' => 'pre-disable'])->assertCreated();

        // 2. Disable delivery channel
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], ['delivery_enabled' => false]),
        ]);

        // 3. New delivery order attempt is rejected with 403
        $this->place(['fulfillment_type' => 'delivery', 'idempotency_key' => 'new-post-disable'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'DELIVERY_DISABLED');

        // 4. Idempotent retry for previously created order returns 200 with existing order data
        $this->place(['fulfillment_type' => 'delivery', 'idempotency_key' => 'pre-disable'])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $created->json('data.id'));

        // 5. Re-enabling delivery permits new successful orders
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], ['delivery_enabled' => true]),
        ]);

        $this->place(['fulfillment_type' => 'delivery', 'idempotency_key' => 'new-post-reenable'])
            ->assertCreated();
    }

    public function test_a_malformed_order_id_is_not_found_and_never_reaches_the_database(): void
    {
        \Illuminate\Support\Facades\DB::enableQueryLog();

        foreach (['does-not-exist', '123', '0000', 'not-a-uuid-at-all'] as $malformed) {
            $this->getJson('/api/v1/storefront/orders/'.$malformed.'/status', ['X-Order-Tracking-Token' => 'anything'])
                ->assertNotFound()
                ->assertJsonPath('error.code', 'NOT_FOUND');
        }

        $touched = collect(\Illuminate\Support\Facades\DB::getQueryLog())->contains(fn ($q) => str_contains($q['query'], 'restaurant_orders'));
        $this->assertFalse($touched, 'A malformed id must not be sent to the restaurant_orders query (PostgreSQL rejects it with a uuid syntax error).');
    }

    private function place(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        $payload = array_merge(['fulfillment_type' => 'delivery', 'customer_name' => 'Ayesha', 'customer_phone' => '+923001234567', 'delivery_address' => 'Unmatched neighbourhood', 'payment_method' => 'cod', 'items' => [['menu_item_id' => $this->item->id, 'quantity' => 1, 'expected_unit_price' => 1760]]], $overrides);
        return $this->postJson('/api/v1/storefront/latifabad-kitchen/web-orders', $payload);
    }
}
