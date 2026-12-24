<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Tools\Restaurant\SearchMenuTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA-WA-2: search_menu finds a category asked for by name, and a miss lists the categories, so the model offers
 * them instead of saying "not on our menu".
 */
class SearchMenuCategoryTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $business = $this->fixture->business;
        $beverages = MenuCategory::create(['business_id' => $business->id, 'name' => 'Beverages', 'is_active' => true]);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $beverages->id, 'name' => 'Pakola', 'price' => 90, 'is_available' => true]);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $beverages->id, 'name' => 'Lassi', 'price' => 150, 'is_available' => true]);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $beverages->id, 'name' => 'Sold Out Shake', 'price' => 300, 'is_available' => false]);
    }

    private function search(string $query): array
    {
        return app(SearchMenuTool::class)->execute(['query' => $query], new ToolContext($this->fixture->business, $this->fixture->conversation, null))->forModel();
    }

    /** @return array<string, array<int, string>> category name => item names */
    private function categoryItems(array $result): array
    {
        $out = [];
        foreach ($result['data']['categories'] ?? [] as $category) {
            $out[$category['category']] = array_column($category['items'], 'name');
        }

        return $out;
    }

    public function test_a_category_name_returns_its_available_items(): void
    {
        foreach (['beverages', 'Beverage main kia hai', 'BEVERAGE?'] as $query) {
            $result = $this->search($query);
            $this->assertSame('ok', $result['status'], $query);
            $items = $this->categoryItems($result);
            $this->assertArrayHasKey('Beverages', $items, $query);
            $this->assertEqualsCanonicalizing(['Pakola', 'Lassi'], $items['Beverages'], $query);
            $this->assertNotEmpty($result['data']['categories'][0]['items'][0]['item_id'], 'items carry the IDs ordering needs');
        }
    }

    public function test_the_fixture_drinks_category_is_found_by_its_name(): void
    {
        $this->assertContains('Coke', $this->categoryItems($this->search('drinks'))['Drinks'] ?? []);
    }

    public function test_a_dish_search_does_not_list_a_whole_category(): void
    {
        $result = $this->search('zinger burger');
        $this->assertSame('ok', $result['status']);
        $this->assertArrayNotHasKey('categories', $result['data']);
    }

    public function test_a_miss_lists_the_menu_categories_instead_of_denying(): void
    {
        $result = $this->search('plain water xyz');

        $this->assertSame('not_found', $result['status']);
        $this->assertStringContainsString('before saying something is not on the menu', $result['message']);
        $this->assertContains('Beverages', $result['data']['menu_categories']);
        $this->assertContains('Drinks', $result['data']['menu_categories']);
    }

    public function test_another_business_categories_never_appear(): void
    {
        $other = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
        $juices = MenuCategory::create(['business_id' => $other->id, 'name' => 'Juices', 'is_active' => true]);
        MenuItem::create(['business_id' => $other->id, 'category_id' => $juices->id, 'name' => 'Other Tenant Juice', 'price' => 200, 'is_available' => true]);

        $this->assertSame('not_found', $this->search('juices')['status']);
        $this->assertNotContains('Juices', $this->search('qqq nothing')['data']['menu_categories']);
    }
}
