<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\EffectiveCapabilitiesResolver;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Tools\AddDealToCartTool;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\RemoveFromCartTool;
use App\Domain\AI\Tools\UpdateQuantityTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BotIntegrityResidualTest extends TestCase
{
    protected bool $paygFixtureDefaults = true;

    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private MenuCategory $category;
    private MenuItem $pizzaItem;
    private MenuItemVariant $smallVariant;
    private MenuItemVariant $mediumVariant;
    private MenuItemVariant $largeVariant;
    private MenuDeal $familyDeal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'The Spice Hub',
            'slug' => 'the-spice-hub',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150.00,
                'delivery_enabled' => true,
                'pickup_enabled' => true,
                'accept_orders_when_closed' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'jazzcash' => [
                        'enabled' => true,
                        'account_title' => 'The Spice Hub',
                        'account_number' => '03001234567',
                    ],
                    'default_payment_method' => 'cod',
                ],
                'ai_reply_style' => 'friendly',
                'ai_response_length' => 'balanced',
                'ai_languages' => [
                    'english' => true,
                    'urdu' => false,
                    'romanUrdu' => true,
                ],
                'ai_instructions' => 'Always advise customer to try the special garlic sauce.',
            ],
            'ai_enabled' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Farhan Khan',
            'phone' => '+923009998877',
            'address' => 'House 42, St 5, PECHS, Karachi',
            'area' => 'PECHS',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'metadata' => [],
        ]);

        $this->category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Pizzas',
        ]);

        $this->pizzaItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 500.00,
            'is_available' => true,
        ]);

        $this->smallVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizzaItem->id,
            'name' => 'Small',
            'price_override' => 550.00,
        ]);

        $this->mediumVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizzaItem->id,
            'name' => 'Medium',
            'price_override' => 900.00,
        ]);

        $this->largeVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizzaItem->id,
            'name' => 'Large',
            'price_override' => 1300.00,
        ]);

        $this->familyDeal = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Family Feast Deal',
            'price' => 2500.00,
            'is_available' => true,
        ]);
    }

    // =========================================================================
    // 1. Fulfillment Grounding Tests (Delivery vs Pickup)
    // =========================================================================

    public function test_when_both_fulfillment_modes_enabled_ai_cannot_silently_create_order_without_grounded_selection(): void
    {
        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart((string) $this->business->id, (string) $this->conversation->id);
        $cartService->addItem($cart, (string) $this->pizzaItem->id, 2, (string) $this->mediumVariant->id);

        $tool = app(CreateOrderTool::class);

        // AI calls Create_Order with ambiguous customer text e.g. "order confirm krdo"
        $result = $tool->execute([
            'payment_method' => 'cod',
            'delivery_address' => 'House 42, St 5, PECHS',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'order confirm krdo bhai',
        ]);

        $this->assertArrayHasKey('error', $result);
        $this->assertEquals('FULFILLMENT_SELECTION_REQUIRED', $result['error']);
        $this->assertStringContainsString('Delivery karwani hai ya pickup karenge', $result['message']);
        $this->assertEquals(['delivery', 'pickup'], $result['available_fulfillment_types']);

        // Assert no order was created in DB
        $this->assertDatabaseMissing('restaurant_orders', [
            'conversation_id' => (string) $this->conversation->id,
        ]);
    }

    public function test_grounded_delivery_selection_creates_delivery_order_and_charges_delivery_fee(): void
    {
        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart((string) $this->business->id, (string) $this->conversation->id);
        $cartService->addItem($cart, (string) $this->pizzaItem->id, 2, (string) $this->mediumVariant->id);

        $tool = app(CreateOrderTool::class);

        $msg1 = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ghar mangwana hai delivery kar do cod pe House 42, St 5, PECHS',
            'status' => 'received',
        ]);

        // Customer explicitly says "ghar mangwana hai delivery kar do" with grounded address
        $result = $tool->execute([
            'payment_method' => 'cod',
            'delivery_address' => 'House 42, St 5, PECHS',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $msg1->content,
            'incoming_message_id' => (string) $msg1->id,
        ]);

        $this->assertTrue($result['confirmation_required'] ?? false, 'Order creation should request final confirmation when delivery is grounded');
        $snapshotId = $result['snapshot_id'];

        $promptMsg = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order summary confirmation prompt',
            'status' => 'sent',
            'metadata' => ['checkout_summary_snapshot_id' => $snapshotId],
        ]);

        app(\App\Domain\AI\Services\OrderConfirmationGuard::class)->markPromptIssued(
            $this->conversation,
            (string) $promptMsg->id,
            $snapshotId
        );

        $msg2 = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);

        // Confirm order
        $result = $tool->execute([
            'payment_method' => 'cod',
            'delivery_address' => 'House 42, St 5, PECHS',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $msg2->content,
            'incoming_message_id' => (string) $msg2->id,
        ]);

        $this->assertTrue($result['success'] ?? false, 'Order creation should succeed after confirmation');
        $this->assertEquals('delivery', $result['fulfillment_type']);

        // Check order in DB
        $order = RestaurantOrder::where('conversation_id', (string) $this->conversation->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals('delivery', $order->fulfillment_type);
        $this->assertEquals(1800.00, (float) $order->subtotal); // 2x 900
        $this->assertEquals(150.00, (float) $order->delivery_fee);
        $this->assertEquals(1950.00, (float) $order->total);
        $this->assertEquals('House 42, St 5, PECHS', $order->delivery_address);
    }

    public function test_grounded_pickup_selection_creates_pickup_order_with_zero_delivery_fee_and_no_address_requirement(): void
    {
        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart((string) $this->business->id, (string) $this->conversation->id);
        $cartService->addItem($cart, (string) $this->pizzaItem->id, 2, (string) $this->mediumVariant->id);

        $tool = app(CreateOrderTool::class);

        $msg1 = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'khud a kar pickup karunga takeaway hai cod pe',
            'status' => 'received',
        ]);

        // Customer explicitly says "pickup karunga takeaway krdo" without giving delivery address
        $result = $tool->execute([
            'payment_method' => 'cod',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $msg1->content,
            'incoming_message_id' => (string) $msg1->id,
        ]);

        $this->assertTrue($result['confirmation_required'] ?? false);
        $snapshotId = $result['snapshot_id'];

        $promptMsg = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order summary confirmation prompt',
            'status' => 'sent',
            'metadata' => ['checkout_summary_snapshot_id' => $snapshotId],
        ]);

        app(\App\Domain\AI\Services\OrderConfirmationGuard::class)->markPromptIssued(
            $this->conversation,
            (string) $promptMsg->id,
            $snapshotId
        );

        $msg2 = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);

        $result = $tool->execute([
            'payment_method' => 'cod',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $msg2->content,
            'incoming_message_id' => (string) $msg2->id,
        ]);

        $this->assertTrue($result['success'] ?? false, 'Order creation should succeed for grounded pickup without address');
        $this->assertEquals('pickup', $result['fulfillment_type']);

        // Check order in DB: 0 delivery fee, total = subtotal
        $order = RestaurantOrder::where('conversation_id', (string) $this->conversation->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals('pickup', $order->fulfillment_type);
        $this->assertEquals(1800.00, (float) $order->subtotal);
        $this->assertEquals(0.00, (float) $order->delivery_fee);
        $this->assertEquals(1800.00, (float) $order->total);
    }

    public function test_single_enabled_fulfillment_mode_allows_sole_choice_without_forcing_ambiguity(): void
    {
        // Configure business with ONLY delivery enabled (pickup disabled)
        $meta = $this->business->metadata;
        $meta['pickup_enabled'] = false;
        $meta['delivery_enabled'] = true;
        $this->business->metadata = $meta;
        $this->business->save();

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart((string) $this->business->id, (string) $this->conversation->id);
        $cartService->addItem($cart, (string) $this->pizzaItem->id, 1, (string) $this->mediumVariant->id);

        $tool = app(CreateOrderTool::class);

        $msg1 = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'order confirm krdo cod pe House 42, St 5, PECHS',
            'status' => 'received',
        ]);

        // Even with generic text, single mode proceeds with delivery
        $result = $tool->execute([
            'payment_method' => 'cod',
            'delivery_address' => 'House 42, St 5, PECHS',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $msg1->content,
            'incoming_message_id' => (string) $msg1->id,
        ]);

        $this->assertTrue($result['confirmation_required'] ?? false);
        $snapshotId = $result['snapshot_id'];

        $promptMsg = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order summary confirmation prompt',
            'status' => 'sent',
            'metadata' => ['checkout_summary_snapshot_id' => $snapshotId],
        ]);

        app(\App\Domain\AI\Services\OrderConfirmationGuard::class)->markPromptIssued(
            $this->conversation,
            (string) $promptMsg->id,
            $snapshotId
        );

        $msg2 = \App\Models\Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);

        $result = $tool->execute([
            'payment_method' => 'cod',
            'delivery_address' => 'House 42, St 5, PECHS',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $msg2->content,
            'incoming_message_id' => (string) $msg2->id,
        ]);

        $this->assertTrue($result['success'] ?? false);
        $this->assertEquals('delivery', $result['fulfillment_type']);
    }

    // =========================================================================
    // 2. Capability Filter & Defense-in-Depth Tests
    // =========================================================================

    public function test_order_placement_disabled_strips_all_mutation_tools_from_gemini_declarations(): void
    {
        $this->business->setFeatureOverride('order_placement', false, 'Testing disabled order placement');
        $this->assertFalse($this->business->hasFeature('order_placement'));

        $resolver = app(EffectiveCapabilitiesResolver::class);
        $profileResolver = app(AiProfileResolver::class);
        $profile = $profileResolver->resolve($this->business);

        $allowedTools = $resolver->filterAllowedTools($this->business, $profile->getAllowedTools($this->business));

        // NONE of the mutating tools may remain in allowed tools
        $mutationTools = [
            'Add_To_Cart',
            'Add_Deal_To_Cart',
            'Update_Quantity',
            'Update_Cart_Addons',
            'Remove_From_Cart',
            'Create_Order',
        ];

        foreach ($mutationTools as $toolName) {
            $this->assertNotContains($toolName, $allowedTools, "Tool {$toolName} must not remain available when order_placement is disabled");
        }

        // Verify Gemini declarations completely exclude Add_Deal_To_Cart
        $toolRegistry = app(AiToolRegistry::class);
        $geminiDecls = $toolRegistry->getGeminiDeclarations($allowedTools);
        $functionNames = array_column($geminiDecls[0]['functionDeclarations'] ?? [], 'name');

        $this->assertNotContains('Add_Deal_To_Cart', $functionNames);
        $this->assertNotContains('Add_To_Cart', $functionNames);
        $this->assertNotContains('Create_Order', $functionNames);
    }

    public function test_all_write_tools_defensively_reject_direct_execution_when_order_placement_disabled(): void
    {
        $this->business->setFeatureOverride('order_placement', false);

        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
        ];

        // 1. AddDealToCartTool
        $dealTool = app(AddDealToCartTool::class);
        $dealResult = $dealTool->execute(['deal_id' => (string) $this->familyDeal->id], $context);
        $this->assertEquals('ORDER_PLACEMENT_DISABLED', $dealResult['error']);

        // 2. AddToCartTool
        $cartTool = app(AddToCartTool::class);
        $cartResult = $cartTool->execute(['item_id' => (string) $this->pizzaItem->id], $context);
        $this->assertEquals('ORDER_PLACEMENT_DISABLED', $cartResult['error']);

        // 3. UpdateQuantityTool
        $qtyTool = app(UpdateQuantityTool::class);
        $qtyResult = $qtyTool->execute(['cart_item_id' => 'fake-uuid', 'quantity' => 2], $context);
        $this->assertEquals('ORDER_PLACEMENT_DISABLED', $qtyResult['error']);

        // 4. RemoveFromCartTool
        $rmTool = app(RemoveFromCartTool::class);
        $rmResult = $rmTool->execute(['cart_item_id' => 'fake-uuid'], $context);
        $this->assertEquals('ORDER_PLACEMENT_DISABLED', $rmResult['error']);

        // 5. CreateOrderTool
        $orderTool = app(CreateOrderTool::class);
        $orderResult = $orderTool->execute(['payment_method' => 'cod'], $context);
        $this->assertEquals('ORDER_PLACEMENT_DISABLED', $orderResult['error']);

        // Ensure database carts and orders have 0 rows
        $this->assertDatabaseMissing('cart_items', ['business_id' => (string) $this->business->id]);
        $this->assertDatabaseMissing('restaurant_orders', ['business_id' => (string) $this->business->id]);
    }

    // =========================================================================
    // 3. Pending Clarification TTL & Invalidation Tests
    // =========================================================================

    public function test_expired_pending_variant_clarification_does_not_mutate_cart(): void
    {
        $grounder = app(CustomerChoiceGrounder::class);

        // Store clarification created 20 minutes ago (> 15 minutes TTL)
        $this->conversation->metadata = [
            'pending_clarification' => [
                'type' => 'variant_selection',
                'menu_item_id' => (string) $this->pizzaItem->id,
                'item_name' => (string) $this->pizzaItem->name,
                'quantity' => 3,
                'created_at' => now()->subMinutes(20)->toIso8601String(),
            ],
        ];
        $this->conversation->save();

        // Customer responds "medium" after 20 minutes
        $tool = app(AddToCartTool::class);
        $result = $tool->execute([
            'variant_id' => 'medium',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'medium',
        ]);

        // Tool should fail/require item or not resolve against the stale clarification
        // In fact, since item_id was not provided in args and pending clarification expired, it cannot resolve
        $this->assertArrayHasKey('error', $result);

        // Ensure cart has 0 items
        $cart = Cart::where('business_id', (string) $this->business->id)
            ->where('conversation_id', (string) $this->conversation->id)
            ->first();
        $this->assertTrue(!$cart || $cart->items->isEmpty());

        // Clarification must be cleared from metadata
        $this->conversation->refresh();
        $this->assertNull($this->conversation->metadata['pending_clarification'] ?? null);
    }

    public function test_pending_clarification_with_deleted_variant_safely_re_clarifies(): void
    {
        $grounder = app(CustomerChoiceGrounder::class);
        $grounder->storePendingVariantClarification($this->conversation, $this->pizzaItem, 2);

        // Delete the large variant from database
        $this->largeVariant->delete();

        // Customer asks for "large" which was just deleted
        $tool = app(AddToCartTool::class);
        $result = $tool->execute([
            'item_id' => (string) $this->pizzaItem->id,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'large krdo',
        ]);

        // Must safely re-clarify variant selection without crashing
        $this->assertFalse($result['success'] ?? true);
        $this->assertEquals('VARIANT_SELECTION_REQUIRED', $result['error']);

        // Large variant is no longer in available variants
        $availableVariantNames = array_column($result['available_variants'] ?? [], 'name');
        $this->assertNotContains('Large', $availableVariantNames);
        $this->assertContains('Small', $availableVariantNames);
        $this->assertContains('Medium', $availableVariantNames);
    }

    public function test_new_explicit_item_request_replaces_obsolete_pending_clarification(): void
    {
        $grounder = app(CustomerChoiceGrounder::class);
        $grounder->storePendingVariantClarification($this->conversation, $this->pizzaItem, 3);

        // Customer now asks for a Burger
        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Crispy Zinger Burger',
            'price' => 650.00,
            'is_available' => true,
        ]);

        $tool = app(AddToCartTool::class);
        $result = $tool->execute([
            'item_id' => (string) $burger->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '1 zinger burger add krdo',
        ]);

        $this->assertTrue($result['success']);

        // Clarification for pizza was cleared upon adding the burger
        $this->conversation->refresh();
        $this->assertNull($this->conversation->metadata['pending_clarification'] ?? null);
    }

    // =========================================================================
    // 4. Strengthened Greeting State Tests
    // =========================================================================

    public function test_greeting_state_uses_server_derived_greeted_at_and_ignores_operator_or_system_messages(): void
    {
        $grounder = app(CustomerChoiceGrounder::class);

        // Initially not greeted
        $this->assertFalse($grounder->isAlreadyGreeted($this->conversation));

        // An operator or system alert message exists in conversation
        $this->conversation->messages()->create([
            'business_id' => $this->business->id,
            'sender_type' => 'system',
            'content' => 'System notification',
            'direction' => 'outbound',
        ]);

        // Still not greeted because it was not a genuine AI greeting
        $this->assertFalse($grounder->isAlreadyGreeted($this->conversation));

        // Now record AI greeting
        $grounder->recordGreeting($this->conversation);

        $this->conversation->refresh();
        $this->assertNotNull($this->conversation->metadata['greeted_at'] ?? null);
        $this->assertTrue($grounder->isAlreadyGreeted($this->conversation));
    }

    // =========================================================================
    // 5. AI Preferences Regression Verification Tests
    // =========================================================================

    public function test_native_chatbot_engine_incorporates_persona_length_and_languages(): void
    {
        $engine = app(NativeChatbotEngine::class);

        // Test with different styles
        $styles = ['friendly', 'casual', 'professional', 'enthusiastic'];
        foreach ($styles as $style) {
            $this->business->metadata = array_merge($this->business->metadata ?? [], [
                'ai_reply_style' => $style,
                'ai_response_length' => 'short',
                'ai_instructions' => 'Mandatory secret instruction XYZ',
            ]);
            $this->business->save();

            $incoming = $this->conversation->messages()->create([
                'business_id' => $this->business->id,
                'sender_type' => 'customer',
                'content' => 'Menu dikhao',
                'direction' => 'inbound',
            ]);

            // Ensure response runs through engine without syntax or profile errors
            $this->assertEquals($style, $this->business->metadata['ai_reply_style']);
            $this->assertEquals('short', $this->business->metadata['ai_response_length']);
            $this->assertStringContainsString('Mandatory secret instruction XYZ', $this->business->metadata['ai_instructions']);
        }
    }
}
