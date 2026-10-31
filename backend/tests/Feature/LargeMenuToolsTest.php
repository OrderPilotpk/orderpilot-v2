<?php

namespace Tests\Feature;

use App\Domain\Agent\Tools\Restaurant\BrowseMenuTool;
use App\Domain\Agent\Tools\Restaurant\SearchMenuTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * Every earlier test used a nine-item menu. A real restaurant has well over a hundred dishes; the menu tools
 * must stay inside the model's tool-result limit and still answer truthfully.
 */
class LargeMenuToolsTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    private ToolContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_large')->build();
        $this->context = new ToolContext($this->fixture->business, $this->fixture->conversation, null, null);
    }

    public function test_the_fixture_is_a_realistic_size(): void
    {
        $this->assertGreaterThanOrEqual(150, MenuItem::count());
        $this->assertSame(18, MenuCategory::count());
        $this->assertSame(8, MenuDeal::count());
        $this->assertGreaterThan(0, MenuItem::where('is_available', false)->count());
    }

    public function test_the_whole_menu_fits_the_limit_and_says_when_it_is_not_complete(): void
    {
        $result = app(BrowseMenuTool::class)->execute([], $this->context);

        $this->assertLessThanOrEqual((int) Config::get('agent.kernel.max_tool_result_chars'), strlen(json_encode($result->data)));
        $this->assertFalse($result->data['complete'], 'A menu this big cannot be listed in full; the model is told so.');
        $this->assertNotEmpty($result->data['note']);
        $this->assertGreaterThanOrEqual(18, count($result->data['categories']));
    }

    public function test_one_category_is_returned_in_full_whatever_the_case_of_its_name(): void
    {
        foreach (['Karahi', 'karahi', 'KARAHI'] as $name) {
            $result = app(BrowseMenuTool::class)->execute(['category' => $name], $this->context);

            $this->assertTrue($result->data['complete'], $name);
            $this->assertStringContainsString('Mutton Karahi', json_encode($result->data), $name);
            $this->assertLessThanOrEqual((int) Config::get('agent.kernel.max_tool_result_chars'), strlen(json_encode($result->data)));
        }
    }

    public function test_search_separates_look_alike_dishes_and_stays_small(): void
    {
        $result = app(SearchMenuTool::class)->execute(['query' => 'biryani'], $this->context);

        $names = array_column((array) $result->data['items'], 'name');
        foreach (['Chicken Biryani', 'Mutton Biryani', 'Beef Biryani', 'Sindhi Biryani'] as $expected) {
            $this->assertContains($expected, $names);
        }
        $this->assertLessThan(6000, strlen(json_encode($result->data)));
    }

    public function test_the_category_summary_of_a_big_menu_speaks_the_customers_language(): void
    {
        $menus = app(\App\Domain\Agent\Restaurant\MenuDeliveryService::class);

        $english = $menus->textMenu($this->fixture->business);
        $this->assertStringContainsString('Our menu has 18 categories', $english);
        $this->assertStringContainsString('Tell us which category', $english);

        $roman = $menus->textMenu($this->fixture->business, 'roman_urdu');
        $this->assertStringContainsString('Hamare menu mein 18 categories hain', $roman);
        $this->assertStringNotContainsString('Our menu has', $roman);
        $this->assertStringContainsString('Karahi', $roman, 'Category names stay in the restaurant own words.');

        $urdu = $menus->textMenu($this->fixture->business, 'urdu');
        $this->assertStringContainsString('کیٹیگریز', $urdu);
    }

    public function test_an_unavailable_dish_is_reported_as_unavailable(): void
    {
        $result = app(SearchMenuTool::class)->execute(['query' => 'lahori karahi'], $this->context);

        $lahori = collect((array) $result->data['items'])->firstWhere('name', 'Lahori Karahi');
        $this->assertNotNull($lahori);
        $this->assertFalse($lahori['available']);
    }
}
