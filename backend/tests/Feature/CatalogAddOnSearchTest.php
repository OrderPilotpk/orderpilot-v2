<?php

namespace Tests\Feature;

use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogAddOnSearchTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private MenuItem $malaiBoti;
    private MenuItemAddOn $naanAddon;
    private MenuItemAddOn $dipSauceAddon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'BBQ Tonight Test',
            'slug' => 'bbq-tonight-test',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'BBQ Specialties',
        ]);

        $this->malaiBoti = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Malai Boti',
            'price' => 450.00,
            'is_available' => true,
        ]);

        $this->naanAddon = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $this->malaiBoti->id,
            'name' => 'Naan',
            'price' => 30.00,
            'is_available' => true,
        ]);

        $this->dipSauceAddon = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $this->malaiBoti->id,
            'name' => 'Dip Sauce',
            'price' => 50.00,
            'is_available' => true,
        ]);
    }

    public function test_search_naan_returns_grounded_addon_match_for_chicken_malai_boti(): void
    {
        /** @var CatalogSearchService $service */
        $service = app(CatalogSearchService::class);

        $addOnResults = $service->searchAddOns((string) $this->business->id, 'Naan');

        $this->assertNotEmpty($addOnResults);
        $this->assertEquals('Naan', $addOnResults[0]['name']);
        $this->assertEquals(30.00, $addOnResults[0]['price']);
        $this->assertEquals('Chicken Malai Boti', $addOnResults[0]['parent_item_name']);
        $this->assertEquals((string) $this->malaiBoti->id, $addOnResults[0]['parent_item_id']);
        $this->assertTrue($addOnResults[0]['is_available']);

        // Test via Search_Catalog tool
        /** @var AiToolRegistry $registry */
        $registry = app(AiToolRegistry::class);
        $toolResult = $registry->execute('Search_Catalog', ['query' => 'Naan'], [
            'business_id' => (string) $this->business->id,
        ]);

        $this->assertArrayHasKey('matching_add_ons', $toolResult);
        $this->assertEquals('Naan', $toolResult['matching_add_ons'][0]['name']);
        $this->assertEquals('Chicken Malai Boti', $toolResult['matching_add_ons'][0]['parent_item_name']);
    }

    public function test_search_dip_sauce_returns_grounded_addon_match_for_chicken_malai_boti(): void
    {
        /** @var CatalogSearchService $service */
        $service = app(CatalogSearchService::class);

        $addOnResults = $service->searchAddOns((string) $this->business->id, 'Dip Sauce');

        $this->assertNotEmpty($addOnResults);
        $this->assertEquals('Dip Sauce', $addOnResults[0]['name']);
        $this->assertEquals(50.00, $addOnResults[0]['price']);
        $this->assertEquals('Chicken Malai Boti', $addOnResults[0]['parent_item_name']);
        $this->assertEquals((string) $this->malaiBoti->id, $addOnResults[0]['parent_item_id']);

        // Test via Search_Catalog tool
        /** @var AiToolRegistry $registry */
        $registry = app(AiToolRegistry::class);
        $toolResult = $registry->execute('Search_Catalog', ['query' => 'Dip Sauce'], [
            'business_id' => (string) $this->business->id,
        ]);

        $this->assertArrayHasKey('matching_add_ons', $toolResult);
        $this->assertEquals('Dip Sauce', $toolResult['matching_add_ons'][0]['name']);
        $this->assertEquals('Chicken Malai Boti', $toolResult['matching_add_ons'][0]['parent_item_name']);
    }

    public function test_existing_menu_item_search_still_works_normally(): void
    {
        /** @var CatalogSearchService $service */
        $service = app(CatalogSearchService::class);

        $itemResults = $service->search((string) $this->business->id, 'Malai Boti');

        $this->assertNotEmpty($itemResults);
        $this->assertEquals('Chicken Malai Boti', $itemResults[0]['name']);
        $this->assertEquals(450.00, $itemResults[0]['price']);
        $this->assertCount(2, $itemResults[0]['add_ons']);
        $this->assertEquals('Naan', $itemResults[0]['add_ons'][0]['name']);
        $this->assertEquals('Dip Sauce', $itemResults[0]['add_ons'][1]['name']);
    }
}
