<?php

namespace Tests\Feature;

use App\Domain\AI\Services\AiToolTokenService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RestaurantTransactionalAiToolsTest extends TestCase
{
    use RefreshDatabase;

    private Business $restaurantA;
    private Business $restaurantB;
    private Customer $customerA1;
    private Customer $customerA2;
    private Conversation $convA1;
    private Conversation $convA2;
    private MenuItem $zinger;
    private MenuItemVariant $zingerBreast;
    private MenuItemAddOn $extraCheese;
    private MenuItem $unavailablePizza;
    private AiToolTokenService $tokenService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tokenService = app(AiToolTokenService::class);

        // 1. Restaurant A
        $this->restaurantA = Business::create([
            'name' => 'Burger House A',
            'slug' => 'burger-house-a',
            'type' => 'restaurant',
            'phone' => '+923001112233',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 120.00,
            ],
            'ai_enabled' => true,
        ]);

        // 2. Restaurant B
        $this->restaurantB = Business::create([
            'name' => 'Pizza Palace B',
            'slug' => 'pizza-palace-b',
            'type' => 'restaurant',
            'phone' => '+923009998877',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150.00,
            ],
            'ai_enabled' => true,
        ]);

        // 3. Customers & Conversations for Restaurant A
        $this->customerA1 = Customer::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Customer 1',
            'phone' => '+923111111111',
            'address' => 'House 12, Street 4, Qasimabad',
        ]);
        $this->convA1 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        $this->customerA2 = Customer::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Customer 2',
            'phone' => '+923222222222',
            'address' => 'Flat 5, Block B, Latifabad',
        ]);
        $this->convA2 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA2->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        // 4. Menu Items for Restaurant A
        $categoryA = MenuCategory::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Fast Food',
        ]);

        $this->zinger = MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $categoryA->id,
            'name' => 'Zinger Burger',
            'price' => 650.00,
            'is_available' => true,
        ]);

        $this->zingerBreast = MenuItemVariant::create([
            'business_id' => $this->restaurantA->id,
            'item_id' => $this->zinger->id,
            'name' => 'Breast Piece',
            'price_override' => 700.00,
        ]);

        $this->extraCheese = MenuItemAddOn::create([
            'business_id' => $this->restaurantA->id,
            'item_id' => $this->zinger->id,
            'name' => 'Extra Melted Cheese',
            'price' => 60.00,
            'is_available' => true,
        ]);

        $this->unavailablePizza = MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $categoryA->id,
            'name' => 'Special Pizza',
            'price' => 1200.00,
            'is_available' => false,
        ]);
    }

    public function test_get_cart_returns_authoritative_empty_cart(): void
    {
        $token = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/internal/v1/ai/tools/cart');

        $response->assertStatus(200)
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('currency', 'PKR')
            ->assertJsonPath('items_count', 0)
            ->assertJsonPath('subtotal', 0)
            ->assertJsonPath('delivery_fee', 120)
            ->assertJsonPath('total', 120);
    }

    public function test_add_to_cart_calculates_canonical_totals_with_variants_and_addons(): void
    {
        $token = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        // Add 2 Zinger Burgers with Breast variant (700) + Extra Cheese (60) = 760 each * 2 = 1520 + 120 delivery = 1640
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/cart/items', [
                'item_id' => $this->zinger->id,
                'quantity' => 2,
                'variant_id' => $this->zingerBreast->id,
                'add_on_ids' => [$this->extraCheese->id],
                'notes' => 'Make it spicy',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('items_count', 1)
            ->assertJsonPath('items.0.name', 'Zinger Burger')
            ->assertJsonPath('items.0.variant', 'Breast Piece')
            ->assertJsonPath('items.0.quantity', 2)
            ->assertJsonPath('items.0.unit_price', 700)
            ->assertJsonPath('items.0.line_total', 1520)
            ->assertJsonPath('subtotal', 1520)
            ->assertJsonPath('delivery_fee', 120)
            ->assertJsonPath('total', 1640);

        // Verify DB snapshot
        $this->assertDatabaseHas('cart_items', [
            'item_name_snapshot' => 'Zinger Burger',
            'variant_name_snapshot' => 'Breast Piece',
            'quantity' => 2,
            'line_total' => 1520.00,
            'special_instructions' => 'Make it spicy',
        ]);
    }

    public function test_add_to_cart_rejects_unavailable_item(): void
    {
        $token = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/cart/items', [
                'item_id' => $this->unavailablePizza->id,
                'quantity' => 1,
            ]);

        $response->assertStatus(422)
            ->assertJsonFragment(['error' => "Menu item 'Special Pizza' is currently unavailable."]);
    }

    public function test_add_to_cart_rejects_foreign_tenant_item(): void
    {
        // Item in Restaurant B
        $catB = MenuCategory::create(['business_id' => $this->restaurantB->id, 'name' => 'Cat B']);
        $foreignItem = MenuItem::create([
            'business_id' => $this->restaurantB->id,
            'category_id' => $catB->id,
            'name' => 'Foreign Wrap',
            'price' => 300.00,
            'is_available' => true,
        ]);

        // Attempt to add Restaurant B item using Restaurant A token
        $tokenA = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        $response = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->postJson('/api/internal/v1/ai/tools/cart/items', [
                'item_id' => $foreignItem->id,
                'quantity' => 1,
            ]);

        $response->assertStatus(422)
            ->assertJsonFragment(['error' => 'Menu item not found in this restaurant.']);
    }

    public function test_update_quantity_and_remove_from_cart(): void
    {
        $token = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        // 1. Add item (plain Zinger: 650)
        $addRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/cart/items', [
                'item_id' => $this->zinger->id,
                'quantity' => 1,
            ]);

        $addRes->assertStatus(200);
        $cartItemId = $addRes->json('items.0.cart_item_id');

        // 2. Update quantity to 3 (650 * 3 = 1950 + 120 = 2070)
        $updateRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/internal/v1/ai/tools/cart/items/{$cartItemId}", [
                'quantity' => 3,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('items.0.quantity', 3)
            ->assertJsonPath('items.0.line_total', 1950)
            ->assertJsonPath('subtotal', 1950)
            ->assertJsonPath('total', 2070);

        // 3. Remove item from cart
        $deleteRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/internal/v1/ai/tools/cart/items/{$cartItemId}");

        $deleteRes->assertStatus(200)
            ->assertJsonPath('items_count', 0)
            ->assertJsonPath('subtotal', 0)
            ->assertJsonPath('total', 120);
    }

    public function test_create_order_from_cart_creates_order_and_converts_cart(): void
    {
        $token = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        // Add 1 Zinger
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/cart/items', [
                'item_id' => $this->zinger->id,
                'quantity' => 1,
            ]);

        // Place order
        $orderRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/orders', [
                'delivery_address' => 'Street 5, Phase 2, Qasimabad',
                'area' => 'Qasimabad',
                'notes' => 'Call before arriving',
            ]);

        $orderRes->assertStatus(201)
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('fulfillment_type', 'delivery')
            ->assertJsonPath('items_count', 1)
            ->assertJsonPath('subtotal', 650)
            ->assertJsonPath('delivery_fee', 120)
            ->assertJsonPath('total', 770)
            ->assertJsonPath('is_replay', false);

        $orderNumber = $orderRes->json('order_number');
        $this->assertStringStartsWith('OP-', $orderNumber);

        // Verify Cart converted
        $cart = Cart::where('conversation_id', $this->convA1->id)->first();
        $this->assertEquals('converted', $cart->status);

        // Verify Customer order stats incremented
        $customer = $this->customerA1->fresh();
        $this->assertEquals(1, $customer->total_orders);
        $this->assertEquals(770.00, (float) $customer->total_spend);
    }

    public function test_create_order_idempotency_prevents_duplicate_orders(): void
    {
        $token = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        // Add item
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/cart/items', [
                'item_id' => $this->zinger->id,
                'quantity' => 1,
            ]);

        $idempotencyKey = 'action_idempotent_12345';

        // First call
        $firstCall = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson('/api/internal/v1/ai/tools/orders', [
                'delivery_address' => 'Street 5, Phase 2, Qasimabad',
            ]);

        $firstCall->assertStatus(201)
            ->assertJsonPath('is_replay', false);

        $firstOrderNumber = $firstCall->json('order_number');

        // Second call with same idempotency key (e.g. n8n retry)
        $secondCall = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson('/api/internal/v1/ai/tools/orders', [
                'delivery_address' => 'Street 5, Phase 2, Qasimabad',
            ]);

        $secondCall->assertStatus(201)
            ->assertJsonPath('is_replay', true)
            ->assertJsonPath('order_number', $firstOrderNumber);

        // Verify only 1 order created in DB
        $this->assertEquals(1, RestaurantOrder::where('business_id', $this->restaurantA->id)->count());
    }

    public function test_cross_customer_and_cross_tenant_cart_isolation(): void
    {
        $token1 = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);
        $token2 = $this->tokenService->generateToken($this->restaurantA->id, $this->convA2->id);

        // Customer 1 adds 2 Zingers
        $this->withHeader('Authorization', "Bearer {$token1}")
            ->postJson('/api/internal/v1/ai/tools/cart/items', [
                'item_id' => $this->zinger->id,
                'quantity' => 2,
            ]);

        // Customer 2 views cart
        $cart2Res = $this->withHeader('Authorization', "Bearer {$token2}")
            ->getJson('/api/internal/v1/ai/tools/cart');

        // Customer 2's cart must be empty (0 items), never seeing Customer 1's items
        $cart2Res->assertStatus(200)
            ->assertJsonPath('items_count', 0)
            ->assertJsonPath('subtotal', 0);
    }

    public function test_transactional_tools_rejected_in_human_mode(): void
    {
        // Switch conversation to human mode
        $this->convA1->update(['handling_mode' => 'human']);

        $token = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/cart/items', [
                'item_id' => $this->zinger->id,
                'quantity' => 1,
            ]);

        $response->assertStatus(403);
    }

    public function test_transactional_tools_rejected_when_business_ai_disabled(): void
    {
        // Disable AI for Business A
        $this->restaurantA->update(['ai_enabled' => false]);

        $token = $this->tokenService->generateToken($this->restaurantA->id, $this->convA1->id);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/orders', [
                'delivery_address' => 'Some address',
            ]);

        $response->assertStatus(403);
    }
}
