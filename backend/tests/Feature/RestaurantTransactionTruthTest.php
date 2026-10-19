<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\RestaurantAiProfile;
use App\Domain\AI\Services\ConversationStateSnapshotService;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\SystemPromptComposer;
use App\Domain\AI\Tools\AddDealToCartTool;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\BrowseCatalogTool;
use App\Domain\AI\Tools\GetCurrentOrderTool;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\AI\Tools\UpdateCartAddonsTool;
use App\Domain\AI\Tools\UpdateQuantityTool;
use App\Domain\AI\Tools\RemoveFromCartTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantTransactionTruthTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Customer $customer;
    protected Conversation $conversation;
    protected MenuCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Pizza & Burger Fusion',
            'slug' => 'pizza-burger-fusion',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150.00,
                'delivery_enabled' => true,
                'pickup_enabled' => true,
                'accept_orders_when_closed' => true,
                'ai_reply_style' => 'friendly',
                'ai_response_length' => 'balanced',
                'ai_languages' => [
                    'english' => true,
                    'urdu' => false,
                    'romanUrdu' => true,
                ],
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
                'delivery_zones' => [
                    [
                        'id' => 'zone_latifabad',
                        'name' => 'Latifabad (Units 1-12)',
                        'fee' => 100,
                        'min_order' => 500,
                        'keywords' => ['latifabad', 'unit'],
                    ]
                ],
            ],
            'ai_instructions' => null, // Testing with empty ai_instructions per requirement
        ]);

        $this->category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Main Menu',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Test Customer',
            'phone' => '923001234567',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'sender_phone' => '923001234567',
            'session_state' => 'active',
            'channel_state' => [],
        ]);
    }

    /**
     * TEST CASE A: Broad target matching multiple lines halts with AMBIGUOUS_ADDON_TARGET and 0 mutations.
     */
    public function test_case_a_broad_target_with_multiple_variant_lines_halts_with_ambiguous_addon_target(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Jumbo',
            'price_override' => 1550,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $fajita->id, 1, $large->id);
        $cartService->addItem($cart, $fajita->id, 1, $jumbo->id);

        $caughtException = false;
        try {
            // Broad target = item name or parent menu_item_id which matches 2 cart lines
            $cartService->updateItemAddOns($cart, (string)$fajita->id, [
                ['name' => 'Dip Sauce', 'quantity' => 1],
            ]);
        } catch (\InvalidArgumentException $e) {
            $caughtException = true;
            $this->assertStringStartsWith('AMBIGUOUS_ADDON_TARGET', $e->getMessage());
        }

        $this->assertTrue($caughtException, 'Expected AMBIGUOUS_ADDON_TARGET exception was not thrown.');

        // Verify 0 mutations occurred
        $cartItems = CartItem::where('cart_id', $cart->id)->get();
        $this->assertCount(2, $cartItems);
        $this->assertEmpty($cartItems[0]->add_ons_snapshot);
        $this->assertEmpty($cartItems[1]->add_ons_snapshot);
    }

    /**
     * TEST CASE B: Exact cart_item_id target adds add-on to exact line only.
     */
    public function test_case_b_exact_cart_item_id_target_routes_to_exact_line_only(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Jumbo',
            'price_override' => 1550,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $fajita->id, 1, $large->id);
        $cartService->addItem($cart, $fajita->id, 1, $jumbo->id);

        $largeItem = CartItem::where('cart_id', $cart->id)->where('variant_id', $large->id)->first();
        $jumboItem = CartItem::where('cart_id', $cart->id)->where('variant_id', $jumbo->id)->first();

        // Exact cart_item_id routing
        $cartService->updateItemAddOns($cart, (string)$largeItem->id, [
            ['name' => 'Dip Sauce', 'quantity' => 2],
        ]);

        $largeItem->refresh();
        $jumboItem->refresh();

        $this->assertCount(1, $largeItem->add_ons_snapshot);
        $this->assertEquals('Dip Sauce', $largeItem->add_ons_snapshot[0]['name']);
        $this->assertEquals(2, $largeItem->add_ons_snapshot[0]['quantity']);
        $this->assertEquals(1350, (int)$largeItem->line_total); // 1250 + 2*50

        $this->assertEmpty($jumboItem->add_ons_snapshot);
        $this->assertEquals(1550, (int)$jumboItem->line_total);
    }

    /**
     * TEST CASE C: Explicit Large/Jumbo split through UpdateCartAddonsTool without direct service calls.
     */
    public function test_case_c_explicit_split_through_update_cart_addons_tool_without_direct_service_calls(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Jumbo',
            'price_override' => 1550,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $fajita->id, 1, $large->id);
        $cartService->addItem($cart, $fajita->id, 1, $jumbo->id);

        $largeItem = CartItem::where('cart_id', $cart->id)->where('variant_id', $large->id)->first();
        $jumboItem = CartItem::where('cart_id', $cart->id)->where('variant_id', $jumbo->id)->first();

        $tool = app(UpdateCartAddonsTool::class);
        $res = $tool->execute([
            'add_ons' => [
                [
                    'name' => 'Dip Sauce',
                    'quantity' => 1,
                    'target_cart_item_id' => $largeItem->id,
                ],
                [
                    'name' => 'Dip Sauce',
                    'quantity' => 1,
                    'target' => 'Jumbo',
                ],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 dip sauce large k sath or 1 jumbo k sath',
        ]);

        $this->assertTrue($res['success'] ?? false, 'UpdateCartAddonsTool failed: ' . json_encode($res));

        $largeItem->refresh();
        $jumboItem->refresh();

        $this->assertCount(1, $largeItem->add_ons_snapshot);
        $this->assertEquals(1, $largeItem->add_ons_snapshot[0]['quantity']);
        $this->assertEquals('Dip Sauce', $largeItem->add_ons_snapshot[0]['name']);

        $this->assertCount(1, $jumboItem->add_ons_snapshot);
        $this->assertEquals(1, $jumboItem->add_ons_snapshot[0]['quantity']);
        $this->assertEquals('Dip Sauce', $jumboItem->add_ons_snapshot[0]['name']);
    }

    /**
     * TEST CASE D1: Same-turn variant + structured add-on quantity conservation (lifecycle assertion: requested == pending == final DB).
     */
    public function test_case_d1_same_turn_variant_and_structured_addon_quantity_conservation_full_lifecycle(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Jumbo',
            'price_override' => 1550,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $addToCartTool = app(AddToCartTool::class);
        $updateAddonsTool = app(UpdateCartAddonsTool::class);

        // Turn 1: Structured add_ons with requested_quantity = 2
        $requestedAddonQuantity = 2;
        $res = $addToCartTool->execute([
            'item_id' => $fajita->id,
            'quantity' => 2,
            'add_ons' => [
                ['name' => 'Dip Sauce', 'quantity' => $requestedAddonQuantity],
            ],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 large aur 1 jumbo with 2 dip sauce',
        ]);

        $this->assertTrue($res['success']);
        $this->assertTrue($res['addon_clarification_required'] ?? false);

        // Assert 2 variant lines added without add-ons
        $cartItems = CartItem::where('cart_id', $cart->id)->orderBy('id')->get();
        $this->assertCount(2, $cartItems);
        $this->assertEmpty($cartItems[0]->add_ons_snapshot);
        $this->assertEmpty($cartItems[1]->add_ons_snapshot);

        // Assert pending clarification saved with exact requested quantity
        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? [];
        $this->assertEquals('addon_target_allocation', $pending['type'] ?? '');
        $this->assertCount(1, $pending['requested_add_ons'] ?? []);
        $pendingRequestedQuantity = (int) ($pending['requested_add_ons'][0]['requested_quantity'] ?? 0);
        $this->assertEquals($requestedAddonQuantity, $pendingRequestedQuantity);

        // Turn 2: Follow-up allocation: Large 1, Jumbo 1
        $largeItem = $cartItems[0]->variant_id === $large->id ? $cartItems[0] : $cartItems[1];
        $jumboItem = $cartItems[0]->variant_id === $jumbo->id ? $cartItems[0] : $cartItems[1];

        $resAlloc = $updateAddonsTool->execute([
            'add_ons' => [
                ['name' => 'Dip Sauce', 'quantity' => 1, 'target_cart_item_id' => $largeItem->id],
                ['name' => 'Dip Sauce', 'quantity' => 1, 'target_cart_item_id' => $jumboItem->id],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 large ke sath aur 1 jumbo ke sath',
        ]);

        $this->assertTrue($resAlloc['success'] ?? false);

        // Refresh cart items and assert sum of DB Dip quantities == exactly 2
        $largeItem->refresh();
        $jumboItem->refresh();
        $dbAllocatedQuantity = (int)$largeItem->add_ons_snapshot[0]['quantity'] + (int)$jumboItem->add_ons_snapshot[0]['quantity'];

        // Exact equality assertion: requested quantity == pending requested quantity == final DB allocated quantity
        $this->assertEquals($requestedAddonQuantity, $pendingRequestedQuantity);
        $this->assertEquals($pendingRequestedQuantity, $dbAllocatedQuantity);
        $this->assertEquals(2, $dbAllocatedQuantity);

        // Assert pending clarification is cleared
        $this->conversation->refresh();
        $this->assertEmpty($this->conversation->metadata['pending_clarification'] ?? null);
    }

    /**
     * TEST CASE D2: Same-turn variant + legacy add_on_ids derives quantity from grounded text (never collapses to 1).
     */
    public function test_case_d2_same_turn_variant_and_legacy_addon_ids_derives_quantity_from_grounded_text(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Jumbo',
            'price_override' => 1550,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $addToCartTool = app(AddToCartTool::class);

        // Legacy add_on_ids with text "1 large aur 1 jumbo with 2 dip sauce"
        $res = $addToCartTool->execute([
            'item_id' => $fajita->id,
            'quantity' => 2,
            'add_on_ids' => [$dip->id],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 large aur 1 jumbo with 2 dip sauce',
        ]);

        $this->assertTrue($res['success']);
        $this->assertTrue($res['addon_clarification_required'] ?? false);

        // Assert pending requested quantity is 2 (derived from text), NOT 1 (legacy count)
        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? [];
        $this->assertEquals(2, (int) ($pending['requested_add_ons'][0]['requested_quantity'] ?? 0));
    }

    /**
     * TEST CASE D3: Add-on allocation quantity mismatch halts with zero mutation and retains pending state.
     */
    public function test_case_d3_addon_allocation_quantity_mismatch_halts_with_zero_mutation_and_retains_pending(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Jumbo',
            'price_override' => 1550,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $largeItem = $cartService->addItem($cart, $fajita->id, 1, $large->id);
        $jumboItem = $cartService->addItem($cart, $fajita->id, 1, $jumbo->id);

        // Seed pending clarification with requested_quantity = 2
        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'addon_target_allocation',
                    'created_at' => now()->toIso8601String(),
                    'menu_item_id' => $fajita->id,
                    'requested_add_ons' => [
                        [
                            'id' => (string) $dip->id,
                            'name' => 'Dip Sauce',
                            'requested_quantity' => 2,
                            'allocated_quantity' => 0,
                        ]
                    ],
                    'add_on' => 'Dip Sauce',
                    'quantity' => 2,
                ],
            ],
        ]);

        $updateAddonsTool = app(UpdateCartAddonsTool::class);

        // Attempt over-allocation: Large 2 + Jumbo 2 = 4 (mismatch with requested 2)
        $res = $updateAddonsTool->execute([
            'add_ons' => [
                ['name' => 'Dip Sauce', 'quantity' => 2, 'target_cart_item_id' => $largeItem->id],
                ['name' => 'Dip Sauce', 'quantity' => 2, 'target_cart_item_id' => $jumboItem->id],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 large ke sath aur 2 jumbo ke sath',
        ]);

        $this->assertArrayHasKey('error', $res);
        $this->assertEquals('ADDON_ALLOCATION_QUANTITY_MISMATCH', $res['error']);

        // Assert ZERO cart mutation
        $largeItem->refresh();
        $jumboItem->refresh();
        $this->assertEmpty($largeItem->add_ons_snapshot);
        $this->assertEmpty($jumboItem->add_ons_snapshot);

        // Assert pending clarification remains active
        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertEquals('addon_target_allocation', $pending['type']);
    }

    /**
     * TEST CASE D4: Multi-add-on pending partially resolves safely without clearing unresolved state.
     */
    public function test_case_d4_multi_addon_pending_partially_resolves_without_clearing_unresolved_state(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Jumbo',
            'price_override' => 1550,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $biryani = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Beef Biryani',
            'price' => 520,
            'is_available' => true,
        ]);
        $raita = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $biryani->id,
            'name' => 'Raita',
            'price' => 80,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $fajita->id, 1, $large->id);
        $cartService->addItem($cart, $fajita->id, 1, $jumbo->id);
        $cartService->addItem($cart, $biryani->id, 1);

        $largeItem = CartItem::where('cart_id', $cart->id)->where('variant_id', $large->id)->first();
        $jumboItem = CartItem::where('cart_id', $cart->id)->where('variant_id', $jumbo->id)->first();
        $biryaniItem = CartItem::where('cart_id', $cart->id)->where('menu_item_id', $biryani->id)->first();

        // Seed pending clarification with multi-addons: 2 Dip Sauce + 2 Raita
        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'addon_target_allocation',
                    'created_at' => now()->toIso8601String(),
                    'requested_add_ons' => [
                        [
                            'id' => (string) $dip->id,
                            'name' => 'Dip Sauce',
                            'requested_quantity' => 2,
                            'allocated_quantity' => 0,
                        ],
                        [
                            'id' => (string) $raita->id,
                            'name' => 'Raita',
                            'requested_quantity' => 2,
                            'allocated_quantity' => 0,
                        ],
                    ],
                ],
            ],
        ]);

        $updateAddonsTool = app(UpdateCartAddonsTool::class);

        // Turn 1: Allocate only Dip Sauce (1 Large + 1 Jumbo)
        $resDip = $updateAddonsTool->execute([
            'add_ons' => [
                ['name' => 'Dip Sauce', 'quantity' => 1, 'target_cart_item_id' => $largeItem->id],
                ['name' => 'Dip Sauce', 'quantity' => 1, 'target_cart_item_id' => $jumboItem->id],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 dip sauce large k sath or 1 jumbo k sath',
        ]);

        $this->assertTrue($resDip['success'] ?? false, 'Failed with: ' . json_encode($resDip));

        // Assert Dip Sauce allocated in DB
        $largeItem->refresh();
        $jumboItem->refresh();
        $this->assertEquals(1, $largeItem->add_ons_snapshot[0]['quantity']);
        $this->assertEquals(1, $jumboItem->add_ons_snapshot[0]['quantity']);

        // Assert pending clarification is NOT cleared, and Raita is still pending
        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertCount(1, $pending['requested_add_ons']);
        $this->assertEquals('Raita', $pending['requested_add_ons'][0]['name']);
        $this->assertEquals(2, $pending['requested_add_ons'][0]['requested_quantity']);

        // Turn 2: Allocate Raita (2 Raita for Biryani)
        $resRaita = $updateAddonsTool->execute([
            'add_ons' => [
                ['name' => 'Raita', 'quantity' => 2, 'target_cart_item_id' => $biryaniItem->id],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 raita biryani k liye',
        ]);

        $this->assertTrue($resRaita['success'] ?? false);

        // Now all add-ons are allocated; pending clarification must be cleared
        $this->conversation->refresh();
        $this->assertEmpty($this->conversation->metadata['pending_clarification'] ?? null);
    }

    /**
     * TEST CASE D5: Null pending add-on name cannot crash grounding.
     */
    public function test_case_d5_null_pending_addon_name_cannot_crash_grounding(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $fajita->id, 1);

        // Pending clarification with null add_on and empty requested_add_ons
        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'addon_target_allocation',
                    'created_at' => now()->toIso8601String(),
                    'add_on' => null,
                    'requested_add_ons' => [],
                ],
            ],
        ]);

        $tool = app(UpdateCartAddonsTool::class);

        // Execute tool without crashing
        $res = $tool->execute([
            'add_ons' => [
                ['name' => 'Dip Sauce', 'quantity' => 1],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'dip sauce add krdo',
        ]);

        $this->assertTrue($res['success'] ?? false);
    }


    /**
     * TEST CASE E: Existing-line merge cannot corrupt add-on quantity/snapshot/line_total.
     */
    public function test_case_e_existing_line_merge_preserves_addon_quantities_and_line_total(): void
    {
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);

        // Add 1 Fajita with 2 Dip Sauces
        $cartService->addItem($cart, $fajita->id, 1, null, [
            ['id' => $dip->id, 'quantity' => 2],
        ]);

        // Add 1 Fajita with 1 Dip Sauce -> different configuration, MUST NOT merge
        $cartService->addItem($cart, $fajita->id, 1, null, [
            ['id' => $dip->id, 'quantity' => 1],
        ]);

        $items = CartItem::where('cart_id', $cart->id)->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertEquals(1100, (int)$items[0]->line_total); // 1000 + 2*50
        $this->assertEquals(1050, (int)$items[1]->line_total); // 1000 + 1*50

        // Add another 1 Fajita with 1 Dip Sauce -> identical configuration, MUST merge with item 2
        $cartService->addItem($cart, $fajita->id, 1, null, [
            ['id' => $dip->id, 'quantity' => 1],
        ]);

        $items = CartItem::where('cart_id', $cart->id)->orderBy('id')->get();
        $this->assertCount(2, $items); // Still 2 items
        $mergedItem = $items[1];
        $this->assertEquals(2, $mergedItem->quantity);
        $this->assertEquals(2, $mergedItem->add_ons_snapshot[0]['quantity']); // 1 per unit * 2 units = 2 total
        $this->assertEquals(2100, (int)$mergedItem->line_total); // (1000 * 2) + (50 * 2) = 2100
    }

    /**
     * TEST CASE F: Customer saved delivery_area = 'General' + fresh address 'Latifabad Unit 7, house 45' -> resolves 'Latifabad (Units 1-12)'.
     */
    public function test_case_f_saved_generic_area_overridden_by_fresh_address(): void
    {
        $this->customer->update(['delivery_area' => 'General']);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Beef Burger',
            'price' => 500,
            'is_available' => true,
        ]);
        $cartService->addItem($cart, $burger->id, 2);

        $orderService = app(RestaurantOrderService::class);
        $sysAuth = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue((string)$this->business->id, (string)$this->conversation->id, \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER);
        $orderData = $orderService->createFromCart($this->business->id, $this->conversation->id, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Latifabad Unit 7, house 45',
            'payment_method' => 'cod',
        ], null, $sysAuth);

        $this->assertEquals('Latifabad (Units 1-12)', $orderData['delivery_area']);
        $this->assertEquals(100, (int)$orderData['delivery_fee']);
    }

    /**
     * TEST CASE G: Customer saved delivery_area = 'Qasimabad' + fresh address 'Latifabad Unit 7, house 45' -> resolves Latifabad, not Qasimabad.
     */
    public function test_case_g_stale_delivery_area_overridden_by_fresh_address(): void
    {
        $this->customer->update(['delivery_area' => 'Qasimabad']);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Beef Burger',
            'price' => 500,
            'is_available' => true,
        ]);
        $cartService->addItem($cart, $burger->id, 2);

        $orderService = app(RestaurantOrderService::class);
        $sysAuth = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue((string)$this->business->id, (string)$this->conversation->id, \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER);
        $orderData = $orderService->createFromCart($this->business->id, $this->conversation->id, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Latifabad Unit 7, house 45',
            'payment_method' => 'cod',
        ], null, $sysAuth);

        $this->assertEquals('Latifabad (Units 1-12)', $orderData['delivery_area']);
        $this->assertEquals(100, (int)$orderData['delivery_fee']);
    }

    /**
     * TEST CASE H: Unconfigured delivery fee remains null in ConversationStateSnapshotService active_cart snapshot (never 0.0).
     */
    public function test_case_h_unconfigured_delivery_fee_remains_null_in_snapshot(): void
    {
        $unconfiguredBiz = Business::create([
            'name' => 'No Fee Restaurant',
            'slug' => 'no-fee-restaurant',
            'type' => 'restaurant',
            'phone' => '+923000000000',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_enabled' => true,
                'delivery_fee' => null,
                'delivery_zones' => [],
            ],
        ]);

        $cust = Customer::create([
            'business_id' => $unconfiguredBiz->id,
            'name' => 'No Fee Cust',
            'phone' => '923000000000',
        ]);

        $conv = Conversation::create([
            'business_id' => $unconfiguredBiz->id,
            'customer_id' => $cust->id,
            'channel' => 'whatsapp',
            'sender_phone' => '923000000000',
            'session_state' => 'active',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($unconfiguredBiz->id, $conv->id);

        $cat = MenuCategory::create([
            'business_id' => $unconfiguredBiz->id,
            'name' => 'General',
        ]);

        $item = MenuItem::create([
            'business_id' => $unconfiguredBiz->id,
            'category_id' => $cat->id,
            'name' => 'Test Burger',
            'price' => 500,
            'is_available' => true,
        ]);
        $cartService->addItem($cart, $item->id, 1);

        $snapshotService = app(ConversationStateSnapshotService::class);
        $snapshot = $snapshotService->buildSnapshot($unconfiguredBiz, $conv);

        $this->assertArrayHasKey('active_cart', $snapshot);
        $this->assertNotNull($snapshot['active_cart']);
        $this->assertNull($snapshot['active_cart']['delivery_fee']);
        $this->assertEquals('not_configured', $snapshot['active_cart']['delivery_fee_status']);
        $this->assertFalse($snapshot['active_cart']['is_delivery_fee_configured']);
    }

    /**
     * TEST CASE I: GetCurrentOrderTool with null fulfillment_type returns null (zero fabrication).
     */
    public function test_case_i_get_current_order_with_null_fulfillment_type_returns_null(): void
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'OP-0099',
            'status' => 'confirmed',
            'payment_status' => 'pending',
            'fulfillment_type' => null,
            'subtotal' => 1000,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1000,
            'placed_at' => now(),
        ]);

        $tool = app(GetCurrentOrderTool::class);
        $res = $tool->execute([
            'order_number' => 'OP-0099',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
        ]);

        $this->assertTrue($res['found']);
        $this->assertNull($res['fulfillment_type']);
    }

    /**
     * TEST CASE J: Active draft cart is never represented as historical current_order in ConversationStateSnapshotService.
     */
    public function test_case_j_active_draft_cart_never_represented_as_historical_current_order(): void
    {
        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);

        $snapshotService = app(ConversationStateSnapshotService::class);
        $snapshot = $snapshotService->buildSnapshot($this->business, $this->conversation);

        $this->assertArrayHasKey('active_cart', $snapshot);
        $this->assertArrayNotHasKey('current_order', $snapshot);
    }

    /**
     * TEST CASE K: No concrete menu/add-on inventory examples remain in RestaurantAiProfile prompt or tool schemas.
     */
    public function test_case_k_no_concrete_inventory_examples_remain_in_prompts_or_schemas(): void
    {
        $forbiddenWords = [
            'special zinger',
            'chicken malai boti',
            'naan',
            'dip sauce',
            'extra cheese',
            'cold drinks',
            'fries',
            'raita',
            'dessert',
        ];

        $profile = new RestaurantAiProfile();
        $instructions = strtolower($profile->getSystemInstructions($this->business));
        foreach ($forbiddenWords as $word) {
            $this->assertStringNotContainsString($word, $instructions, "RestaurantAiProfile contains forbidden word: {$word}");
        }

        $tools = [
            app(AddToCartTool::class),
            app(UpdateCartAddonsTool::class),
            app(SearchCatalogTool::class),
            app(BrowseCatalogTool::class),
            app(AddDealToCartTool::class),
        ];

        foreach ($tools as $tool) {
            $schemaJson = strtolower(json_encode([
                'description' => $tool->getDescription(),
                'parameters' => $tool->getParameters(),
            ]));
            foreach ($forbiddenWords as $word) {
                $this->assertStringNotContainsString($word, $schemaJson, get_class($tool) . " schema contains forbidden word: {$word}");
            }
            $this->assertStringContainsString('canonical', $schemaJson, get_class($tool) . " schema should contain canonical directive");
        }
    }

    /**
     * SECTION 12 & 14: Exact Regression - Live User Flow with Empty AI Instructions.
     * Verified DB values:
     * Green Salad: 1 x 250 = 250
     * Beef Cheese Burger: 2 x 780 = 1560
     * Beef Biryani: 1 x 520 = 520
     * Fajita Large: 1 x 1250 = 1250
     * Fajita Jumbo: 1 x 1550 = 1550
     * Dip Sauce: 2 x 50 = 100
     * Raita: 2 x 80 = 160
     * Subtotal: 5390
     * Delivery (Latifabad): 100
     * Grand Total: 5490
     */
    public function test_exact_regression_live_user_flow_and_total_calculation(): void
    {
        // 1. Setup exact menu items
        $salad = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Green Salad',
            'price' => 250,
            'is_available' => true,
        ]);

        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Beef Cheese Burger',
            'price' => 780,
            'is_available' => true,
        ]);

        $biryani = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Beef Biryani',
            'price' => 520,
            'is_available' => true,
        ]);
        $raita = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $biryani->id,
            'name' => 'Raita',
            'price' => 80,
            'is_available' => true,
        ]);

        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Large',
            'price_override' => 1250,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Jumbo',
            'price_override' => 1550,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $fajita->id,
            'name' => 'Dip Sauce',
            'price' => 50,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $addToCartTool = app(AddToCartTool::class);
        $updateAddonsTool = app(UpdateCartAddonsTool::class);
        $orderService = app(RestaurantOrderService::class);

        // Turn 1: Add non-variant items
        $cartService->addItem($cart, $salad->id, 1);
        $cartService->addItem($cart, $burger->id, 2);
        $cartService->addItem($cart, $biryani->id, 1);

        // Request 2 Fajita Pizza (triggers variant requirement)
        $resPizza1 = $addToCartTool->execute([
            'item_id' => $fajita->id,
            'quantity' => 2,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 fajita pizza kro',
        ]);
        $this->assertFalse($resPizza1['success']);
        $this->assertTrue($resPizza1['clarification_required']);

        // Turn 2: Customer specifies "1 l or 1 j"
        $this->conversation->refresh();
        $resPizza2 = $addToCartTool->execute([
            'item_id' => $fajita->id,
            'quantity' => 2,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 l or 1 j',
        ]);
        $this->assertTrue($resPizza2['success']);

        // Verify cart items count after variant resolution:
        // Salad (1) + Burger (1 row with qty 2) + Biryani (1) + Fajita Large (1) + Fajita Jumbo (1) = 5 rows
        $cartItems = CartItem::where('cart_id', $cart->id)->get();
        $this->assertCount(5, $cartItems);

        // Turn 3: Add add-ons: 2 Raita (Biryani) and 2 Dip Sauce (1 Large, 1 Jumbo)
        // 2 Raita routes automatically to Beef Biryani (only compatible item)
        $resAddonsBiryani = $updateAddonsTool->execute([
            'add_ons' => [
                ['name' => 'Raita', 'quantity' => 2],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 raita biryani k liye',
        ]);
        $this->assertTrue($resAddonsBiryani['success'] ?? false);

        // Dip sauce explicitly split between Large and Jumbo through UpdateCartAddonsTool
        $largeCartItem = CartItem::where('cart_id', $cart->id)->where('variant_id', $large->id)->first();
        $jumboCartItem = CartItem::where('cart_id', $cart->id)->where('variant_id', $jumbo->id)->first();

        $resAddonsPizza = $updateAddonsTool->execute([
            'add_ons' => [
                ['name' => 'Dip Sauce', 'quantity' => 1, 'target_cart_item_id' => $largeCartItem->id],
                ['name' => 'Dip Sauce', 'quantity' => 1, 'target' => 'Jumbo'],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 dip sauce large k liye or 1 jumbo k liye',
        ]);
        $this->assertTrue($resAddonsPizza['success'] ?? false);

        // Re-read cart totals
        $cart->refresh();
        $this->assertEquals(5390.00, (float)$cart->subtotal);

        // Finalize order with Latifabad delivery address and Cash on Delivery
        $sysAuth = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue((string)$this->business->id, (string)$this->conversation->id, \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER);
        $orderData = $orderService->createFromCart($this->business->id, $this->conversation->id, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Latifabad Unit 7, house 45, Hyderabad',
            'payment_method' => 'cod',
        ], null, $sysAuth);

        $this->assertEquals('Latifabad (Units 1-12)', $orderData['delivery_area']);
        $this->assertEquals(5390.00, (float)$orderData['subtotal']);
        $this->assertEquals(100.00, (float)$orderData['delivery_fee']);
        $this->assertEquals(5490.00, (float)$orderData['total']);

        // Assert exact DB record values
        $dbOrder = RestaurantOrder::where('id', $orderData['order_id'])->with('items')->first();
        $this->assertNotNull($dbOrder);
        $this->assertEquals('Latifabad (Units 1-12)', $dbOrder->area);
        $this->assertEquals(5390.00, (float)$dbOrder->subtotal);
        $this->assertEquals(100.00, (float)$dbOrder->delivery_fee);
        $this->assertEquals(5490.00, (float)$dbOrder->total);
        $this->assertCount(5, $dbOrder->items);
    }

    /**
     * TEST CASE L: TestAiCommand in isolated mode never deletes existing real customer inbound messages.
     */
    public function test_case_l_test_ai_command_never_deletes_existing_real_inbound_messages(): void
    {
        $mockEngine = new class implements \App\Domain\AI\Contracts\ChatbotEngine {
            public function respond(\App\Models\Conversation $conversation, \App\Models\Message $message, array $options = []): array {
                return [
                    'success' => true,
                    'reply' => 'Diagnostic simulated reply',
                    'intent' => 'inquiry',
                    'confidence' => 0.99,
                    'used_tools' => [],
                    'status_code' => 200,
                ];
            }
        };
        $this->app->instance(\App\Domain\AI\Contracts\ChatbotEngine::class, $mockEngine);

        $realMessage = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'real customer message',
            'status' => 'received',
        ]);

        $initialCount = \App\Models\Message::where('conversation_id', $this->conversation->id)->count();

        // Run isolated diagnostic command without --text
        $this->artisan('orderpilot:test-ai', [
            'conversation_id' => (string) $this->conversation->id,
        ])->assertSuccessful();

        // Assert original real message still exists and is untouched
        $refreshedMessage = \App\Models\Message::find($realMessage->id);
        $this->assertNotNull($refreshedMessage);
        $this->assertEquals('real customer message', $refreshedMessage->content);
        $this->assertEquals($initialCount, \App\Models\Message::where('conversation_id', $this->conversation->id)->count());
    }

    /**
     * TEST CASE M1: True TestAi isolation — mutating tools are rejected/stripped in diagnostic read-only mode.
     */
    public function test_case_m1_isolated_diagnostic_mode_rejects_mutating_tools_and_keeps_cart_and_order_untouched(): void
    {
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Classic Burger',
            'price' => 450,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $burger->id, 1);
        $initialCartCount = $cart->fresh()->items()->count();
        $initialCartTotal = $cart->fresh()->total_amount;

        $addToCartTool = app(AddToCartTool::class);

        // Attempt direct tool execution with diagnostic_read_only in context
        $result = $addToCartTool->execute([
            'item_id' => (string) $burger->id,
            'quantity' => 5,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'add 5 items',
            'diagnostic_read_only' => true,
        ]);

        $this->assertFalse($result['success'] ?? true);
        $this->assertEquals('MUTATION_DISABLED_IN_DIAGNOSTIC_MODE', $result['error'] ?? null);

        // Assert cart is byte-for-byte untouched
        $refreshedCart = $cart->fresh();
        $this->assertEquals($initialCartCount, $refreshedCart->items()->count());
        $this->assertEquals($initialCartTotal, $refreshedCart->total_amount);

        // Assert zero RestaurantOrders created
        $this->assertEquals(0, RestaurantOrder::where('conversation_id', $this->conversation->id)->count());
    }

    public function test_case_m1a_diagnostic_reset_and_proposal_leave_persisted_state_untouched(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Diagnostic Burger',
            'price' => 500,
            'is_available' => true,
        ]);
        $beforeMetadata = [
            'ai_session_started_at' => now()->subHour()->toIso8601String(),
            'pending_clarification' => ['type' => 'item_proposal', 'menu_item_id' => (string) $item->id],
        ];
        $this->conversation->update(['metadata' => $beforeMetadata]);

        $diagnosticReset = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'reset',
            'status' => 'received',
            'metadata' => ['is_diagnostic' => true, 'diagnostic_read_only' => true],
        ]);
        $result = app(\App\Domain\AI\Services\NativeChatbotEngine::class)
            ->respond($this->conversation, $diagnosticReset, ['diagnostic_read_only' => true]);

        $this->assertTrue($result['diagnostic_read_only'] ?? false);
        $this->assertSame($beforeMetadata, $this->conversation->fresh()->metadata);

        $proposal = app(\App\Domain\AI\Tools\ProposeItemTool::class)->execute([
            'item_id' => (string) $item->id,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'diagnostic_read_only' => true,
        ]);
        $this->assertFalse($proposal['success']);
        $this->assertSame('MUTATION_DISABLED_IN_DIAGNOSTIC_MODE', $proposal['error']);
        $this->assertSame($beforeMetadata, $this->conversation->fresh()->metadata);
    }

    /**
     * TEST CASE M2: Isolated diagnostic mode leaves fresh conversation greeted_at null.
     */
    public function test_case_m2_isolated_diagnostic_mode_leaves_fresh_conversation_greeted_at_null(): void
    {
        $this->conversation->update([
            'metadata' => [],
        ]);
        $this->assertNull($this->conversation->fresh()->metadata['greeted_at'] ?? null);

        $mockRuntime = $this->createMock(\App\Domain\AI\Runtime\AgentRuntime::class);
        $mockRuntime->method('run')->willReturn([
            'reply' => 'Assalam-o-Alaikum! Welcome to our store.',
            'intent' => 'greeting',
            'confidence' => 0.99,
            'used_tools' => [],
            'tool_traces' => [],
            'http_status' => 200,
        ]);

        $this->app->instance(\App\Domain\AI\Runtime\AgentRuntime::class, $mockRuntime);
        $engine = app(\App\Domain\AI\Services\NativeChatbotEngine::class);

        $diagnosticMsg = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'hello',
            'status' => 'received',
            'metadata' => ['is_diagnostic' => true, 'diagnostic_read_only' => true],
        ]);

        $res = $engine->respond($this->conversation, $diagnosticMsg, ['diagnostic_read_only' => true]);
        $this->assertTrue($res['success']);

        // Assert greeted_at remains null
        $this->assertNull($this->conversation->fresh()->metadata['greeted_at'] ?? null);
    }

    /**
     * TEST CASE M3: Isolated diagnostic mode leaves pending clarification unchanged.
     */
    public function test_case_m3_isolated_diagnostic_mode_leaves_pending_clarification_untouched(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Pending Item',
            'price' => 500,
            'is_available' => true,
        ]);
        \App\Models\MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Regular',
            'price_override' => 500,
        ]);

        $initialPending = [
            'type' => 'variant_selection',
            'menu_item_id' => (string) $item->id,
            'quantity' => 3,
            'created_at' => now()->toIso8601String(),
        ];
        $this->conversation->update([
            'metadata' => ['pending_clarification' => $initialPending],
        ]);

        $mockRuntime = $this->createMock(\App\Domain\AI\Runtime\AgentRuntime::class);
        $mockRuntime->method('run')->willReturn([
            'reply' => 'Diagnostic test output.',
            'intent' => 'inquiry',
            'confidence' => 0.95,
            'used_tools' => [],
            'tool_traces' => [],
            'http_status' => 200,
        ]);

        $this->app->instance(\App\Domain\AI\Runtime\AgentRuntime::class, $mockRuntime);
        $engine = app(\App\Domain\AI\Services\NativeChatbotEngine::class);

        $diagnosticMsg = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'kya haal hai',
            'status' => 'received',
            'metadata' => ['is_diagnostic' => true, 'diagnostic_read_only' => true],
        ]);

        $res = $engine->respond($this->conversation, $diagnosticMsg, ['diagnostic_read_only' => true]);
        $this->assertTrue($res['success']);

        // Assert pending clarification is unchanged
        $this->assertEquals($initialPending, $this->conversation->fresh()->metadata['pending_clarification'] ?? null);
    }

    /**
     * TEST CASE N1: Customer "burger add krdo", Gemini quantity 5 -> DB quantity = 1.
     */
    public function test_case_n1_customer_burger_add_krdo_with_gemini_quantity_5_sets_db_quantity_1(): void
    {
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Crispy Burger',
            'price' => 400,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer explicitly said "burger add krdo" (no numeric quantity)
        // Gemini hallucinated quantity = 5
        $res = $addToCartTool->execute([
            'item_id' => (string) $burger->id,
            'quantity' => 5,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'burger add krdo',
        ]);

        $this->assertTrue($res['success']);
        $this->assertEquals(1, $res['added_item']['quantity']);

        // Assert DB quantity is exactly 1
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $cartItem = CartItem::where('cart_id', $cart->id)->where('menu_item_id', $burger->id)->first();
        $this->assertNotNull($cartItem);
        $this->assertEquals(1, $cartItem->quantity);
    }

    /**
     * TEST CASE N2: Customer "3 burger krdo", Gemini quantity 1 -> DB quantity = 3.
     */
    public function test_case_n2_customer_3_burger_krdo_with_gemini_quantity_1_sets_db_quantity_3(): void
    {
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Tower Burger',
            'price' => 550,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer requested "3 burger krdo", Gemini under-reported quantity = 1
        $res = $addToCartTool->execute([
            'item_id' => (string) $burger->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '3 burger krdo',
        ]);

        $this->assertTrue($res['success']);
        $this->assertEquals(3, $res['added_item']['quantity']);

        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $cartItem = CartItem::where('cart_id', $cart->id)->where('menu_item_id', $burger->id)->first();
        $this->assertEquals(3, $cartItem->quantity);
    }

    /**
     * TEST CASE N3: Customer "2 dip sauce", Gemini quantity 5 -> authoritative requested addon qty = 2.
     */
    public function test_case_n3_customer_2_dip_sauce_with_gemini_quantity_5_sets_requested_qty_2(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Fajita Pizza N3',
            'price' => 900,
            'is_available' => true,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Large',
            'price_override' => 1200,
            'is_available' => true,
        ]);
        $jumbo = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Jumbo',
            'price_override' => 1600,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Dip Sauce',
            'price' => 70,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer: "1 large aur 1 jumbo with 2 dip sauce"
        // Gemini tool call proposes quantity: 5 on add-on
        $res = $addToCartTool->execute([
            'item_id' => (string) $pizza->id,
            'quantity' => 2,
            'add_ons' => [
                ['name' => 'Dip Sauce', 'quantity' => 5],
            ],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 large aur 1 jumbo with 2 dip sauce',
        ]);

        $this->assertTrue($res['success']);
        $this->assertTrue($res['addon_clarification_required'] ?? false);

        // Assert pending clarification has grounded requested_quantity = 2 (not 5)
        $pending = $this->conversation->fresh()->metadata['pending_clarification'];
        $this->assertEquals(2, $pending['requested_add_ons'][0]['requested_quantity']);
    }

    /**
     * TEST CASE N4: Customer "dip sauce add krdo", Gemini quantity 5 -> must not mutate quantity 5.
     */
    public function test_case_n4_customer_dip_sauce_add_krdo_with_gemini_quantity_5_sets_quantity_1(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Simple Pizza N4',
            'price' => 800,
            'is_available' => true,
        ]);
        $dip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Dip Sauce',
            'price' => 60,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $pizza->id, 1);
        $cartItem = CartItem::where('cart_id', $cart->id)->first();

        $updateAddonsTool = app(UpdateCartAddonsTool::class);

        // Customer says "dip sauce add krdo", Gemini proposes quantity = 5
        $res = $updateAddonsTool->execute([
            'cart_item_id' => (string) $cartItem->id,
            'add_ons' => [
                ['name' => 'Dip Sauce', 'quantity' => 5],
            ],
            'operation' => 'merge',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'dip sauce add krdo',
        ]);

        $this->assertTrue($res['success']);

        // Assert DB add-on snapshot quantity is 1 (never 5)
        $cartItem = $cartItem->fresh();
        $this->assertCount(1, $cartItem->add_ons_snapshot);
        $this->assertEquals(1, $cartItem->add_ons_snapshot[0]['quantity']);
    }

    /**
     * TEST CASE N5: Customer "isko 3 krdo", UpdateQuantity Gemini quantity 9 -> DB quantity = 3.
     */
    public function test_case_n5_customer_isko_3_krdo_update_quantity_with_gemini_quantity_9_sets_db_quantity_3(): void
    {
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'BBQ Burger',
            'price' => 450,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $burger->id, 1);
        $cartItem = CartItem::where('cart_id', $cart->id)->first();
        $this->assertEquals(1, $cartItem->quantity);

        $updateQtyTool = app(UpdateQuantityTool::class);

        // Customer: "isko 3 krdo", Gemini proposes quantity = 9
        $res = $updateQtyTool->execute([
            'cart_item_id' => (string) $cartItem->id,
            'quantity' => 9,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'isko 3 krdo',
        ]);

        $this->assertTrue($res['success']);
        $this->assertEquals(3, $res['updated_item']['new_quantity']);
        $this->assertEquals(3, $cartItem->fresh()->quantity);
    }

    /**
     * TEST CASE N6: Customer "remove krdo" works with removal intent; ungrounded removal is rejected.
     */
    public function test_case_n6_customer_removal_intent_guarding(): void
    {
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Fish Burger',
            'price' => 480,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cartService->addItem($cart, $burger->id, 1);
        $cartItem = CartItem::where('cart_id', $cart->id)->first();

        $updateQtyTool = app(UpdateQuantityTool::class);

        // Scenario A: Gemini proposes quantity = 0 without customer removal intent
        $resRejected = $updateQtyTool->execute([
            'cart_item_id' => (string) $cartItem->id,
            'quantity' => 0,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'kuch aur chahiye',
        ]);

        $this->assertFalse($resRejected['success'] ?? true);
        $this->assertEquals('QUANTITY_GROUNDING_FAILED', $resRejected['error'] ?? null);
        $this->assertStringContainsString('CUSTOMER_REMOVAL_INTENT_REQUIRED', $resRejected['message'] ?? '');
        $this->assertEquals(1, $cartItem->fresh()->quantity);

        // Scenario B: Customer explicitly says "remove krdo"
        $resApproved = $updateQtyTool->execute([
            'cart_item_id' => (string) $cartItem->id,
            'quantity' => 0,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'remove krdo',
        ]);

        $this->assertTrue($resApproved['success']);
        $this->assertNull(CartItem::find($cartItem->id));
    }

    /**
     * TEST CASE N7: Customer "deal add krdo", Gemini quantity 7 -> DB deal quantity = 1.
     */
    public function test_case_n7_customer_deal_add_krdo_with_gemini_quantity_7_sets_db_deal_quantity_1(): void
    {
        $item1 = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Deal Item',
            'price' => 400,
            'is_available' => true,
        ]);
        $deal = \App\Models\MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Super Deal 1',
            'price' => 699,
            'is_active' => true,
        ]);
        \App\Models\MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $item1->id,
            'quantity' => 1,
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        // Customer: "deal add krdo", Gemini proposes quantity = 7
        $res = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 7,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'deal add krdo',
        ]);

        $this->assertTrue($res['success']);

        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $cartItem = CartItem::where('cart_id', $cart->id)->where('menu_deal_id', $deal->id)->first();
        $this->assertNotNull($cartItem);
        $this->assertEquals(1, $cartItem->quantity);
    }

    /**
     * TEST CASE N8: Strict add-on mutation identity — ambiguous fuzzy matches halt with ADDON_IDENTITY_AMBIGUOUS.
     */
    public function test_case_n8_strict_addon_identity_ambiguous_fuzzy_name_halts_with_zero_mutation(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Fajita Wrap',
            'price' => 500,
            'is_available' => true,
        ]);
        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Garlic Mayo Dip',
            'price' => 50,
            'is_available' => true,
        ]);
        MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Spicy Mayo Dip',
            'price' => 50,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Request ambiguous "Mayo Dip" matching both Garlic Mayo Dip and Spicy Mayo Dip
        $res = $addToCartTool->execute([
            'item_id' => (string) $item->id,
            'quantity' => 1,
            'add_ons' => ['Mayo Dip'],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 wrap with mayo dip',
        ]);

        $this->assertFalse($res['success'] ?? true);
        $this->assertEquals('ADDON_IDENTITY_AMBIGUOUS', $res['error'] ?? null);

        // Assert 0 mutations in cart
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items()->count() === 0);
    }

    /**
     * TEST CASE P1: Ambiguous generic item phrase ("pizza") matching multiple items (Tikka + Fajita)
     * Gemini passes Fajita UUID -> ITEM_SELECTION_REQUIRED -> zero mutation.
     */
    public function test_case_p1_menu_item_identity_ambiguous_pizza_halts_mutation(): void
    {
        $tikka = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 800,
            'is_available' => true,
        ]);
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 850,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer says "2 pizza krdo" without distinguishing flavor
        $res = $addToCartTool->execute([
            'item_id' => (string) $fajita->id,
            'quantity' => 2,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 pizza krdo',
        ]);

        $this->assertFalse($res['success'] ?? true);
        $this->assertEquals('ITEM_SELECTION_REQUIRED', $res['error'] ?? null);

        // Zero cart mutation
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items()->count() === 0);

        // Pending clarification preserves quantity 2
        $pending = $this->conversation->fresh()->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertEquals('item_selection', $pending['type']);
        $this->assertEquals(2, $pending['quantity']);
    }

    /**
     * TEST CASE P2: Unique item phrase ("tikka pizza") uniquely maps and succeeds.
     */
    public function test_case_p2_menu_item_identity_tikka_pizza_uniquely_maps_and_succeeds(): void
    {
        $tikka = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 800,
            'is_available' => true,
        ]);
        $fajita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 850,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer explicitly asks for "2 tikka pizza krdo"
        $res = $addToCartTool->execute([
            'item_id' => (string) $tikka->id,
            'quantity' => 2,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 tikka pizza krdo',
        ]);

        $this->assertTrue($res['success'] ?? false);
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($cart);
        $cartItem = $cart->items()->where('menu_item_id', $tikka->id)->first();
        $this->assertNotNull($cartItem);
        $this->assertEquals(2, $cartItem->quantity);
    }

    /**
     * TEST CASE P3: Shared tokens ("mayo dip") between Garlic Mayo Dip and Spicy Mayo Dip
     * Gemini passes Garlic UUID/name -> must NOT accept -> clarification -> zero mutation.
     */
    public function test_case_p3_addon_unique_choice_mayo_dip_ambiguous_halts_mutation(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Supreme',
            'price' => 600,
            'is_available' => true,
        ]);
        $garlic = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Garlic Mayo Dip',
            'price' => 60,
            'is_available' => true,
        ]);
        $spicy = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Spicy Mayo Dip',
            'price' => 60,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer says "mayo dip add krdo"
        $res = $addToCartTool->execute([
            'item_id' => (string) $item->id,
            'quantity' => 1,
            'add_ons' => ['Garlic Mayo Dip'],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 zinger supreme sath mayo dip add krdo',
        ]);

        $this->assertFalse($res['success'] ?? true);
        $this->assertEquals('ADDON_IDENTITY_AMBIGUOUS', $res['error'] ?? null);

        // Zero mutation
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items()->count() === 0);
    }

    /**
     * TEST CASE P4: Quantity-to-entity binding ("2 spicy mayo dip aur 1 garlic mayo dip")
     * Exact DB quantities 2 and 1 bound to respective entities.
     */
    public function test_case_p4_quantity_to_entity_binding_spicy_and_garlic_mayo_dip(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Party Platter',
            'price' => 1200,
            'is_available' => true,
        ]);
        $garlic = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Garlic Mayo Dip',
            'price' => 50,
            'is_available' => true,
        ]);
        $spicy = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Spicy Mayo Dip',
            'price' => 50,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        $res = $addToCartTool->execute([
            'item_id' => (string) $item->id,
            'quantity' => 1,
            'add_ons' => [
                ['name' => 'Spicy Mayo Dip', 'quantity' => 2],
                ['name' => 'Garlic Mayo Dip', 'quantity' => 1],
            ],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 party platter sath 2 spicy mayo dip aur 1 garlic mayo dip',
        ]);

        $this->assertTrue($res['success'] ?? false);
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($cart);
        $cartItem = $cart->items()->first();
        $this->assertNotNull($cartItem);

        $savedAddons = $cartItem->add_ons_snapshot ?? [];
        $spicySaved = collect($savedAddons)->firstWhere('name', 'Spicy Mayo Dip');
        $garlicSaved = collect($savedAddons)->firstWhere('name', 'Garlic Mayo Dip');

        $this->assertNotNull($spicySaved);
        $this->assertNotNull($garlicSaved);
        $this->assertEquals(2, $spicySaved['quantity']);
        $this->assertEquals(1, $garlicSaved['quantity']);
    }

    /**
     * TEST CASE P5: Deal UUID + "2 Super Deal 1 krdo" -> DB deal quantity 2 (Gemini proposes 9).
     */
    public function test_case_p5_deal_identity_and_quantity_grounded_by_deal_name(): void
    {
        $deal = \App\Models\MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Super Deal 1',
            'price' => 999,
            'is_available' => true,
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        $res = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 9, // Gemini untrusted hallucination
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 Super Deal 1 krdo',
        ]);

        $this->assertTrue($res['success'] ?? false);
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($cart);
        $cartItem = $cart->items()->where('menu_deal_id', $deal->id)->first();
        $this->assertNotNull($cartItem);
        $this->assertEquals(2, $cartItem->quantity, 'Deal quantity must be 2 grounded from customer text, not 9 from Gemini');
    }

    /**
     * TEST CASE P6: Two deals + "2 deal krdo" -> Gemini selects one UUID -> DEAL_SELECTION_REQUIRED, zero mutation, preserves quantity 2.
     */
    public function test_case_p6_two_deals_generic_request_halts_with_deal_selection_required(): void
    {
        $deal1 = \App\Models\MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Family Deal 1',
            'price' => 1500,
            'is_available' => true,
        ]);
        $deal2 = \App\Models\MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Student Deal 2',
            'price' => 800,
            'is_available' => true,
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        $res = $addDealTool->execute([
            'deal_id' => (string) $deal1->id,
            'quantity' => 2,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 deal krdo',
        ]);

        $this->assertFalse($res['success'] ?? true);
        $this->assertEquals('DEAL_SELECTION_REQUIRED', $res['error'] ?? null);

        // Zero mutation
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items()->count() === 0);

        // Preserves quantity 2
        $pending = $this->conversation->fresh()->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertEquals('deal_selection', $pending['type']);
        $this->assertEquals(2, $pending['quantity']);
    }

    /**
     * TEST CASE P7: Deal requires Regular/Large variant choice.
     * Customer never specifies -> Gemini sends Large -> clarification, zero mutation.
     * Follow-up "large" -> adds deal with Large variant.
     */
    public function test_case_p7_deal_option_choice_grounding_rejects_gemini_ungrounded_option(): void
    {
        $bundledItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Deal Cold Drink',
            'price' => 100,
            'is_available' => true,
        ]);
        $regVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $bundledItem->id,
            'name' => 'Regular',
            'price_override' => 0,
        ]);
        $largeVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $bundledItem->id,
            'name' => 'Large',
            'price_override' => 50,
        ]);

        $deal = \App\Models\MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Mega Combo',
            'price' => 1200,
            'is_available' => true,
        ]);
        \App\Models\MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $bundledItem->id,
            'quantity' => 1,
            'special_instructions' => null, // requires customer variant choice!
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        // Turn 1: Customer says "deal krdo", Gemini sends ungrounded Large selection
        $res = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 1,
            'selections' => [
                ['item_id' => (string) $bundledItem->id, 'variant_id' => (string) $largeVariant->id],
            ],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'mega combo deal krdo',
        ]);

        $this->assertFalse($res['success'] ?? true);
        $this->assertEquals('DEAL_OPTION_SELECTION_REQUIRED', $res['error'] ?? null);

        // Zero mutation
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items()->count() === 0);

        // Turn 2: Follow-up "large"
        $res2 = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 1,
            'selections' => [
                ['item_id' => (string) $bundledItem->id, 'variant_id' => (string) $largeVariant->id],
            ],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'large',
        ]);

        $this->assertTrue($res2['success'] ?? false);
        $cartAfter = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($cartAfter);
        $this->assertEquals(1, $cartAfter->items()->count());
    }

    /**
     * TEST CASE P8: Pending qty 3 + follow-up "medium" -> retains quantity 3.
     */
    public function test_case_p8_pending_quantity_retention_when_no_new_quantity(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Barbeque Pizza',
            'price' => 900,
            'is_available' => true,
        ]);
        $med = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Medium',
            'price_override' => 900,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Large',
            'price_override' => 1300,
        ]);

        // Seed pending clarification with quantity 3
        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'variant_selection',
                    'menu_item_id' => (string) $pizza->id,
                    'item_name' => $pizza->name,
                    'quantity' => 3,
                    'created_at' => now()->toIso8601String(),
                ],
            ],
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer responds only with "medium"
        $res = $addToCartTool->execute([
            'item_id' => (string) $pizza->id,
            'variant_id' => (string) $med->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'medium',
        ]);

        $this->assertTrue($res['success'] ?? false);
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($cart);
        $cartItem = $cart->items()->where('menu_item_id', $pizza->id)->first();
        $this->assertNotNull($cartItem);
        $this->assertEquals(3, $cartItem->quantity, 'Must retain pending quantity 3 when customer did not specify a new quantity');
    }

    /**
     * TEST CASE P9: Pending qty 3 + follow-up "medium 2 krdo" -> customer explicit correction overrides pending qty -> quantity 2.
     */
    public function test_case_p9_pending_quantity_override_when_explicit_quantity_given(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Afghani Feast Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $med = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Medium',
            'price_override' => 1000,
        ]);
        $large = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Large',
            'price_override' => 1400,
        ]);

        // Seed pending clarification with quantity 3
        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'variant_selection',
                    'menu_item_id' => (string) $pizza->id,
                    'item_name' => $pizza->name,
                    'quantity' => 3,
                    'created_at' => now()->toIso8601String(),
                ],
            ],
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer responds with explicit correction: "medium 2 krdo"
        $res = $addToCartTool->execute([
            'item_id' => (string) $pizza->id,
            'variant_id' => (string) $med->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'medium 2 krdo',
        ]);

        $this->assertTrue($res['success'] ?? false);
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($cart);
        $cartItem = $cart->items()->where('menu_item_id', $pizza->id)->first();
        $this->assertNotNull($cartItem);
        $this->assertEquals(2, $cartItem->quantity, 'Current explicit customer correction must override stale pending quantity 3');
    }

    /**
     * TEST CASE P10: Isolated diagnostic mode + expired pending clarification.
     * Snapshot construction MUST use pure peekPendingClarification.
     * DB conversation.metadata must be byte-for-byte unchanged.
     */
    public function test_case_p10_isolated_diagnostic_mode_leaves_expired_pending_metadata_unchanged(): void
    {
        $expiredTime = now()->subMinutes(30)->toIso8601String();
        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'variant_selection',
                    'menu_item_id' => 'some-item-id',
                    'quantity' => 2,
                    'created_at' => $expiredTime,
                ],
            ],
        ]);

        $beforeMetadata = $this->conversation->fresh()->metadata;

        // Run snapshot service in diagnostic read-only mode
        $snapshotService = app(\App\Domain\AI\Services\ConversationStateSnapshotService::class);
        $snapshot = $snapshotService->capture($this->business, $this->conversation, ['diagnostic_read_only' => true]);

        // In snapshot, expired pending is not returned as active
        $this->assertNull($snapshot['pending_clarification']);

        // In DB, metadata is byte-for-byte UNCHANGED (never cleared during pure diagnostic read!)
        $afterMetadata = $this->conversation->fresh()->metadata;
        $this->assertSame($beforeMetadata, $afterMetadata);
    }

    /**
     * TEST CASE P11: Isolated diagnostic mode + human mode pending clarification.
     * DB conversation.metadata must remain completely untouched.
     */
    public function test_case_p11_isolated_diagnostic_mode_leaves_human_mode_metadata_unchanged(): void
    {
        $this->conversation->update([
            'handling_mode' => 'human',
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'variant_selection',
                    'menu_item_id' => 'item-id-123',
                    'quantity' => 1,
                    'created_at' => now()->toIso8601String(),
                ],
            ],
        ]);

        $beforeMetadata = $this->conversation->fresh()->metadata;

        $snapshotService = app(\App\Domain\AI\Services\ConversationStateSnapshotService::class);
        $snapshot = $snapshotService->capture($this->business, $this->conversation, ['diagnostic_read_only' => true]);

        $this->assertNull($snapshot['pending_clarification']);

        $afterMetadata = $this->conversation->fresh()->metadata;
        $this->assertSame($beforeMetadata, $afterMetadata);
    }

    /**
     * TEST CASE P12: ChatbotEngine alternate test double accepting interface options.
     * Contract alignment ensures TestAi and diagnostic invocation remain safe.
     */
    public function test_case_p12_chatbot_engine_alternate_test_double_accepts_options_array(): void
    {
        $invokedWithOptions = null;
        $engineDouble = new class($invokedWithOptions) implements \App\Domain\AI\Contracts\ChatbotEngine {
            public function __construct(public mixed &$invokedWithOptions) {}
            public function respond(\App\Models\Conversation $conversation, \App\Models\Message $incomingMessage, array $options = []): array {
                $this->invokedWithOptions = $options;
                return [
                    'success' => true,
                    'reply' => 'Double response',
                    'intent' => 'ordering',
                    'confidence' => 0.95,
                    'used_tools' => [],
                    'status_code' => 200,
                ];
            }
        };

        $incomingMsg = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'test message',
            'status' => 'received',
        ]);

        $res = $engineDouble->respond($this->conversation, $incomingMsg, [
            'diagnostic_read_only' => true,
            'test_param' => 'pass1.4',
        ]);

        $this->assertTrue($res['success']);
        $this->assertIsArray($invokedWithOptions);
        $this->assertTrue($invokedWithOptions['diagnostic_read_only'] ?? false);
        $this->assertEquals('pass1.4', $invokedWithOptions['test_param'] ?? null);
    }

    // =========================================================================
    // RESTAURANT TRANSACTION TRUTH PASS 1.5: Q-SERIES REGRESSION TESTS (Q1-Q15)
    // =========================================================================

    /**
     * TEST CASE Q1: Customer explicit item A, Gemini UUID item B -> resolves A from customer text, never B.
     */
    public function test_case_q1_customer_explicit_item_a_gemini_uuid_item_b_resolves_a_never_b(): void
    {
        $zinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 1200,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer explicitly asks for Zinger Burger, Gemini hallucinated Pizza UUID
        $res = $addToCartTool->execute([
            'item_id' => (string) $pizza->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'zinger burger krdo',
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $this->assertEquals(1, $res['items_count']);
        $this->assertEquals('Zinger Burger', $res['items'][0]['name']);
        $this->assertNotEquals('Chicken Tikka Pizza', $res['items'][0]['name']);
    }

    /**
     * TEST CASE Q2: Customer text matches no item, Gemini valid UUID -> ITEM_GROUNDING_REQUIRED, zero mutation.
     */
    public function test_case_q2_customer_text_matches_no_item_gemini_valid_uuid_rejects(): void
    {
        $zinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer says generic/unrelated text, Gemini passes valid Zinger UUID
        $res = $addToCartTool->execute([
            'item_id' => (string) $zinger->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'kuch acha bhejdo',
        ]);

        $this->assertArrayHasKey('error', $res);
        $this->assertEquals('ITEM_GROUNDING_REQUIRED', $res['error']);

        // Zero cart mutation
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items->isEmpty());
    }

    /**
     * TEST CASE Q3: Two Wrap items, "2 wraps krdo", Gemini quantity 9 -> clarification with pending qty 2.
     */
    public function test_case_q3_two_wrap_items_customer_requests_two_wraps_gemini_quantity_9_yields_pending_qty_2(): void
    {
        $chickenWrap = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Wrap',
            'price' => 450,
            'is_available' => true,
        ]);
        $beefWrap = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Beef Wrap',
            'price' => 550,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer: "2 wraps krdo", Gemini: Beef Wrap, qty 9
        $res = $addToCartTool->execute([
            'item_id' => (string) $beefWrap->id,
            'quantity' => 9,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 wraps krdo',
        ]);

        $this->assertArrayHasKey('error', $res);
        $this->assertEquals('ITEM_SELECTION_REQUIRED', $res['error']);

        // Assert pending clarification saved with customer-grounded quantity 2 (NOT 9!)
        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertEquals('item_selection', $pending['type']);
        $this->assertEquals(2, $pending['quantity']);

        // Zero cart mutation
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items->isEmpty());
    }

    /**
     * TEST CASE Q4: One pizza, "2 pizza krdo", Gemini quantity 9 -> DB qty 2.
     */
    public function test_case_q4_one_pizza_customer_requests_two_pizza_gemini_quantity_9_yields_db_qty_2(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 1200,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        $res = $addToCartTool->execute([
            'item_id' => (string) $pizza->id,
            'quantity' => 9,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 pizza krdo',
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $this->assertEquals(1, $res['items_count']);
        $this->assertEquals(2, $res['items'][0]['quantity']);
    }

    /**
     * TEST CASE Q5: Explicit deal A, Gemini deal B -> resolves A, never B.
     */
    public function test_case_q5_explicit_deal_a_gemini_deal_b_resolves_a_never_b(): void
    {
        $dealA = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Iftar Package',
            'price' => 1500,
            'is_available' => true,
        ]);
        $dealB = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Family Bundle',
            'price' => 3000,
            'is_available' => true,
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        $res = $addDealTool->execute([
            'deal_id' => (string) $dealB->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'iftar package krdo',
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $this->assertEquals(1, $res['items_count']);
        $this->assertStringContainsString('Iftar Package', $res['items'][0]['name']);
        $this->assertStringNotContainsString('Family Bundle', $res['items'][0]['name']);
    }

    /**
     * TEST CASE Q6: One active deal, "2 deal krdo", Gemini quantity 9 -> DB qty 2.
     */
    public function test_case_q6_one_active_deal_customer_requests_two_deal_gemini_quantity_9_yields_db_qty_2(): void
    {
        $deal = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Mega Combo',
            'price' => 1800,
            'is_available' => true,
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        $res = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 9,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 deal krdo',
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $this->assertEquals(1, $res['items_count']);
        $this->assertEquals(2, $res['items'][0]['quantity']);
    }

    /**
     * TEST CASE Q7: Two deals, generic request, Gemini quantity 9 -> clarification with customer-grounded quantity only.
     */
    public function test_case_q7_two_deals_generic_request_gemini_quantity_9_yields_clarification_with_grounded_qty_2(): void
    {
        $deal1 = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Mega Combo',
            'price' => 1800,
            'is_available' => true,
        ]);
        $deal2 = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Super Saver Deal',
            'price' => 1200,
            'is_available' => true,
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        $res = $addDealTool->execute([
            'deal_id' => (string) $deal1->id,
            'quantity' => 9,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 deal krdo',
        ]);

        $this->assertArrayHasKey('error', $res);
        $this->assertEquals('DEAL_SELECTION_REQUIRED', $res['error']);

        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertEquals('deal_selection', $pending['type']);
        $this->assertEquals(2, $pending['deal_quantity']);

        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items->isEmpty());
    }

    /**
     * TEST CASE Q8: Configured item alias resolves correctly.
     */
    public function test_case_q8_configured_item_alias_resolves_correctly(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 1200,
            'is_available' => true,
            'aliases' => ['tikka', 'tikka pizza'],
        ]);

        $addToCartTool = app(AddToCartTool::class);

        $res = $addToCartTool->execute([
            'item_id' => 'random-id',
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '2 tikka krdo',
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $this->assertEquals(1, $res['items_count']);
        $this->assertEquals('Chicken Tikka Pizza', $res['items'][0]['name']);
        $this->assertEquals(2, $res['items'][0]['quantity']);
    }

    /**
     * TEST CASE Q9: Configured deal alias resolves correctly.
     */
    public function test_case_q9_configured_deal_alias_resolves_correctly(): void
    {
        $deal = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Family Feast Deal',
            'price' => 2500,
            'is_available' => true,
            'ai_aliases' => ['bada combo', 'family package'],
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        $res = $addDealTool->execute([
            'deal_id' => 'random-deal-id',
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 bada combo krdo',
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $this->assertEquals(1, $res['items_count']);
        $this->assertStringContainsString('Family Feast Deal', $res['items'][0]['name']);
        $this->assertEquals(1, $res['items'][0]['quantity']);
    }

    /**
     * TEST CASE Q10: Two configurable bundled deal items across 3 turns persist independently.
     */
    public function test_case_q10_two_configurable_bundled_deal_items_across_three_turns(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Deal Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $pSmall = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Small',
            'price_override' => 1000,
            'is_available' => true,
        ]);
        $pLarge = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Large',
            'price_override' => 1400,
            'is_available' => true,
        ]);

        $drink = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Deal Drink',
            'price' => 200,
            'is_available' => true,
        ]);
        $dRegular = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $drink->id,
            'name' => 'Regular',
            'price_override' => 200,
            'is_available' => true,
        ]);
        $dLarge = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $drink->id,
            'name' => 'Large',
            'price_override' => 300,
            'is_available' => true,
        ]);

        $deal = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Combo Plus',
            'price' => 1500,
            'is_available' => true,
        ]);

        \App\Models\MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $pizza->id,
            'quantity' => 1,
        ]);
        \App\Models\MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $drink->id,
            'quantity' => 1,
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        // Turn 1: Customer: "deal krdo"
        $t1Res = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'deal krdo',
        ]);

        $this->assertArrayHasKey('error', $t1Res);
        $this->assertEquals('DEAL_OPTION_SELECTION_REQUIRED', $t1Res['error']);
        $this->assertEquals((string) $pizza->id, $t1Res['target_item_id']);

        // Turn 2: Customer: "large" (Pizza size)
        $t2Res = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'large',
        ]);

        $this->assertArrayHasKey('error', $t2Res);
        $this->assertEquals('DEAL_OPTION_SELECTION_REQUIRED', $t2Res['error']);
        $this->assertEquals((string) $drink->id, $t2Res['target_item_id']);

        // Verify resolved_selections has Pizza => Large
        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertEquals((string) $pLarge->id, $pending['resolved_selections'][(string) $pizza->id]);

        // Turn 3: Customer: "regular" (Drink size)
        $t3Res = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'regular',
        ]);

        $this->assertArrayNotHasKey('error', $t3Res);
        $this->assertEquals(1, $t3Res['items_count']);
        $this->assertStringContainsString('Combo Plus', $t3Res['items'][0]['name']);

        // Final cart item snapshot must contain both selections
        $cart = Cart::where('conversation_id', $this->conversation->id)->with('items')->first();
        $this->assertNotNull($cart);
        $cartItem = $cart->items->first();
        $selections = $cartItem->deal_snapshot['selections'] ?? [];
        $pizzaSel = collect($selections)->firstWhere('menu_item_id', (string) $pizza->id);
        $drinkSel = collect($selections)->firstWhere('menu_item_id', (string) $drink->id);
        $this->assertEquals((string) $pLarge->id, $pizzaSel['selected_variant_id']);
        $this->assertEquals((string) $dRegular->id, $drinkSel['selected_variant_id']);
    }

    /**
     * TEST CASE Q11: Same "Large" label exists for both bundled items -> one "large" resolves only pending item.
     */
    public function test_case_q11_same_large_label_resolves_only_pending_item(): void
    {
        $pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Deal Pizza',
            'price' => 1000,
            'is_available' => true,
        ]);
        $pSmall = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Small',
            'price_override' => 1000,
            'is_available' => true,
        ]);
        $pLarge = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pizza->id,
            'name' => 'Large',
            'price_override' => 1400,
            'is_available' => true,
        ]);

        $drink = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Deal Drink',
            'price' => 200,
            'is_available' => true,
        ]);
        $dRegular = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $drink->id,
            'name' => 'Regular',
            'price_override' => 200,
            'is_available' => true,
        ]);
        $dLarge = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $drink->id,
            'name' => 'Large',
            'price_override' => 300,
            'is_available' => true,
        ]);

        $deal = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Combo Plus',
            'price' => 1500,
            'is_available' => true,
        ]);

        \App\Models\MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $pizza->id,
            'quantity' => 1,
        ]);
        \App\Models\MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $drink->id,
            'quantity' => 1,
        ]);

        $addDealTool = app(AddDealToCartTool::class);

        // Turn 1
        $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'deal krdo',
        ]);

        // Turn 2: Customer says "large"
        $t2Res = $addDealTool->execute([
            'deal_id' => (string) $deal->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'large',
        ]);

        // Must NOT complete the deal; must still ask for Drink option
        $this->assertArrayHasKey('error', $t2Res);
        $this->assertEquals('DEAL_OPTION_SELECTION_REQUIRED', $t2Res['error']);
        $this->assertEquals((string) $drink->id, $t2Res['target_item_id']);

        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertArrayNotHasKey((string) $drink->id, $pending['resolved_selections'] ?? []);
    }

    /**
     * TEST CASE Q12: Customer asks Garlic, Gemini passes Spicy -> Garlic attached OR zero-mutation mismatch, never parent-only silent success.
     */
    public function test_case_q12_customer_asks_garlic_gemini_passes_spicy_attaches_garlic_never_drops(): void
    {
        $zinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);
        $garlicDip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $zinger->id,
            'name' => 'Garlic Mayo Dip',
            'price' => 70,
            'is_available' => true,
        ]);
        $spicyDip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $zinger->id,
            'name' => 'Spicy Mayo Dip',
            'price' => 70,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer requested "garlic mayo dip", but Gemini passed Spicy Mayo Dip ID
        $res = $addToCartTool->execute([
            'item_id' => (string) $zinger->id,
            'quantity' => 1,
            'add_on_ids' => [(string) $spicyDip->id],
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 zinger with garlic mayo dip',
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $cart = Cart::where('conversation_id', $this->conversation->id)->with('items')->first();
        $cartItem = $cart->items->first();
        $addons = $cartItem->add_ons_snapshot ?? [];

        $this->assertNotEmpty($addons, 'Add-on must NOT be silently dropped');
        $this->assertEquals((string) $garlicDip->id, $addons[0]['id']);
        $this->assertEquals('Garlic Mayo Dip', $addons[0]['name']);
    }

    /**
     * TEST CASE Q13: Missing incoming_text without explicit trusted programmatic context -> mutation rejected.
     */
    public function test_case_q13_missing_incoming_text_without_trusted_programmatic_context_rejected(): void
    {
        $zinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // incoming_text is null, trusted_programmatic_context is not set / false
        $res = $addToCartTool->execute([
            'item_id' => (string) $zinger->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
        ]);

        $this->assertArrayHasKey('error', $res);
        $this->assertEquals('CUSTOMER_GROUNDING_CONTEXT_REQUIRED', $res['error']);

        // Zero cart mutation
        $cart = Cart::where('conversation_id', $this->conversation->id)->first();
        $this->assertTrue(!$cart || $cart->items->isEmpty());
    }

    /**
     * TEST CASE Q14: Explicit trusted server-side programmatic context -> legitimate internal path still works.
     */
    public function test_case_q14_explicit_trusted_server_side_programmatic_context_succeeds(): void
    {
        $zinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // incoming_text is null, but trusted_programmatic_context is true
        $res = $addToCartTool->execute([
            'item_id' => (string) $zinger->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'trusted_programmatic_context' => true,
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $this->assertEquals(1, $res['items_count']);
        $this->assertEquals('Zinger Burger', $res['items'][0]['name']);
    }

    /**
     * TEST CASE Q15: Deleted/unavailable/cross-tenant pending diagnostic -> no DB mutation.
     */
    public function test_case_q15_deleted_unavailable_cross_tenant_pending_diagnostic_preserves_zero_mutation(): void
    {
        // 1. Foreign tenant item
        $otherBusiness = Business::create([
            'name' => 'Other Restaurant',
            'slug' => 'other-restaurant',
            'type' => 'restaurant',
            'currency' => 'PKR',
        ]);
        $otherCategory = MenuCategory::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other Category',
        ]);
        $foreignItem = MenuItem::create([
            'business_id' => $otherBusiness->id,
            'category_id' => $otherCategory->id,
            'name' => 'Foreign Pizza',
            'price' => 1500,
            'is_available' => true,
        ]);

        $initialMetadata = [
            'pending_clarification' => [
                'type' => 'variant_selection',
                'menu_item_id' => (string) $foreignItem->id,
                'quantity' => 1,
                'created_at' => now()->toIso8601String(),
            ],
        ];

        $this->conversation->update(['metadata' => $initialMetadata]);
        $beforeMetadata = $this->conversation->fresh()->metadata;

        // Diagnostic snapshot service
        $snapshotService = app(\App\Domain\AI\Services\ConversationStateSnapshotService::class);
        $snapshot = $snapshotService->capture($this->business, $this->conversation, ['diagnostic_read_only' => true]);

        // Cross-tenant pending treated as invalid, never returned in diagnostic snapshot
        $this->assertNull($snapshot['pending_clarification']);

        // DB conversation metadata must remain byte-for-byte unchanged
        $afterMetadata = $this->conversation->fresh()->metadata;
        $this->assertSame($beforeMetadata, $afterMetadata);

        // 2. Full NativeChatbotEngine diagnostic invocation with mocked runtime
        $mockRuntime = $this->createMock(\App\Domain\AI\Runtime\AgentRuntime::class);
        $mockRuntime->method('run')->willReturn([
            'reply' => 'Diagnostic engine output.',
            'intent' => 'inquiry',
            'confidence' => 0.95,
            'used_tools' => [],
            'tool_traces' => [],
            'http_status' => 200,
        ]);
        $this->app->instance(\App\Domain\AI\Runtime\AgentRuntime::class, $mockRuntime);

        $incomingMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'check status',
            'status' => 'received',
            'metadata' => ['diagnostic_read_only' => true],
        ]);

        $engine = app(\App\Domain\AI\Services\NativeChatbotEngine::class);
        $engineRes = $engine->respond($this->conversation, $incomingMsg, ['diagnostic_read_only' => true]);

        $this->assertTrue($engineRes['success']);

        // Metadata still byte-for-byte unchanged after engine diagnostic run
        $finalMetadata = $this->conversation->fresh()->metadata;
        $this->assertSame($beforeMetadata, $finalMetadata);
    }

    /**
     * TEST CASE Q16: Customer explicitly requests TWO configured add-ons, but Gemini passes only ONE.
     * Backend must not silently lose the second explicit customer request if it can deterministically resolve both from raw text.
     */
    public function test_case_q16_customer_requests_two_addons_gemini_passes_one_resolves_both(): void
    {
        $zinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);
        $garlicDip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $zinger->id,
            'name' => 'Garlic Mayo Dip',
            'price' => 70,
            'is_available' => true,
        ]);
        $spicyDip = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $zinger->id,
            'name' => 'Spicy Mayo Dip',
            'price' => 80,
            'is_available' => true,
        ]);

        $addToCartTool = app(AddToCartTool::class);

        // Customer explicitly requests both Garlic Mayo Dip and Spicy Mayo Dip in text,
        // but Gemini model tool call only provided Garlic Mayo Dip.
        $res = $addToCartTool->execute([
            'item_id' => (string) $zinger->id,
            'quantity' => 1,
            'add_on_ids' => [(string) $garlicDip->id], // Gemini passed only ONE
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => '1 zinger burger sath garlic mayo dip aur spicy mayo dip',
        ]);

        $this->assertArrayNotHasKey('error', $res);
        $cart = Cart::where('conversation_id', $this->conversation->id)->with('items')->first();
        $this->assertNotNull($cart);
        $cartItem = $cart->items->first();
        $addons = $cartItem->add_ons_snapshot ?? [];

        $this->assertCount(2, $addons, 'Backend must retain BOTH customer-requested add-ons, not drop the second');
        $addonNames = array_column($addons, 'name');
        $this->assertContains('Garlic Mayo Dip', $addonNames);
        $this->assertContains('Spicy Mayo Dip', $addonNames);
    }
}
