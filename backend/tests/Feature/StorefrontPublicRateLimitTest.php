<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * QA-OPS-6: menu browsing and ordering from one shared address (mobile CGNAT, restaurant wifi) must not use one budget.
 * Menu reads and orders have their own counters, per restaurant and address; a flood is still refused.
 */
class StorefrontPublicRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const IP = '203.0.113.50';

    private function restaurant(string $slug): array
    {
        $business = Business::create([
            'name' => 'Limit '.$slug, 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business',
            'metadata' => ['table_ordering' => ['enabled' => true, 'tables' => ['1'], 'require_customer_name' => true, 'require_customer_phone' => true, 'auto_confirm' => true]],
        ]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Menu']);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Burger', 'price' => 500, 'is_available' => true]);

        return [$business, $item];
    }

    private function order(Business $business, MenuItem $item, array $overrides = [], array $headers = [])
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders($headers)->postJson("/api/v1/storefront/{$business->slug}/orders", array_merge([
            'table_number' => '1',
            'table_token' => TableToken::generate($business->id, '1'),
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'customer_name' => 'Guest',
            'customer_phone' => '+923001234567',
        ], $overrides));
    }

    public function test_35_menu_loads_then_an_order_from_the_same_address_succeeds(): void
    {
        [$business, $item] = $this->restaurant('limit-menu-order');

        for ($i = 1; $i <= 35; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => self::IP])->getJson("/api/v1/storefront/{$business->slug}/menu")->assertOk();
        }

        $this->order($business, $item)->assertStatus(201);
    }

    public function test_an_order_flood_beyond_the_new_limit_is_refused_logged_and_does_not_touch_another_restaurant(): void
    {
        [$business, $item] = $this->restaurant('limit-flood');
        [$other, $otherItem] = $this->restaurant('limit-other');
        Log::spy();

        // Refused early (bad table QR) so no order is written, but each attempt counts against the order limit.
        for ($i = 1; $i <= 120; $i++) {
            $this->order($business, $item, ['table_token' => str_repeat('0', 64)])->assertStatus(403);
        }
        $this->order($business, $item)->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');

        // Menu reads keep their own budget, and another restaurant's order budget from the same address is untouched.
        $this->withServerVariables(['REMOTE_ADDR' => self::IP])->getJson("/api/v1/storefront/{$business->slug}/menu")->assertOk();
        $this->order($other, $otherItem)->assertStatus(201);

        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context) use ($business) {
            return $message === 'storefront.rate_limited'
                && $context['restaurant_slug'] === $business->slug
                && $context['limiter'] === 'storefront-order'
                && ! in_array(self::IP, $context, true);
        })->once();
    }

    public function test_one_table_visit_token_is_held_to_its_own_share_of_the_address_budget(): void
    {
        [$business, $item] = $this->restaurant('limit-session');
        $headers = ['X-Table-Session-Token' => str_repeat('a', 64)];

        for ($i = 1; $i <= 30; $i++) {
            $this->order($business, $item, [], $headers)->assertStatus(403);
        }
        $this->order($business, $item, [], $headers)->assertStatus(429);

        // Another guest at the same address (no visit token yet) still orders.
        $this->flushHeaders();
        $this->order($business, $item)->assertStatus(201);
    }

    public function test_menu_flood_is_counted_per_restaurant(): void
    {
        [$business] = $this->restaurant('limit-menu-a');
        [$other] = $this->restaurant('limit-menu-b');

        for ($i = 1; $i <= 240; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => self::IP])->getJson("/api/v1/storefront/{$business->slug}/menu")->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => self::IP])->getJson("/api/v1/storefront/{$business->slug}/menu")->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => self::IP])->getJson("/api/v1/storefront/{$other->slug}/menu")->assertOk();
    }
}
