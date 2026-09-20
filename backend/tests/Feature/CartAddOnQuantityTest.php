<?php

namespace Tests\Feature;

use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\UpdateCartAddonsTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CartAddOnQuantityTest extends TestCase
{
    use RefreshDatabase;

    private Business $restaurant;
    private Customer $customer;
    private Conversation $conversation;
    private MenuItem $malaiBoti;
    private MenuItemAddOn $naanAddon;
    private MenuItemAddOn $dipSauceAddon;
    private RestaurantCartService $cartService;
    private UpdateCartAddonsTool $updateAddonsTool;
    private AddToCartTool $addToCartTool;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cartService = app(RestaurantCartService::class);
        $this->updateAddonsTool = app(UpdateCartAddonsTool::class);
        $this->addToCartTool = app(AddToCartTool::class);

        $this->restaurant = Business::create([
            'name' => 'BBQ House',
            'slug' => 'bbq-house',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 100.00,
            ],
            'ai_enabled' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->restaurant->id,
            'name' => 'Test Customer',
            'phone' => '+923111234567',
            'address' => 'Street 1, Main Road',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->restaurant->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->restaurant->id,
            'name' => 'BBQ',
        ]);

        $this->malaiBoti = MenuItem::create([
            'business_id' => $this->restaurant->id,
            'category_id' => $category->id,
            'name' => 'Chicken Malai Boti',
            'price' => 720.00,
            'is_available' => true,
        ]);

        $this->naanAddon = MenuItemAddOn::create([
            'business_id' => $this->restaurant->id,
            'item_id' => $this->malaiBoti->id,
            'name' => 'Naan',
            'price' => 30.00,
            'is_available' => true,
        ]);

        $this->dipSauceAddon = MenuItemAddOn::create([
            'business_id' => $this->restaurant->id,
            'item_id' => $this->malaiBoti->id,
            'name' => 'Dip Sauce',
            'price' => 50.00,
            'is_available' => true,
        ]);
    }

    /**
     * TARGETED TEST:
     * Start with cart: 1x Chicken Malai Boti @ 720
     * Apply: 4x Naan @ 30, 2x Dip Sauce @ 50
     * Assert:
     * - still only 1 Chicken Malai Boti cart line
     * - parent quantity remains 1
     * - Naan quantity = 4
     * - Dip Sauce quantity = 2
     * - addon total = 220
     * - subtotal = 940
     */
    public function test_support_add_on_quantities_on_existing_cart_item(): void
    {
        $context = [
            'business_id' => (string) $this->restaurant->id,
            'conversation_id' => (string) $this->conversation->id,
            'trusted_programmatic_context' => true,
        ];

        // 1. Initial cart: 1x Chicken Malai Boti @ 720
        $initRes = $this->addToCartTool->execute([
            'item_id' => (string) $this->malaiBoti->id,
            'quantity' => 1,
        ], $context);

        $this->assertTrue($initRes['success'] ?? false);
        $this->assertEquals(720.00, $initRes['subtotal']);
        $this->assertCount(1, $initRes['items']);

        // 2. Customer follow-up: "han sth me 4 naan or 2 dip sauce bhi krdo"
        // Update add-ons with quantities
        $updateRes = $this->updateAddonsTool->execute([
            'add_ons' => [
                ['name' => 'Naan', 'quantity' => 4],
                ['name' => 'Dip Sauce', 'quantity' => 2],
            ],
        ], $context);

        $this->assertTrue($updateRes['success'] ?? false);

        // Assert 1: Still only 1 cart line (no parent item duplication)
        $this->assertCount(1, $updateRes['items']);
        $this->assertEquals(1, CartItem::where('cart_id', $updateRes['cart_id'])->count());

        $cartItem = CartItem::where('cart_id', $updateRes['cart_id'])->first();

        // Assert 2: Parent quantity remains 1
        $this->assertEquals(1, $cartItem->quantity);
        $this->assertEquals('Chicken Malai Boti', $cartItem->item_name_snapshot);
        $this->assertEquals(720.00, $cartItem->unit_price);

        // Assert 3: Naan quantity = 4, Dip Sauce quantity = 2
        $snapshot = $cartItem->add_ons_snapshot;
        $this->assertCount(2, $snapshot);

        $naanEntry = collect($snapshot)->firstWhere('name', 'Naan');
        $this->assertNotNull($naanEntry);
        $this->assertEquals(4, $naanEntry['quantity']);
        $this->assertEquals(30.00, $naanEntry['price']);

        $dipEntry = collect($snapshot)->firstWhere('name', 'Dip Sauce');
        $this->assertNotNull($dipEntry);
        $this->assertEquals(2, $dipEntry['quantity']);
        $this->assertEquals(50.00, $dipEntry['price']);

        // Assert 4: Addon total = 4*30 + 2*50 = 220
        $addonTotal = ($naanEntry['price'] * $naanEntry['quantity']) + ($dipEntry['price'] * $dipEntry['quantity']);
        $this->assertEquals(220.00, $addonTotal);

        // Assert 5: Food Subtotal = 940, line total = 940
        $this->assertEquals(940.00, $cartItem->line_total);
        $this->assertEquals(940.00, $updateRes['subtotal']);
        $this->assertEquals(940.00, $updateRes['items'][0]['line_total']);
    }

    /**
     * Verify legacy add_on_ids continues working as expected.
     */
    public function test_legacy_add_on_ids_preserved_and_works(): void
    {
        $context = [
            'business_id' => (string) $this->restaurant->id,
            'conversation_id' => (string) $this->conversation->id,
            'trusted_programmatic_context' => true,
        ];

        // 1x Chicken Malai Boti + 1x Naan (legacy add_on_ids) = 720 + 30 = 750
        $res = $this->addToCartTool->execute([
            'item_id' => (string) $this->malaiBoti->id,
            'quantity' => 1,
            'add_on_ids' => [$this->naanAddon->id],
        ], $context);

        $this->assertTrue($res['success'] ?? false);
        $this->assertEquals(750.00, $res['subtotal']);
        $this->assertCount(1, $res['items']);

        $cartItem = CartItem::where('cart_id', $res['cart_id'])->first();
        $this->assertEquals(750.00, $cartItem->line_total);
        $this->assertEquals(1, $cartItem->add_ons_snapshot[0]['quantity']);
    }
}
