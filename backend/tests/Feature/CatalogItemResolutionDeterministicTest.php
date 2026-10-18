<?php

namespace Tests\Feature;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogItemResolutionDeterministicTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected CatalogSearchService $catalogService;
    protected CustomerChoiceGrounder $grounder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->catalogService = app(CatalogSearchService::class);
        $this->grounder = app(CustomerChoiceGrounder::class);

        $this->business = Business::create([
            'name' => 'Pizza & Burger Station',
            'slug' => 'pizza-burger-'.uniqid(),
            'type' => 'restaurant',
        ]);
    }

    public function test_exact_name_match_ranks_ahead_of_description_match(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Fast Food',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // Item 1: fries with mention of zinger burger in description
        $fries = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Crispy French Fries',
            'description' => 'Goes well with a Zinger Burger',
            'price' => 200.00,
            'is_available' => true,
        ]);

        // Item 2: actual zinger burger
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'description' => 'Crispy fried chicken fillet in sesame bun',
            'price' => 550.00,
            'is_available' => true,
        ]);

        $results = $this->catalogService->search($this->business->id, 'Zinger Burger');

        $this->assertNotEmpty($results);
        $this->assertEquals((string) $burger->id, $results[0]['id'], 'Zinger Burger must rank first');
        $this->assertGreaterThan(
            $results[1]['match_score'] ?? 0,
            $results[0]['match_score'],
            'Exact name match must have strictly higher score than description match'
        );
    }

    public function test_stable_deterministic_ranking_across_repeated_invocations(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Deals',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Super Deal B',
            'description' => 'Delicious combo meal deal',
            'price' => 999.00,
            'is_available' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Super Deal A',
            'description' => 'Delicious combo meal deal',
            'price' => 999.00,
            'is_available' => true,
        ]);

        $firstRun = $this->catalogService->search($this->business->id, 'Super Deal');
        $secondRun = $this->catalogService->search($this->business->id, 'Super Deal');
        $thirdRun = $this->catalogService->search($this->business->id, 'Super Deal');

        $firstOrder = array_column($firstRun, 'id');
        $secondOrder = array_column($secondRun, 'id');
        $thirdOrder = array_column($thirdRun, 'id');

        $this->assertEquals($firstOrder, $secondOrder, 'Repeated searches must be 100% deterministic');
        $this->assertEquals($secondOrder, $thirdOrder, 'Repeated searches must be 100% deterministic');
        // 'Super Deal A' should sort before 'Super Deal B' alphabetically on tie
        $this->assertEquals('Super Deal A', $firstRun[0]['name']);
    }

    public function test_ambiguity_detection_for_general_queries(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Pizzas',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Fajita Pizza',
            'price' => 1200.00,
            'is_available' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Pepperoni Pizza',
            'price' => 1300.00,
            'is_available' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'BBQ Chicken Pizza',
            'price' => 1350.00,
            'is_available' => true,
        ]);

        // Test via SearchCatalogTool
        $tool = new SearchCatalogTool($this->catalogService);
        $result = $tool->execute(['query' => 'Pizza'], ['business_id' => $this->business->id]);

        $this->assertTrue($result['is_ambiguous'] ?? false, 'Broad query without single winner must be flagged ambiguous');
        $this->assertNotEmpty($result['ambiguous_candidates'] ?? []);
        $this->assertStringContainsString('Pizza', $result['clarification_prompt'] ?? '');
    }

    public function test_alias_match_scores_higher_than_partial_keyword_match(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $zinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Deluxe',
            'aliases' => ['crispy burger', 'fried chicken burger'],
            'price' => 550.00,
            'is_available' => true,
        ]);

        $beef = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Beef Burger',
            'description' => 'Juicy grilled beef patty',
            'price' => 600.00,
            'is_available' => true,
        ]);

        $results = $this->catalogService->search($this->business->id, 'crispy burger');

        $this->assertNotEmpty($results);
        $this->assertEquals((string) $zinger->id, $results[0]['id'], 'Item with exact alias match must rank first');
    }

    public function test_customer_choice_grounder_variant_aware_matching(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Pizza',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Fajita Pizza',
            'price' => 1000.00,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1600.00,
            'is_available' => true,
        ]);

        $fajita->load('variants');

        $items = collect([$fajita]);

        $matched = $this->grounder->matchPhraseToMenuItems($items, '1 large fajita pizza');

        $this->assertEquals('resolved', $matched['status'], 'Variant-aware phrase must resolve');
        $this->assertEquals((string) $fajita->id, (string) $matched['item']->id);
    }
}
