<?php

namespace Tests\Feature;

use App\Domain\Agent\Restaurant\MenuDeliveryService;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A real menu is often one item per size ("Ranch Pizza - Medium 10 inch"). The text menu shows each dish once with its
 * sizes, and writes a size list that is the same for many dishes only once.
 */
class MenuTextGroupingTest extends TestCase
{
    use RefreshDatabase;

    private const LADDER = [['P.Pan 7 inch', 1000], ['Medium 10 inch', 2000], ['Large 12 inch', 3000], ['Extra Large 13 inch', 3700], ['Party Size 16 inch', 4600]];

    private $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = app(FixtureRegistry::class)->make('restaurant_large')->build()->business;
        MenuDeal::query()->delete();
        MenuItem::query()->delete();
        MenuCategory::query()->delete();
    }

    private function item(string $category, string $name, float $price): void
    {
        $cat = MenuCategory::firstOrCreate(['business_id' => $this->business->id, 'name' => $category]);
        MenuItem::create(['business_id' => $this->business->id, 'category_id' => $cat->id, 'name' => $name, 'price' => $price, 'is_available' => true]);
    }

    private function pizzas(string $category, array $names): void
    {
        foreach ($names as $name) {
            foreach (self::LADDER as [$size, $price]) {
                $this->item($category, "{$name} Pizza - {$size}", $price);
            }
        }
    }

    private function realMenu(): void
    {
        $this->pizzas('Chicken Pizzas', ['Ranch', 'Creamy Super Max', 'Royal Crown', 'Peri Max', 'Chicken Max', 'Malai Boti', 'Creamy Tikka', 'Afghani Tikka', 'BBQ Chicken Tikka', 'Chicken Fajita', 'Fajita Sensation', 'Spicy Italian', 'Italian Light', 'Kebab Super Max', 'Sriracha', 'Pepperoni & Chicken', 'Smoky Dynamite Chicken']);
        $this->pizzas('Beef & Veggie Pizzas', ['Spicy Beef Deluxe', 'Beef Afghani', 'Beef & Pepperoni', 'Cheese & Pepperoni', 'Beef Super Max', 'Cheese Max', 'Veggie Max']);
        foreach ([['Spicy Korean Wings - 6 Pcs', 650], ['Spicy Korean Wings - 12 Pcs', 1200], ['Cheesy Garlic Bread - 4 Pcs', 450], ['Arabian Nuggets - 5 Pcs', 600], ['Arabian Nuggets - 12 Pcs', 1200], ['Garlic Mayo Dip Sauce', 100], ['Coleslaw - 150 g', 100]] as [$n, $p]) {
            $this->item('Appetizers', $n, $p);
        }
        foreach ([['Stick-O-Sandwich', 750], ['Chicken Sandwich', 850], ['Beef Sandwich', 850]] as [$n, $p]) {
            $this->item('Sandwiches', $n, $p);
        }
        foreach ([['Pepsi Soft Drink - 345 ml', 120], ['Pepsi Soft Drink - 1 Litre', 200], ['Pepsi Soft Drink - 1.5 Litres', 250], ['Mango Juice', 100]] as [$n, $p]) {
            $this->item('Beverages', $n, $p);
        }
        $this->item('Desserts', 'Lava Cake', 400);
    }

    public function test_a_size_list_shared_by_many_dishes_is_written_once_and_the_whole_menu_is_one_message(): void
    {
        $this->realMenu();

        $messages = app(MenuDeliveryService::class)->textMenuMessages($this->business);

        $this->assertCount(1, $messages, 'Pizza Max full menu fits in one WhatsApp message.');
        $text = $messages[0];
        $this->assertLessThanOrEqual(MenuDeliveryService::MAX_TEXT_CHARS, mb_strlen($text));
        $this->assertSame(1, substr_count($text, 'P.Pan 7 inch Rs 1,000 · Medium 10 inch Rs 2,000 · Large 12 inch Rs 3,000 · Extra Large 13 inch Rs 3,700 · Party Size 16 inch Rs 4,600') - 1, 'The shared sizes appear once per category (two pizza categories).');
        $this->assertStringContainsString('• Ranch Pizza', $text);
        $this->assertStringContainsString('• Smoky Dynamite Chicken Pizza', $text);
        $this->assertStringContainsString('• Veggie Max Pizza', $text);
        $this->assertStringContainsString('• Spicy Korean Wings — 6 Pcs Rs 650 · 12 Pcs Rs 1,200', $text);
        $this->assertStringContainsString('• Pepsi Soft Drink — 345 ml Rs 120 · 1 Litre Rs 200 · 1.5 Litres Rs 250', $text);
        $this->assertStringContainsString('• Garlic Mayo Dip Sauce — Rs 100', $text);
        $this->assertStringContainsString('• Lava Cake — Rs 400', $text);
        $this->assertStringNotContainsString('Ranch Pizza - ', $text, 'The size is not repeated on every line.');
    }

    public function test_sizes_entered_in_a_different_order_still_share_the_size_list(): void
    {
        $this->pizzas('Chicken Pizzas', ['Ranch', 'Peri Max', 'Royal Crown']);
        foreach ([['Party Size 16 inch', 4600], ['P.Pan 7 inch', 1000], ['Large 12 inch', 3000], ['Medium 10 inch', 2000], ['Extra Large 13 inch', 3700]] as [$size, $price]) {
            $this->item('Chicken Pizzas', "BBQ Pizza - {$size}", $price);
        }

        $text = app(MenuDeliveryService::class)->textMenu($this->business);

        $this->assertSame(1, substr_count($text, 'P.Pan 7 inch Rs 1,000 · Medium 10 inch Rs 2,000'));
        $this->assertStringContainsString('• BBQ Pizza'."
", $text.''."
");
        $this->assertStringNotContainsString('• BBQ Pizza —', $text);
    }

    public function test_a_price_that_was_never_set_is_not_quoted_as_zero(): void
    {
        $this->item('Burgers', 'Zinger Burger', 0);
        $this->item('Pieces', 'Spicy Pieces - 2 Pcs', 550);
        $this->item('Pieces', 'Spicy Pieces - 8 Pcs', 0);

        $text = app(MenuDeliveryService::class)->textMenu($this->business);
        $roman = app(MenuDeliveryService::class)->textMenu($this->business, 'roman_urdu');

        $this->assertStringContainsString('• Zinger Burger — price on request', $text);
        $this->assertStringContainsString('2 Pcs Rs 550 · 8 Pcs price on request', $text);
        $this->assertStringNotContainsString('Rs 0', $text);
        $this->assertStringContainsString('price puchh lein', $roman);
    }

    public function test_dishes_with_their_own_prices_keep_their_own_sizes(): void
    {
        $this->item('Pizza', 'Tikka Pizza - Small', 800);
        $this->item('Pizza', 'Tikka Pizza - Large', 1500);
        $this->item('Pizza', 'Fajita Pizza - Small', 900);
        $this->item('Pizza', 'Fajita Pizza - Large', 1700);

        $text = app(MenuDeliveryService::class)->textMenu($this->business);

        $this->assertStringContainsString('• Tikka Pizza — Small Rs 800 · Large Rs 1,500', $text);
        $this->assertStringContainsString('• Fajita Pizza — Small Rs 900 · Large Rs 1,700', $text);
    }

    public function test_a_dish_with_a_single_dash_item_is_shown_as_named(): void
    {
        $this->item('Specials', 'Chef Special - Today Only', 999);

        $this->assertStringContainsString('• Chef Special - Today Only — Rs 999', app(MenuDeliveryService::class)->textMenu($this->business));
    }

    public function test_the_shared_size_list_speaks_the_customers_language(): void
    {
        $this->realMenu();

        $roman = app(MenuDeliveryService::class)->textMenu($this->business, 'roman_urdu');

        $this->assertStringContainsString('Neeche har item ke sizes aur prices', $roman);
    }
}
