<?php

namespace Tests\Feature;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/** The cart (also used by the storefront) refuses a dish or deal whose price was never set: the order would be free. */
class ZeroPriceCartGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_dish_without_a_price_cannot_be_added_to_a_cart(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $item = MenuItem::where('business_id', $fixture->business->id)->where('name', 'Coke')->firstOrFail();
        $carts = app(RestaurantCartService::class);
        $cart = $carts->getOrCreateCart((string) $fixture->business->id, (string) $fixture->conversation->id);
        $item->update(['price' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PRICE_NOT_SET');

        $carts->addItem($cart, (string) $item->id, 1);
    }

    public function test_a_deal_without_a_price_cannot_be_added_to_a_cart(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $deal = MenuDeal::where('business_id', $fixture->business->id)->firstOrFail();
        $deal->update(['price' => 0]);
        $carts = app(RestaurantCartService::class);
        $cart = $carts->getOrCreateCart((string) $fixture->business->id, (string) $fixture->conversation->id);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PRICE_NOT_SET');

        $carts->addDeal($cart, (string) $deal->id, 1);
    }

    public function test_a_priced_dish_is_still_added(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $item = MenuItem::where('business_id', $fixture->business->id)->where('name', 'Coke')->firstOrFail();
        $carts = app(RestaurantCartService::class);
        $cart = $carts->getOrCreateCart((string) $fixture->business->id, (string) $fixture->conversation->id);

        $cart = $carts->addItem($cart, (string) $item->id, 2);

        $this->assertSame(2, (int) $cart->items()->sum('quantity'));
    }
}
