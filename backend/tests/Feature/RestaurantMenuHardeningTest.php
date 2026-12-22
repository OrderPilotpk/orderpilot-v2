<?php

namespace Tests\Feature;

use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\Restaurant\Services\MenuDealService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\MenuService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantMenuHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $businessA;

    private Business $businessB;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->businessA = Business::create([
            'name' => 'Burger House A',
            'slug' => 'burger-house-a',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->businessB = Business::create([
            'name' => 'Pizza House B',
            'slug' => 'pizza-house-b',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create();

        BusinessMember::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);

        $this->token = $this->owner->createToken('test')->plainTextToken;
    }

    private function authHeaders(string $businessId): array
    {
        return [
            'Authorization' => "Bearer {$this->token}",
            'X-Business-Id' => $businessId,
        ];
    }

    /** 1. CATEGORY DELETE MUST NOT SILENTLY WIPE ITEMS */
    public function test_cannot_delete_category_that_contains_menu_items(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Burgers',
            'is_active' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Beef Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->deleteJson("/api/v1/restaurant/menu/categories/{$category->id}");

        $response->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $response->json('error.code'));
        $this->assertArrayHasKey('category', $response->json('error.details'));
        $this->assertDatabaseHas('menu_categories', ['id' => $category->id]);
    }

    /** 1b. EMPTY CATEGORY DELETION SUCCEEDS */
    public function test_can_delete_empty_category(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Empty Drinks',
            'is_active' => true,
        ]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->deleteJson("/api/v1/restaurant/menu/categories/{$category->id}");

        $response->assertStatus(200);
        $this->assertDatabaseMissing('menu_categories', ['id' => $category->id]);
    }

    /** 2. TENANT INTEGRITY: CATEGORY ASSIGNMENT */
    public function test_cannot_assign_item_to_category_belonging_to_another_business(): void
    {
        $categoryB = MenuCategory::create([
            'business_id' => $this->businessB->id,
            'name' => 'Foreign Category',
            'is_active' => true,
        ]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $categoryB->id,
                'name' => 'Hacked Item',
                'price' => 500,
            ]);

        $response->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $response->json('error.code'));
        $this->assertArrayHasKey('category_id', $response->json('error.details'));
    }

    /** 2b. TENANT INTEGRITY: DEAL ITEM ASSIGNMENT */
    public function test_cannot_create_deal_bundling_items_from_another_business(): void
    {
        $catA = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Cat A']);
        $catB = MenuCategory::create(['business_id' => $this->businessB->id, 'name' => 'Cat B']);

        $itemA = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catA->id,
            'name' => 'Biryani A',
            'price' => 600,
            'is_available' => true,
        ]);

        $itemB = MenuItem::create([
            'business_id' => $this->businessB->id,
            'category_id' => $catB->id,
            'name' => 'Pizza B',
            'price' => 1200,
            'is_available' => true,
        ]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/deals', [
                'name' => 'Cross-Tenant Combo',
                'price' => 1500,
                'group_name' => 'Special Deals',
                'items' => [
                    ['menu_item_id' => $itemA->id, 'quantity' => 1],
                    ['menu_item_id' => $itemB->id, 'quantity' => 1],
                ],
            ]);

        $response->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $response->json('error.code'));
        $this->assertArrayHasKey('items', $response->json('error.details'));
    }

    /** 3. AI STRUCTURED FIELDS MUST NEVER BE FABRICATED */
    public function test_omitted_ai_structured_fields_remain_null(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Drinks',
        ]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $category->id,
                'name' => 'Plain Water',
                'price' => 50,
            ]);

        $response->assertStatus(201);
        $itemData = $response->json('data');

        $this->assertNull($itemData['spice_level']);
        $this->assertNull($itemData['dietary_type']);
        $this->assertNull($itemData['serving_size']);
        $this->assertNull($itemData['prep_time_minutes']);
        $this->assertEmpty($itemData['ingredients']);
        $this->assertEmpty($itemData['aliases']);

        $dbItem = MenuItem::findOrFail($itemData['id']);
        $this->assertNull($dbItem->spice_level);
        $this->assertNull($dbItem->dietary_type);
        $this->assertNull($dbItem->serving_size);
        $this->assertNull($dbItem->prep_time_minutes);
    }

    /** 5a. DEALS HARDENING: SOLD-OUT ITEMS REJECTED IN DEAL CREATION */
    public function test_cannot_create_deal_with_sold_out_items(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Burgers']);
        $soldOutItem = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Sold Out Burger',
            'price' => 500,
            'is_available' => false,
        ]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/deals', [
                'name' => 'Sold Out Combo',
                'price' => 450,
                'group_name' => 'Special Deals',
                'items' => [
                    ['menu_item_id' => $soldOutItem->id, 'quantity' => 1],
                ],
            ]);

        $response->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $response->json('error.code'));
        $this->assertArrayHasKey('items', $response->json('error.details'));
    }

    /** 5e. DEALS HARDENING: BLOCK DELETING MENU ITEM ATTACHED TO ACTIVE DEAL */
    public function test_cannot_delete_menu_item_referenced_in_active_deal(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Sides']);
        $menuItem = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Combo Fries',
            'price' => 300,
            'is_available' => true,
        ]);

        $deal = MenuDeal::create([
            'business_id' => $this->businessA->id,
            'name' => 'Super Deal',
            'price' => 800,
            'group_name' => 'Special Deals',
            'is_available' => true,
        ]);

        MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $menuItem->id,
            'quantity' => 1,
            'price' => 300,
        ]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->deleteJson("/api/v1/restaurant/menu/{$menuItem->id}");

        $response->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $response->json('error.code'));
        $this->assertArrayHasKey('item', $response->json('error.details'));
        $this->assertDatabaseHas('menu_items', ['id' => $menuItem->id]);
    }

    /** 6. ITEM AVAILABILITY TOGGLE MUST BE TRUTHFUL */
    public function test_availability_toggle_persists_exact_desired_state(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Curries']);
        $item = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Toggle Dish',
            'price' => 400,
            'is_available' => true,
        ]);

        $res1 = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->patchJson("/api/v1/restaurant/menu/{$item->id}", [
                'is_available' => false,
            ]);
        $res1->assertStatus(200);
        $this->assertFalse($res1->json('data.is_available'));
        $this->assertFalse($item->fresh()->is_available);

        $res2 = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->patchJson("/api/v1/restaurant/menu/{$item->id}", [
                'is_available' => true,
            ]);
        $res2->assertStatus(200);
        $this->assertTrue($res2->json('data.is_available'));
        $this->assertTrue($item->fresh()->is_available);
    }

    /** 9. CONCURRENT EDIT / STALE WRITE PROTECTION */
    public function test_concurrent_edit_conflict_detection(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Rice']);
        $item = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Original Name',
            'price' => 500,
            'is_available' => true,
        ]);

        $staleTimestamp = $item->updated_at->toISOString();

        // Simulate concurrent update by Manager B
        $item->name = 'Updated by Manager B';
        $item->updated_at = now()->addMinutes(5);
        $item->save();

        // Manager A attempts to save with stale timestamp
        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->patchJson("/api/v1/restaurant/menu/{$item->id}", [
                'name' => 'Overwrite by Manager A',
                'updated_at' => $staleTimestamp,
            ]);

        $response->assertStatus(422);
        $this->assertEquals('VALIDATION_ERROR', $response->json('error.code'));
        $this->assertArrayHasKey('updated_at', $response->json('error.details'));
        $this->assertEquals('Updated by Manager B', $item->fresh()->name);
    }

    /** 10 & 5d. STOREFRONT RESPECTS ACTIVE/AVAILABILITY STATE AND SHOWS CORRECT DEAL ITEM NAMES */
    public function test_storefront_menu_filters_inactive_categories_and_sold_out_items_and_formats_deals(): void
    {
        $activeCat = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Active Category',
            'is_active' => true,
        ]);

        $inactiveCat = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Inactive Category',
            'is_active' => false,
        ]);

        $availableItem = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $activeCat->id,
            'name' => 'Available Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $soldOutItem = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $activeCat->id,
            'name' => 'Sold Out Burger',
            'price' => 600,
            'is_available' => false,
        ]);

        $inactiveCatItem = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $inactiveCat->id,
            'name' => 'Inactive Dish',
            'price' => 700,
            'is_available' => true,
        ]);

        $validDeal = MenuDeal::create([
            'business_id' => $this->businessA->id,
            'name' => 'Valid Deal',
            'price' => 750,
            'group_name' => 'Special Deals',
            'is_available' => true,
        ]);

        MenuDealItem::create([
            'menu_deal_id' => $validDeal->id,
            'menu_item_id' => $availableItem->id,
            'quantity' => 2,
            'price' => 500,
            'special_instructions' => 'Spicy',
        ]);

        $response = $this->getJson("/api/v1/storefront/{$this->businessA->slug}/menu");

        $response->assertStatus(200);
        $data = $response->json('data');

        // Check categories
        $categoryNames = collect($data['categories'])->pluck('name')->all();
        $this->assertContains('Active Category', $categoryNames);
        $this->assertNotContains('Inactive Category', $categoryNames);

        // Check products
        $productNames = collect($data['products'])->pluck('name')->all();
        $this->assertContains('Available Burger', $productNames);
        $this->assertNotContains('Sold Out Burger', $productNames);
        $this->assertNotContains('Inactive Dish', $productNames);

        // Check deals formatting
        $this->assertCount(1, $data['deals']);
        $dealData = $data['deals'][0];
        $this->assertEquals('Valid Deal', $dealData['title']);
        $this->assertEquals('Available Burger (Spicy)', $dealData['products'][0]['name']);
        $this->assertEquals(2, $dealData['products'][0]['quantity']);
    }

    /** 11. REAL ADD-ON QUANTITY + CANONICAL PRICING + TAMPER PROOF */
    public function test_menu_item_addon_relational_pricing_and_tamper_proofing(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Main Courses']);

        // Raita is a normal MenuItem with canonical price = 50
        $raita = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Raita',
            'price' => 50,
            'is_available' => true,
        ]);

        // Beef Biryani attaches Raita as relational add-on
        $biryani = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Beef Biryani',
            'price' => 300,
            'is_available' => true,
        ]);

        $addOn = MenuItemAddOn::create([
            'business_id' => $this->businessA->id,
            'item_id' => $biryani->id,
            'addon_item_id' => $raita->id,
            'name' => 'Raita',
            'price' => 50,
            'is_available' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Biryani Fan',
            'phone' => '+923001234567',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->businessA->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->businessA->id, $conversation->id);

        // Customer requests 4 x Beef Biryani + 4 x Raita, attempting to pass a spoofed price of 5 PKR
        $cart = $cartService->addItem($cart, $biryani->id, 4, null, [
            [
                'id' => $addOn->id,
                'addon_item_id' => $raita->id,
                'name' => 'Raita',
                'price' => 5, // Client manipulated price
                'quantity' => 4,
            ],
        ]);

        $cartItem = $cart->items()->first();

        // 4 Biryani @ 300 = 1200
        // 4 x (1 Raita @ 50 canonical) = 200
        // Total line_total = 1400
        $this->assertNotNull($cartItem);
        $this->assertEquals(1400.00, (float) $cartItem->line_total);
        $this->assertEquals(1400.00, (float) $cart->subtotal);
        $this->assertEquals(50.00, (float) $cartItem->add_ons_snapshot[0]['price']);
        $this->assertEquals(4, (int) $cartItem->add_ons_snapshot[0]['quantity']);
    }

    /** 12. DETACH ADD-ON BY ID IS SAFE AND NON-FUZZY */
    public function test_detach_addon_by_id_does_not_affect_similar_named_addons(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Burgers']);
        $burger = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Cheeseburger',
            'price' => 450,
        ]);

        $cheeseItem = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $category->id, 'name' => 'Cheese', 'price' => 50]);
        $sauceItem = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $category->id, 'name' => 'Cheese Sauce', 'price' => 70]);
        $sliceItem = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $category->id, 'name' => 'Cheese Slice', 'price' => 40]);

        $addOn1 = MenuItemAddOn::create(['business_id' => $this->businessA->id, 'item_id' => $burger->id, 'addon_item_id' => $cheeseItem->id, 'name' => 'Cheese', 'price' => 50]);
        $addOn2 = MenuItemAddOn::create(['business_id' => $this->businessA->id, 'item_id' => $burger->id, 'addon_item_id' => $sauceItem->id, 'name' => 'Cheese Sauce', 'price' => 70]);
        $addOn3 = MenuItemAddOn::create(['business_id' => $this->businessA->id, 'item_id' => $burger->id, 'addon_item_id' => $sliceItem->id, 'name' => 'Cheese Slice', 'price' => 40]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/add-ons/detach', [
                'addon_id' => $addOn1->id,
                'parent_item_id' => $burger->id,
            ]);

        $response->assertStatus(200);
        $this->assertDatabaseMissing('menu_item_add_ons', ['id' => $addOn1->id]);
        $this->assertDatabaseHas('menu_item_add_ons', ['id' => $addOn2->id]);
        $this->assertDatabaseHas('menu_item_add_ons', ['id' => $addOn3->id]);
    }

    /** 13. DEAL VARIANT USES STABLE IDENTITY ACROSS RENAMES */
    public function test_deal_variant_uses_stable_identity_across_renames(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Pizzas']);
        $pizza = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 800,
        ]);

        $variant = MenuItemVariant::create([
            'business_id' => $this->businessA->id,
            'item_id' => $pizza->id,
            'name' => 'Large',
            'price_override' => 1400,
        ]);

        $deal = MenuDeal::create([
            'business_id' => $this->businessA->id,
            'name' => 'Family Feast',
            'price' => 1200,
            'group_name' => 'Special Deals',
            'is_available' => true,
        ]);

        MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $pizza->id,
            'variant_id' => $variant->id,
            'quantity' => 1,
        ]);

        // Rename variant from "Large" to "Family Size"
        $variant->update(['name' => 'Family Size']);

        // Verify Deal Service resolves the new variant name and variant price without fallback issues
        $dealService = app(MenuDealService::class);
        $formatted = $dealService->formatDeal($deal->fresh(['items.menuItem.variants', 'items.variant']));

        $this->assertEquals('Chicken Tikka Pizza (Family Size)', $formatted['items'][0]['name']);
        $this->assertEquals(1400.00, $formatted['items'][0]['price']);

        // Add deal to cart and prove no undefined variable errors
        $customer = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Deal Customer',
            'phone' => '+923009876543',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->businessA->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->businessA->id, $conversation->id);
        $cart = $cartService->addDeal($cart, $deal->id, 1);
        $cartItem = $cart->items()->first();

        $this->assertNotNull($cartItem);
        $this->assertEquals(1200.00, (float) $cartItem->line_total);
    }

    /** 14. BULK CATEGORY DELETE IS ALL-OR-NOTHING */
    public function test_bulk_category_delete_fails_atomically_if_any_contains_items(): void
    {
        $cat1 = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Empty 1']);
        $cat2 = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Has Items']);
        $cat3 = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Empty 2']);

        MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $cat2->id,
            'name' => 'Test Item in Cat 2',
            'price' => 200,
        ]);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/categories/bulk-delete', [
                'ids' => [$cat1->id, $cat2->id, $cat3->id],
            ]);

        $response->assertStatus(422);
        $this->assertDatabaseHas('menu_categories', ['id' => $cat1->id]);
        $this->assertDatabaseHas('menu_categories', ['id' => $cat2->id]);
        $this->assertDatabaseHas('menu_categories', ['id' => $cat3->id]);
    }

    /** 15. ATOMIC BULK CSV IMPORT ROLLBACK ON FAILURE */
    public function test_bulk_import_rolls_back_atomically_on_failure(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'General']);

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/bulk-import', [
                'items' => [
                    ['name' => 'Item 1', 'price' => 100, 'category_id' => $category->id],
                    ['name' => 'Item 2', 'price' => 200, 'category_id' => $category->id],
                    ['name' => '', 'price' => -50, 'category_id' => $category->id], // Invalid name and price
                ],
            ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('menu_items', ['name' => 'Item 1']);
        $this->assertDatabaseMissing('menu_items', ['name' => 'Item 2']);
    }

    /** 16. OWNER FLOW: ATTACH REAL MENU ITEM, SAVE, AND RELOAD */
    public function test_owner_addon_attach_save_and_reload_persists_stable_item_id(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Mains']);
        $raita = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Mint Raita',
            'price' => 60,
            'is_available' => true,
        ]);

        $biryani = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Special Beef Biryani',
            'price' => 400,
            'is_available' => true,
        ]);

        // Owner attaches Raita to Biryani
        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->patchJson("/api/v1/restaurant/menu/{$biryani->id}", [
                'add_ons' => [
                    [
                        'addon_item_id' => $raita->id,
                        'name' => 'Mint Raita',
                    ],
                ],
            ]);

        $response->assertStatus(200);
        $attached = $response->json('data.add_ons');
        $this->assertCount(1, $attached);
        $this->assertEquals($raita->id, $attached[0]['addon_item_id']);
        $this->assertEquals(60.00, (float) $attached[0]['price']);

        // Reopen / reload item via API
        $reloadRes = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->getJson('/api/v1/restaurant/menu/items');

        $reloadRes->assertStatus(200);
        $items = collect($reloadRes->json('data'));
        $reloadedBiryani = $items->firstWhere('id', $biryani->id);
        $this->assertNotNull($reloadedBiryani);
        $this->assertEquals($raita->id, $reloadedBiryani['add_ons'][0]['addon_item_id']);
        $this->assertEquals(60.00, (float) $reloadedBiryani['add_ons'][0]['price']);
        $this->assertNotEmpty($reloadedBiryani['created_at'], 'the dashboard sorts "Newest first" by it');
    }

    /** 17. UNATTACHED ADD-ON REJECTED IN CART */
    public function test_unattached_addon_rejected_in_cart_addition(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Mains']);
        $burger = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Plain Burger',
            'price' => 300,
            'is_available' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Test Customer',
            'phone' => '+923001112233',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->businessA->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->businessA->id, $conversation->id);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("One or more invalid add-ons specified for 'Plain Burger'.");

        $cartService->addItem($cart, $burger->id, 1, null, [
            [
                'id' => 'unattached_addon_999',
                'name' => 'Hacked Addon',
                'price' => 10,
                'quantity' => 1,
            ],
        ]);
    }

    /** 18. END-TO-END ORDER CREATION RETAINS STABLE ADDON IDENTITY SNAPSHOT */
    public function test_end_to_end_order_creation_persists_stable_addon_identity_snapshot(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Mains']);
        $raita = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Zeera Raita',
            'price' => 50,
            'is_available' => true,
        ]);

        $biryani = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Chicken Biryani Single',
            'price' => 250,
            'is_available' => true,
        ]);

        $addOn = MenuItemAddOn::create([
            'business_id' => $this->businessA->id,
            'item_id' => $biryani->id,
            'addon_item_id' => $raita->id,
            'name' => 'Zeera Raita',
            'price' => 50,
            'is_available' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Order Customer',
            'phone' => '+923004445566',
            'delivery_address' => 'House 12, Street 3',
        ]);

        $this->businessA->update([
            'metadata' => [
                'delivery_fee' => 50.00,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
            ],
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->businessA->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $tz = 'Asia/Karachi';
        $now = Carbon::now($tz);
        $dayOfWeek = (int) $now->format('w');
        BusinessHour::create([
            'business_id' => $this->businessA->id,
            'day_of_week' => $dayOfWeek,
            'is_closed' => false,
            'open_time' => '00:00',
            'close_time' => '23:59',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->businessA->id, $conversation->id);
        $cart = $cartService->addItem($cart, $biryani->id, 2, null, [
            [
                'id' => $addOn->id,
                'addon_item_id' => $raita->id,
                'name' => 'Zeera Raita',
                'price' => 999, // client spoofed price ignored
                'quantity' => 2,
            ],
        ]);

        // Create order via RestaurantOrderService
        $orderService = app(RestaurantOrderService::class);
        $sysAuth = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue((string)$this->businessA->id, (string)$conversation->id, \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER);
        $orderData = $orderService->createFromCart($this->businessA->id, $conversation->id, [
            'fulfillment_type' => 'delivery',
            'customer_name' => 'Order Customer',
            'customer_phone' => '+923004445566',
            'delivery_address' => 'House 12, Street 3',
        ], null, $sysAuth);

        $order = RestaurantOrder::find($orderData['order_id'] ?? $orderData['id']);
        $this->assertNotNull($order);
        // 2 Biryani @ 250 = 500. 2 Raita @ 50 = 100. Subtotal = 600.
        $this->assertEquals(600.00, (float) $order->subtotal);

        $orderItem = $order->items()->first();
        $this->assertNotNull($orderItem);
        $this->assertEquals('Chicken Biryani Single', $orderItem->item_name_snapshot);
        $this->assertIsArray($orderItem->add_ons_snapshot);
        $this->assertEquals('Zeera Raita', $orderItem->add_ons_snapshot[0]['name']);
        $this->assertEquals(50.00, (float) $orderItem->add_ons_snapshot[0]['price']);
        $this->assertEquals(2, (int) $orderItem->add_ons_snapshot[0]['quantity']);
    }

    /** 19. CSV IMPORT RETRY IDEMPOTENCY */
    public function test_bulk_csv_import_retry_idempotency_safeguards(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Desserts']);
        $idempotencyKey = 'unique_csv_import_batch_123';

        $itemsPayload = [
            ['name' => 'Gulab Jamun', 'price' => 150, 'category_id' => $category->id],
            ['name' => 'Kheer', 'price' => 200, 'category_id' => $category->id],
        ];

        // 1. First import attempt
        $res1 = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/bulk-import', [
                'idempotency_key' => $idempotencyKey,
                'items' => $itemsPayload,
            ]);

        $res1->assertStatus(200);
        $this->assertCount(2, $res1->json('data.items'));
        $this->assertEquals(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Gulab Jamun')->count());
        $this->assertEquals(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Kheer')->count());

        // 2. Client retry of exact same import with same idempotency key
        $res2 = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/bulk-import', [
                'idempotency_key' => $idempotencyKey,
                'items' => $itemsPayload,
            ]);

        $res2->assertStatus(200);
        $this->assertCount(2, $res2->json('data.items'));
        // Count must remain 1 (no duplicate creation)
        $this->assertEquals(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Gulab Jamun')->count());
        $this->assertEquals(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Kheer')->count());

        // 3. New import with different key
        $res3 = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/bulk-import', [
                'idempotency_key' => 'another_csv_import_batch_456',
                'items' => [
                    ['name' => 'Rasmalai', 'price' => 250, 'category_id' => $category->id],
                ],
            ]);

        $res3->assertStatus(200);
        $this->assertEquals(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Rasmalai')->count());
    }

    /** A key whose items were all deleted is no longer a retry: importing again creates the items (owner report, 22 Dec). */
    public function test_reimport_after_deleting_the_imported_items_creates_them_again(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Desserts']);
        $payload = ['idempotency_key' => 'menu_image_same_key', 'items' => [
            ['name' => 'Gulab Jamun', 'price' => 150, 'category_id' => $category->id],
            ['name' => 'Kheer', 'price' => 200, 'category_id' => $category->id],
        ]];
        $import = fn () => $this->withHeaders($this->authHeaders($this->businessA->id))->postJson('/api/v1/restaurant/menu/bulk-import', $payload);

        $import()->assertStatus(200);
        MenuItem::where('business_id', $this->businessA->id)->delete();

        $again = $import()->assertStatus(200);
        $this->assertCount(2, $again->json('data.items'), 'the deleted items are created again, not "skipped"');
        $this->assertSame(2, MenuItem::where('business_id', $this->businessA->id)->count());

        // A real retry right after (all items still exist) still adds nothing.
        $this->assertCount(2, $import()->assertStatus(200)->json('data.items'));
        $this->assertSame(2, MenuItem::where('business_id', $this->businessA->id)->count());
    }

    /** Some imported items deleted: the key is stale, the deleted ones come back and the kept ones are not doubled. */
    public function test_reimport_after_deleting_some_imported_items_restores_only_those(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Desserts']);
        $payload = ['idempotency_key' => 'menu_image_partial_key', 'items' => [
            ['name' => 'Gulab Jamun', 'price' => 150, 'category_id' => $category->id],
            ['name' => 'Kheer', 'price' => 200, 'category_id' => $category->id],
        ]];
        $import = fn () => $this->withHeaders($this->authHeaders($this->businessA->id))->postJson('/api/v1/restaurant/menu/bulk-import', $payload);

        $import()->assertStatus(200);
        MenuItem::where('business_id', $this->businessA->id)->where('name', 'Kheer')->delete();

        $again = $import()->assertStatus(200);
        $this->assertSame(['Kheer'], array_column($again->json('data.items'), 'name'));
        $this->assertSame(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Gulab Jamun')->count());
        $this->assertSame(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Kheer')->count());
    }

    /** 20. DATABASE-LEVEL UNIQUE CONSTRAINT ON [ITEM_ID, ADDON_ITEM_ID] */
    public function test_database_level_unique_constraint_blocks_duplicate_addon_relationship(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Grill']);
        $burger = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $category->id, 'name' => 'Smash Burger', 'price' => 500]);
        $sauce = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $category->id, 'name' => 'Secret Sauce', 'price' => 80]);

        // First attachment succeeds
        MenuItemAddOn::create([
            'business_id' => $this->businessA->id,
            'item_id' => $burger->id,
            'addon_item_id' => $sauce->id,
            'name' => 'Secret Sauce',
            'price' => 80,
            'is_available' => true,
        ]);

        // Second duplicate attachment fails with DB unique violation exception
        $this->expectException(QueryException::class);
        MenuItemAddOn::create([
            'business_id' => $this->businessA->id,
            'item_id' => $burger->id,
            'addon_item_id' => $sauce->id,
            'name' => 'Secret Sauce Duplicate',
            'price' => 80,
            'is_available' => true,
        ]);
    }

    /** 21. AI / TOOL / CART ORDER BOUNDARY WITH STABLE ADDON IDENTITY & CANONICAL PRICING */
    public function test_ai_order_boundary_stable_addon_identity_and_canonical_pricing(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Rice']);
        $biryani = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $category->id, 'name' => 'Special Biryani', 'price' => 400, 'is_available' => true]);
        $raita = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $category->id, 'name' => 'Mint Raita', 'price' => 60, 'is_available' => true]);
        $unattachedSalad = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $category->id, 'name' => 'Fresh Salad', 'price' => 100, 'is_available' => true]);

        // Attach Mint Raita to Special Biryani
        $addOn = MenuItemAddOn::create([
            'business_id' => $this->businessA->id,
            'item_id' => $biryani->id,
            'addon_item_id' => $raita->id,
            'name' => 'Mint Raita',
            'price' => 60,
            'is_available' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'AI Customer',
            'phone' => '+923009998877',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->businessA->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $this->businessA->update([
            'metadata' => [
                'delivery_fee' => 0.00,
                'feature_overrides' => [
                    'order_placement' => true,
                ],
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
            ],
        ]);

        $tz = 'Asia/Karachi';
        $now = Carbon::now($tz);
        $dayOfWeek = (int) $now->format('w');
        BusinessHour::create([
            'business_id' => $this->businessA->id,
            'day_of_week' => $dayOfWeek,
            'is_closed' => false,
            'open_time' => '00:00',
            'close_time' => '23:59',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->businessA->id, $conversation->id);

        // 1. Attempting to add unattached add-on is strictly rejected
        try {
            $cartService->addItem($cart, $biryani->id, 1, null, [
                [
                    'id' => 'fake_addon_id',
                    'addon_item_id' => $unattachedSalad->id,
                    'name' => 'Fresh Salad',
                    'price' => 100,
                    'quantity' => 1,
                ],
            ]);
            $this->fail('Expected InvalidArgumentException for unattached add-on');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('invalid add-ons specified', $e->getMessage());
        }

        // 2. Adding valid attached add-on succeeds with canonical price overriding spoofed price
        $cart = $cartService->addItem($cart, $biryani->id, 2, null, [
            [
                'id' => $addOn->id,
                'addon_item_id' => $raita->id,
                'name' => 'Mint Raita',
                'price' => 1, // Manipulated spoof price
                'quantity' => 2,
            ],
        ]);

        // 3. AI CreateOrderTool execution converts cart to order preserving stable identity snapshot
        $msgInit = \App\Models\Message::create([
            'business_id' => $this->businessA->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'delivery to House 123, Street 4 cod',
            'status' => 'received',
        ]);

        // 3. AI CreateOrderTool execution converts cart to order preserving stable identity snapshot
        $createOrderTool = app(CreateOrderTool::class);
        $toolResult = $createOrderTool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 123, Street 4',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->businessA->id,
            'conversation_id' => $conversation->id,
            'incoming_text' => $msgInit->content,
            'incoming_message_id' => (string) $msgInit->id,
        ]);

        $snapshotId = $toolResult['snapshot_id'];

        $issuedAt = now();
        $promptMsg = \App\Models\Message::create([
            'business_id' => $this->businessA->id,
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order summary prompt',
            'status' => 'sent',
            'metadata' => ['checkout_summary_snapshot_id' => $snapshotId],
            'created_at' => $issuedAt,
        ]);

        app(\App\Domain\AI\Services\OrderConfirmationGuard::class)->markPromptIssued(
            $conversation,
            (string) $promptMsg->id,
            $snapshotId,
            $issuedAt
        );

        $msgConfirm = \App\Models\Message::create([
            'business_id' => $this->businessA->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'status' => 'received',
            'created_at' => $issuedAt->copy()->addSeconds(2),
        ]);

        $toolResult = $createOrderTool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 123, Street 4',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->businessA->id,
            'conversation_id' => $conversation->id,
            'incoming_text' => $msgConfirm->content,
            'incoming_message_id' => (string) $msgConfirm->id,
        ]);

        $this->assertNull($toolResult['error'] ?? null, 'Tool failed: '.json_encode($toolResult));
        $this->assertTrue($toolResult['success'] ?? false);

        $order = RestaurantOrder::where('business_id', $this->businessA->id)
            ->where('conversation_id', $conversation->id)
            ->first();

        $this->assertNotNull($order);
        // 2 Biryani @ 400 = 800. 2 Raita @ 60 = 120. Total = 920.
        $this->assertEquals(920.00, (float) $order->total);

        $orderItem = $order->items()->first();
        $this->assertNotNull($orderItem);
        $this->assertEquals('Special Biryani', $orderItem->item_name_snapshot);
        $this->assertCount(1, $orderItem->add_ons_snapshot);
        $this->assertEquals('Mint Raita', $orderItem->add_ons_snapshot[0]['name']);
        $this->assertEquals(60.00, (float) $orderItem->add_ons_snapshot[0]['price']);
        $this->assertEquals(2, (int) $orderItem->add_ons_snapshot[0]['quantity']);
    }

    /** 22. LEGACY ADD-ON PRESERVATION DURING RE-SAVE & EXPLICIT RETIREMENT ONLY */
    public function test_legacy_addon_preservation_during_resave_and_explicit_retirement_only(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Specials']);
        $biryani = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Legacy Biryani',
            'price' => 350,
        ]);

        $realRaitaItem = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Relational Raita Item',
            'price' => 50,
        ]);

        // Create 2 legacy add-on rows (addon_item_id = null)
        $legacyRaita = MenuItemAddOn::create([
            'business_id' => $this->businessA->id,
            'item_id' => $biryani->id,
            'addon_item_id' => null,
            'name' => 'Legacy Raita Row',
            'price' => 45,
            'is_available' => true,
        ]);

        $legacySalad = MenuItemAddOn::create([
            'business_id' => $this->businessA->id,
            'item_id' => $biryani->id,
            'addon_item_id' => null,
            'name' => 'Legacy Salad Row',
            'price' => 30,
            'is_available' => true,
        ]);

        $menuService = app(MenuService::class);

        // 1. Ordinary item re-save (e.g. updating description without touching add-ons or adding unrelated add-on)
        $menuService->updateMenuItem($biryani, [
            'description' => 'Updated fragrant biryani description',
            'add_ons' => [], // Empty relational add-ons sent by UI
        ]);

        // Both legacy rows must remain preserved in database!
        $this->assertDatabaseHas('menu_item_add_ons', ['id' => $legacyRaita->id, 'name' => 'Legacy Raita Row']);
        $this->assertDatabaseHas('menu_item_add_ons', ['id' => $legacySalad->id, 'name' => 'Legacy Salad Row']);

        // 2. Explicitly linking a replacement for Legacy Raita only
        $menuService->updateMenuItem($biryani, [
            'add_ons' => [
                [
                    'addon_item_id' => $realRaitaItem->id,
                    'name' => 'Relational Raita Item',
                    'price' => 50,
                    'replaces_addon_id' => $legacyRaita->id, // Explicit retirement token for Legacy Raita
                ],
            ],
        ]);

        // Legacy Raita is now retired/removed
        $this->assertDatabaseMissing('menu_item_add_ons', ['id' => $legacyRaita->id]);

        // Unrelated Legacy Salad remains intact!
        $this->assertDatabaseHas('menu_item_add_ons', ['id' => $legacySalad->id, 'name' => 'Legacy Salad Row']);

        // Relational Raita is active
        $this->assertDatabaseHas('menu_item_add_ons', [
            'item_id' => $biryani->id,
            'addon_item_id' => $realRaitaItem->id,
        ]);
    }

    public function test_bulk_csv_import_disallows_duplicates_and_persists_all_fields(): void
    {
        $category = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Fast Food']);

        // 1. Pre-create an item
        MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Existing Burger',
            'price' => 500,
        ]);

        $payload = [
            'items' => [
                // Duplicate of pre-existing item (must be skipped)
                [
                    'name' => 'existing burger',
                    'price' => 550,
                    'category_id' => $category->id,
                ],
                // Brand new item with all fields populated
                [
                    'name' => 'Gourmet Beef Burger',
                    'price' => 850,
                    'category_id' => $category->id,
                    'description' => 'Prime beef patty with cheddar cheese',
                    'aliases' => ['smash beef', 'burger'],
                    'ingredients' => ['Beef', 'Cheddar', 'Brioche'],
                    'spice_level' => 'mild',
                    'dietary_type' => 'halal',
                    'serving_size' => '1 Person',
                    'prep_time_minutes' => 15,
                    'variants' => [
                        ['name' => 'Single', 'price_override' => 850],
                        ['name' => 'Double', 'price_override' => 1150],
                    ],
                ],
                // Duplicate within the same batch (must be skipped)
                [
                    'name' => 'Gourmet Beef Burger',
                    'price' => 900,
                    'category_id' => $category->id,
                ],
            ],
        ];

        $response = $this->withHeaders($this->authHeaders($this->businessA->id))
            ->postJson('/api/v1/restaurant/menu/bulk-import', $payload);

        $response->assertStatus(200);

        // Only 1 item should have been created (Gourmet Beef Burger)
        $this->assertCount(1, $response->json('data.items'));

        // Existing burger remains exactly 1 count
        $this->assertEquals(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Existing Burger')->count());

        // Gourmet Beef Burger count is exactly 1 (duplicate in batch skipped)
        $this->assertEquals(1, MenuItem::where('business_id', $this->businessA->id)->where('name', 'Gourmet Beef Burger')->count());

        // Verify all fields are properly saved
        $imported = MenuItem::where('business_id', $this->businessA->id)->where('name', 'Gourmet Beef Burger')->first();
        $this->assertNotNull($imported);
        $this->assertEquals('Prime beef patty with cheddar cheese', $imported->description);
        $this->assertEquals(['smash beef', 'burger'], $imported->aliases);
        $this->assertEquals(['Beef', 'Cheddar', 'Brioche'], $imported->ingredients);
        $this->assertEquals('mild', $imported->spice_level);
        $this->assertEquals('halal', $imported->dietary_type);
        $this->assertEquals('1 Person', $imported->serving_size);
        $this->assertEquals(15, $imported->prep_time_minutes);
        $this->assertCount(2, $imported->variants);
    }
}
