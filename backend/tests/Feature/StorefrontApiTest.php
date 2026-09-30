<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_fetch_public_storefront_menu_by_slug(): void
    {
        $business = Business::create([
            'name' => 'Burger Bar',
            'slug' => 'burger-bar',
            'type' => 'restaurant',
            'phone' => '+923009988776',
            'currency' => 'PKR',
            'is_active' => true,
            'metadata' => [
                'address' => 'Clifton Block 2, Karachi',
                'rating' => 4.9,
                'delivery_fee' => 120,
            ],
        ]);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Burgers',
            'sort_order' => 1,
        ]);

        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Classic Smash',
            'price' => 750,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $business->id,
            'item_id' => $item->id,
            'name' => 'Double Patty',
            'price_override' => 950,
            'sort_order' => 1,
        ]);

        MenuItemAddOn::create([
            'business_id' => $business->id,
            'item_id' => $item->id,
            'name' => 'Extra Cheese',
            'price' => 100,
            'is_available' => true,
        ]);

        $response = $this->getJson('/api/v1/storefront/burger-bar/menu');

        $response->assertStatus(200)
            ->assertJsonPath('data.restaurant.name', 'Burger Bar')
            ->assertJsonPath('data.restaurant.slug', 'burger-bar')
            ->assertJsonPath('data.restaurant.deliveryFee', 120)
            ->assertJsonCount(1, 'data.categories')
            ->assertJsonPath('data.categories.0.name', 'Burgers')
            ->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.name', 'Classic Smash')
            ->assertJsonPath('data.products.0.variants.0.name', 'Double Patty')
            ->assertJsonPath('data.products.0.addOns.0.name', 'Extra Cheese');
    }

    public function test_returns_404_for_non_existent_slug(): void
    {
        $response = $this->getJson('/api/v1/storefront/non-existent-store/menu');
        $response->assertStatus(404);
    }

    public function test_localhost_storefront_accepts_a_real_mixed_case_slug_without_a_default_tenant(): void
    {
        Business::create([
            'name' => 'Mixed Case Local Restaurant',
            'slug' => 'local-business-8UCSQ',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/storefront/local-business-8UCSQ/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'local-business-8UCSQ');

        $this->getJson('/api/v1/storefront/missing-business-8UCSQ/menu')
            ->assertNotFound();

        Business::create([
            'name' => 'Inactive Local Restaurant',
            'slug' => 'inactive-business-8UCSQ',
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/storefront/inactive-business-8UCSQ/menu')
            ->assertNotFound();
    }

    public function test_valid_store_with_no_menu_items_is_not_treated_as_not_found(): void
    {
        Business::create([
            'name' => 'Empty Store',
            'slug' => 'empty-store',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/storefront/empty-store/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'empty-store')
            ->assertJsonCount(0, 'data.categories')
            ->assertJsonCount(0, 'data.products')
            ->assertJsonCount(0, 'data.deals');
    }

    public function test_cors_preflight_for_wildcard_staging_and_production_origins(): void
    {
        Business::create([
            'name' => 'Arab Cuisine',
            'slug' => 'arab-cuisine-rjb9f',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $stagingPreflight = $this->call('OPTIONS', '/api/v1/storefront/arab-cuisine-rjb9f/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://arab-cuisine-rjb9f.staging.orderpilot.pk',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-storefront-host',
        ]);

        $stagingPreflight->assertHeader('Access-Control-Allow-Origin', 'https://arab-cuisine-rjb9f.staging.orderpilot.pk');

        $prodPreflight = $this->call('OPTIONS', '/api/v1/storefront/arab-cuisine-rjb9f/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://arab-cuisine-rjb9f.orderpilot.pk',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-storefront-host',
        ]);

        $prodPreflight->assertHeader('Access-Control-Allow-Origin', 'https://arab-cuisine-rjb9f.orderpilot.pk');

        $rootStagingPreflight = $this->call('OPTIONS', '/api/v1/storefront/arab-cuisine-rjb9f/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://staging.orderpilot.pk',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $rootStagingPreflight->assertHeader('Access-Control-Allow-Origin', 'https://staging.orderpilot.pk');

        $appPreflight = $this->call('OPTIONS', '/api/v1/storefront/arab-cuisine-rjb9f/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://app.orderpilot.pk',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $appPreflight->assertHeader('Access-Control-Allow-Origin', 'https://app.orderpilot.pk');

        $unauthorizedPreflight = $this->call('OPTIONS', '/api/v1/storefront/arab-cuisine-rjb9f/menu', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $unauthorizedPreflight->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_storefront_tenant_resolution_with_staging_and_production_base_domains(): void
    {
        Business::create([
            'name' => 'Arab Cuisine Staging',
            'slug' => 'arab-cuisine-rjb9f',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        config(['storefront.base_domain' => 'staging.orderpilot.pk']);

        $this->getJson('/api/v1/storefront/arab-cuisine-rjb9f/menu', [
            'X-Storefront-Host' => 'arab-cuisine-rjb9f.staging.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'arab-cuisine-rjb9f');

        config(['storefront.base_domain' => 'orderpilot.pk']);

        $this->getJson('/api/v1/storefront/arab-cuisine-rjb9f/menu', [
            'X-Storefront-Host' => 'arab-cuisine-rjb9f.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'arab-cuisine-rjb9f');
    }

    public function test_mixed_case_db_slug_resolves_with_lowercase_public_hostname(): void
    {
        Business::create([
            'name' => 'Mixed Case Test Restaurant',
            'slug' => 'test-restaurant-m5EmV',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        config(['storefront.base_domain' => 'staging.orderpilot.pk']);

        $this->getJson('/api/v1/storefront/test-restaurant-m5emv/menu', [
            'X-Storefront-Host' => 'test-restaurant-m5emv.staging.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'test-restaurant-m5EmV');
    }

    public function test_ambiguous_slug_collision_fails_closed_with_404(): void
    {
        Business::create([
            'name' => 'Collision Business 1',
            'slug' => 'collision-AbC12',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        Business::create([
            'name' => 'Collision Business 2',
            'slug' => 'collision-abc12',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        config(['storefront.base_domain' => 'staging.orderpilot.pk']);

        $this->getJson('/api/v1/storefront/collision-abc12/menu', [
            'X-Storefront-Host' => 'collision-abc12.staging.orderpilot.pk',
        ])->assertNotFound();
    }
}
