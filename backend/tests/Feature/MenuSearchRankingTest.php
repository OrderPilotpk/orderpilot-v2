<?php

namespace Tests\Feature;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Spicy Chicken Pieces" was never found on a menu with 85 chicken pizzas: every word matched, the first eight
 * matches (all pizzas) were kept in database order, and the dish asked for was cut off.
 */
class MenuSearchRankingTest extends TestCase
{
    use RefreshDatabase;

    private $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = app(FixtureRegistry::class)->make('restaurant_large')->build()->business;
        MenuDeal::query()->delete();
        MenuItem::query()->delete();
        MenuCategory::query()->delete();
        $pizzas = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Chicken Pizzas']);
        $broast = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Broast & Zinger']);
        for ($i = 1; $i <= 40; $i++) {
            MenuItem::create(['business_id' => $this->business->id, 'category_id' => $pizzas->id, 'name' => "Spicy Chicken Special {$i} Pizza - Medium 10 inch", 'description' => 'Spicy chicken on tomato sauce.', 'price' => 2000, 'is_available' => true]);
        }
        foreach ([['Spicy Chicken Pieces - 2 Pcs Leg & Thigh', 550], ['Spicy Chicken Pieces - 2 Pcs Breast & Wing', 600], ['Zinger Burger', 500]] as [$name, $price]) {
            MenuItem::create(['business_id' => $this->business->id, 'category_id' => $broast->id, 'name' => $name, 'price' => $price, 'is_available' => true]);
        }
    }

    private function names(string $query, int $limit = 8): array
    {
        return array_column(app(CatalogSearchService::class)->search((string) $this->business->id, $query, null, $limit), 'name');
    }

    public function test_the_dish_named_in_the_query_comes_first_on_a_menu_full_of_look_alikes(): void
    {
        $names = $this->names('Spicy Chicken Pieces');

        $this->assertSame('Spicy Chicken Pieces - 2 Pcs Leg & Thigh', $names[0]);
        $this->assertContains('Spicy Chicken Pieces - 2 Pcs Breast & Wing', array_slice($names, 0, 2));
    }

    public function test_a_misspelt_query_still_finds_it(): void
    {
        $this->assertContains('Spicy Chicken Pieces - 2 Pcs Leg & Thigh', array_slice($this->names('spicy chiken pieces'), 0, 3));
    }

    public function test_an_exact_single_word_still_finds_the_dish(): void
    {
        $this->assertSame('Zinger Burger', $this->names('zinger')[0]);
    }

    public function test_the_limit_is_kept(): void
    {
        $this->assertCount(5, $this->names('chicken', 5));
    }
}
