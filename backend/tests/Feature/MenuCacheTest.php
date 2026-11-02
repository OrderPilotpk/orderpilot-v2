<?php

namespace Tests\Feature;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Domain\Restaurant\Services\MenuCache;
use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Services\MenuService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The menu is cached per business (storefront page and bot catalog). The cache must save the database work on
 * repeat visits and must never show an old menu after the restaurant changes it.
 */
class MenuCacheTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private MenuCategory $category;

    private MenuItem $zinger;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->business = $this->makeBusiness('menu-cache-a');
        $this->category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Burgers', 'sort_order' => 1, 'is_active' => true]);
        $this->zinger = $this->makeItem($this->business, $this->category, 'Zinger Burger', 550);
    }

    private function makeBusiness(string $slug): Business
    {
        return Business::create(['name' => 'Cache '.$slug, 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business', 'ai_enabled' => true]);
    }

    private function makeItem(Business $business, MenuCategory $category, string $name, int $price, bool $available = true): MenuItem
    {
        return MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => $name, 'price' => $price, 'is_available' => $available, 'sort_order' => 1]);
    }

    private function storefront(?Business $business = null): array
    {
        $response = $this->getJson('/api/v1/storefront/'.($business ?? $this->business)->slug.'/menu')->assertOk();

        return $response->json('data');
    }

    private function productNames(array $menu): array
    {
        return collect($menu['products'])->pluck('name')->sort()->values()->all();
    }

    private function browse(?Business $business = null): array
    {
        return app(CatalogSearchService::class)->browse(($business ?? $this->business)->id);
    }

    private function menuQueryCount(callable $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/from "(menu_items|menu_categories|menu_item_variants|menu_item_add_ons|menu_deals|menu_deal_items)"/', $q['query']))->count();
        DB::disableQueryLog();

        return $queries;
    }

    public function test_a_repeat_storefront_visit_does_not_read_the_menu_tables_again(): void
    {
        $first = $this->menuQueryCount(fn () => $this->storefront());
        $second = $this->menuQueryCount(fn () => $this->storefront());

        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, $second, 'the second visit is served from the cache');
    }

    public function test_a_repeat_bot_catalog_call_does_not_read_the_menu_tables_again(): void
    {
        $first = $this->menuQueryCount(fn () => $this->browse());
        $second = $this->menuQueryCount(fn () => $this->browse());

        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, $second);
        $this->assertSame(1, $this->browse()['total_items']);
    }

    public function test_changing_an_item_shows_in_both_storefront_and_bot_at_once(): void
    {
        $this->assertEquals(550, $this->storefront()['products'][0]['price']);
        $this->assertEquals(550, $this->browse()['categories'][0]['items'][0]['price']);

        $this->zinger->update(['price' => 650, 'name' => 'Zinger Deluxe']);

        $this->assertEquals(650, $this->storefront()['products'][0]['price']);
        $this->assertSame('Zinger Deluxe', $this->storefront()['products'][0]['name']);
        $this->assertEquals(650, $this->browse()['categories'][0]['items'][0]['price']);
    }

    public function test_marking_an_item_unavailable_or_adding_and_deleting_items_is_reflected(): void
    {
        $this->assertSame(['Zinger Burger'], $this->productNames($this->storefront()));

        $fries = $this->makeItem($this->business, $this->category, 'Fries', 150);
        $this->assertSame(['Fries', 'Zinger Burger'], $this->productNames($this->storefront()));
        $this->assertSame(2, $this->browse()['total_items']);

        $fries->update(['is_available' => false]);
        $this->assertSame(['Zinger Burger'], $this->productNames($this->storefront()));
        $this->assertSame(1, $this->browse()['total_items']);

        $this->zinger->delete();
        $this->assertSame([], $this->productNames($this->storefront()));
        $this->assertSame('empty', $this->browse()['catalog_status']);
    }

    public function test_variants_add_ons_and_categories_are_reflected(): void
    {
        $this->storefront();
        $this->browse();

        MenuItemVariant::create(['business_id' => $this->business->id, 'item_id' => $this->zinger->id, 'name' => 'Large', 'price_override' => 750, 'is_available' => true]);
        $this->assertSame('Large', $this->storefront()['products'][0]['variants'][0]['name']);
        $this->assertSame('Large', $this->browse()['categories'][0]['items'][0]['variants'][0]['name']);

        MenuItemAddOn::create(['business_id' => $this->business->id, 'item_id' => $this->zinger->id, 'name' => 'Extra cheese', 'price' => 50, 'is_available' => true]);
        $this->assertSame('Extra cheese', $this->storefront()['products'][0]['addOns'][0]['name']);

        $this->category->update(['name' => 'Signature Burgers']);
        $this->assertSame('Signature Burgers', $this->storefront()['categories'][0]['name']);
        $this->assertSame('Signature Burgers', $this->browse()['categories'][0]['name']);
    }

    public function test_deals_and_their_items_are_reflected(): void
    {
        $this->assertSame([], $this->storefront()['deals']);
        $this->assertSame(0, $this->browse()['total_deals']);

        $deal = MenuDeal::create(['business_id' => $this->business->id, 'name' => 'Zinger Combo', 'price' => 600, 'is_available' => true]);
        MenuDealItem::create(['menu_deal_id' => $deal->id, 'menu_item_id' => $this->zinger->id, 'quantity' => 1]);

        $this->assertSame('Zinger Combo', $this->storefront()['deals'][0]['title']);
        $this->assertSame(1, $this->browse()['total_deals']);

        // A deal item is a row of its own: changing it must also refresh the cache.
        $deal->items()->first()->update(['quantity' => 3]);
        $this->assertSame(3, $this->storefront()['deals'][0]['products'][0]['quantity']);

        $deal->update(['is_available' => false]);
        $this->assertSame([], $this->storefront()['deals']);
        $this->assertSame(0, $this->browse()['total_deals']);
    }

    public function test_bulk_deletes_through_the_menu_service_refresh_the_cache(): void
    {
        $fries = $this->makeItem($this->business, $this->category, 'Fries', 150);
        $other = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Sides', 'sort_order' => 2, 'is_active' => true]);
        $this->assertCount(2, $this->storefront()['products']);
        $this->assertCount(2, $this->storefront()['categories']);

        CurrentBusinessResolver::set($this->business);
        app(MenuService::class)->bulkDeleteMenuItems([$fries->id]);
        $this->assertSame(['Zinger Burger'], $this->productNames($this->storefront()));

        app(MenuService::class)->bulkDeleteCategories([$other->id]);
        $this->assertCount(1, $this->storefront()['categories']);
    }

    public function test_one_restaurants_change_does_not_touch_another_restaurants_cache(): void
    {
        $other = $this->makeBusiness('menu-cache-b');
        $otherCategory = MenuCategory::create(['business_id' => $other->id, 'name' => 'Pizza', 'sort_order' => 1, 'is_active' => true]);
        $this->makeItem($other, $otherCategory, 'Margherita', 900);

        $this->storefront();
        $this->storefront($other);
        $otherVersion = MenuCache::version($other->id);

        $this->zinger->update(['price' => 999]);

        $this->assertSame($otherVersion, MenuCache::version($other->id), 'the other restaurant keeps its cache');
        $this->assertSame(['Margherita'], $this->productNames($this->storefront($other)));
        $this->assertSame(['Zinger Burger'], $this->productNames($this->storefront()));
        $this->assertSame(0, $this->menuQueryCount(fn () => $this->storefront($other)));
    }

    public function test_the_cache_is_per_category_for_the_bot(): void
    {
        $sides = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Sides', 'sort_order' => 2, 'is_active' => true]);
        $this->makeItem($this->business, $sides, 'Fries', 150);
        $service = app(CatalogSearchService::class);

        $this->assertSame(1, $service->browse($this->business->id, 'Sides')['total_items']);
        $this->assertSame(2, $service->browse($this->business->id)['total_items']);
        $this->assertSame(1, $service->browse($this->business->id, 'sides')['total_items'], 'category name is case insensitive');
    }

    protected function tearDown(): void
    {
        CurrentBusinessResolver::clear();
        parent::tearDown();
    }
}
