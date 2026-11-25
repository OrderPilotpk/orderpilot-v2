<?php

namespace Tests\Feature;

use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The storefront menu exposes the restaurant's delivery areas (name, fee, minimum order) so the web menu can list them.
 */
class StorefrontDeliveryZonesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function makeBusiness(?array $zones, string $slug = 'zones-a'): Business
    {
        $metadata = $zones === null ? [] : ['delivery_zones' => $zones];

        return Business::create([
            'name' => 'Zones '.$slug, 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true,
            'plan' => 'Business', 'ai_enabled' => true, 'metadata' => $metadata,
        ]);
    }

    private function restaurant(Business $business): array
    {
        return $this->getJson('/api/v1/storefront/'.$business->slug.'/menu')->assertOk()->json('data.restaurant');
    }

    public function test_zones_are_exposed_with_name_fee_and_min_order_in_stored_order(): void
    {
        $business = $this->makeBusiness([
            ['id' => 'z1', 'name' => ' Gulshan ', 'keywords' => ['gulshan'], 'fee' => 150, 'min_order' => 800],
            ['id' => 'z2', 'name' => 'DHA', 'keywords' => [], 'fee' => '200.5', 'min_order' => null],
            ['id' => 'z3', 'name' => 'Clifton', 'fee' => 0],
        ]);

        $this->assertEquals([
            ['name' => 'Gulshan', 'fee' => 150.0, 'minOrder' => 800.0],
            ['name' => 'DHA', 'fee' => 200.5, 'minOrder' => null],
            ['name' => 'Clifton', 'fee' => 0.0, 'minOrder' => null],
        ], $this->restaurant($business)['deliveryZones']);
    }

    public function test_invalid_entries_and_case_insensitive_duplicates_are_dropped(): void
    {
        $business = $this->makeBusiness([
            ['id' => 'a', 'fee' => 100],
            ['id' => 'b', 'name' => '   ', 'fee' => 100],
            ['id' => 'c', 'name' => 'NoFee', 'fee' => 'abc'],
            ['id' => 'd', 'name' => 'MissingFee'],
            'not-an-array',
            ['id' => 'e', 'name' => 'Saddar', 'fee' => 120],
            ['id' => 'f', 'name' => 'SADDAR', 'fee' => 999],
            ['id' => 'g', 'name' => 'Korangi', 'fee' => 90, 'min_order' => 'x'],
        ]);

        $this->assertEquals([
            ['name' => 'Saddar', 'fee' => 120.0, 'minOrder' => null],
            ['name' => 'Korangi', 'fee' => 90.0, 'minOrder' => null],
        ], $this->restaurant($business)['deliveryZones']);
    }

    public function test_business_without_zones_returns_an_empty_list(): void
    {
        $this->assertSame([], $this->restaurant($this->makeBusiness(null))['deliveryZones']);
        $this->assertSame([], $this->restaurant($this->makeBusiness([], 'zones-b'))['deliveryZones']);
    }

    public function test_keywords_and_ids_are_not_exposed(): void
    {
        $business = $this->makeBusiness([
            ['id' => 'secret-id-1', 'name' => 'Gulshan', 'keywords' => ['secret-keyword'], 'fee' => 150, 'min_order' => 500],
        ]);

        $zones = $this->restaurant($business)['deliveryZones'];

        $this->assertSame(['name', 'fee', 'minOrder'], array_keys($zones[0]));
        $body = $this->getJson('/api/v1/storefront/'.$business->slug.'/menu')->getContent();
        $this->assertStringNotContainsString('secret-id-1', $body);
        $this->assertStringNotContainsString('secret-keyword', $body);
    }

    public function test_changing_zones_shows_on_the_next_request(): void
    {
        $business = $this->makeBusiness([['id' => 'z1', 'name' => 'Gulshan', 'fee' => 150]]);
        $this->assertSame('Gulshan', $this->restaurant($business)['deliveryZones'][0]['name']);

        $business->update(['metadata' => ['delivery_zones' => [
            ['id' => 'z1', 'name' => 'Gulshan', 'fee' => 175],
            ['id' => 'z2', 'name' => 'Nazimabad', 'fee' => 210, 'min_order' => 1000],
        ]]]);

        $this->assertEquals([
            ['name' => 'Gulshan', 'fee' => 175.0, 'minOrder' => null],
            ['name' => 'Nazimabad', 'fee' => 210.0, 'minOrder' => 1000.0],
        ], $this->restaurant($business)['deliveryZones']);
    }
}
