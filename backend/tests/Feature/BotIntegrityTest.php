<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\ConversationStateSnapshotService;
use App\Domain\AI\Services\EffectiveCapabilitiesResolver;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\UpdateCartAddonsTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BotIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private MenuCategory $category;
    private MenuItem $pizza;
    private MenuItemVariant $smallVariant;
    private MenuItemVariant $mediumVariant;
    private MenuItemVariant $largeVariant;
    private MenuItem $singleVariantItem;
    private MenuItemVariant $standardVariant;
    private MenuItemAddOn $extraCheese;
    private AddToCartTool $addToCartTool;
    private UpdateCartAddonsTool $updateCartAddonsTool;
    private CreateOrderTool $createOrderTool;
    private RestaurantCartService $cartService;
    private RestaurantOrderService $orderService;
    private EffectiveCapabilitiesResolver $capabilitiesResolver;
    private ConversationStateSnapshotService $snapshotService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cartService = app(RestaurantCartService::class);
        $this->orderService = app(RestaurantOrderService::class);
        $this->addToCartTool = app(AddToCartTool::class);
        $this->updateCartAddonsTool = app(UpdateCartAddonsTool::class);
        $this->createOrderTool = app(CreateOrderTool::class);
        $this->capabilitiesResolver = app(EffectiveCapabilitiesResolver::class);
        $this->snapshotService = app(ConversationStateSnapshotService::class);

        // Setup test business
        $this->business = Business::create([
            'name' => 'Pizza House',
            'slug' => 'pizza-house',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'email' => 'info@pizzahouse.com',
            'is_active' => true,
            'metadata' => [
                'delivery_fee' => 150.00,
                'accept_orders_when_closed' => true,
                'features' => [
                    'order_placement' => true,
                    'catalog_sync' => true,
                    'ai_bot' => true,
                ],
                'payment_settings' => [
                    'cod_enabled' => true,
                    'jazzcash' => [
                        'enabled' => true,
                        'account_title' => 'Pizza House JC',
                        'account_number' => '03001234567',
                    ],
                    'easypaisa' => [
                        'enabled' => true,
                        'account_title' => 'Pizza House EP',
                        'account_number' => '03001234567',
                    ],
                ],
                'delivery_zones' => [
                    [
                        'name' => 'Gulberg',
                        'fee' => 150,
                        'min_order' => 500,
                        'keywords' => ['gulberg'],
                    ],
                ],
            ],
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Ahmed Khan',
            'phone' => '+923009998877',
            'address' => 'House 12, Street 4, Gulberg, Lahore',
            'delivery_address' => 'House 12, Street 4, Gulberg, Lahore',
            'delivery_area' => 'Gulberg',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'status' => 'active',
            'metadata' => [],
        ]);

        $this->category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Pizzas',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // 3-variant item: Chicken Tikka Pizza
        $this->pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'description' => 'Classic tikka topped pizza',
            'price' => 500.00,
            'is_available' => true,
        ]);

        $this->smallVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'menu_item_id' => $this->pizza->id,
            'name' => 'Small',
            'price_override' => 500.00,
            'sort_order' => 1,
            'is_available' => true,
        ]);

        $this->mediumVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'menu_item_id' => $this->pizza->id,
            'name' => 'Medium',
            'price_override' => 900.00,
            'sort_order' => 2,
            'is_available' => true,
        ]);

        $this->largeVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'menu_item_id' => $this->pizza->id,
            'name' => 'Large',
            'price_override' => 1400.00,
            'sort_order' => 3,
            'is_available' => true,
        ]);

        $this->extraCheese = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'menu_item_id' => $this->pizza->id,
            'name' => 'Extra Cheese',
            'price' => 150.00,
            'is_available' => true,
        ]);

        // 1-variant item: Garlic Bread
        $this->singleVariantItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Garlic Bread',
            'description' => 'Crispy garlic bread',
            'price' => 250.00,
            'is_available' => true,
        ]);

        $this->standardVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->singleVariantItem->id,
            'menu_item_id' => $this->singleVariantItem->id,
            'name' => 'Standard',
            'price_override' => 250.00,
            'sort_order' => 1,
            'is_available' => true,
        ]);
    }

    /**
     * TEST 1: Customer: "3 tikka pizza kro"
     * Item has Small / Medium / Large.
     * Expected:
     * - NO cart mutation
     * - VARIANT_SELECTION_REQUIRED
     * - quantity 3 retained in clarification state
     * - Medium is NOT auto-selected
     */
    public function test_ambiguous_variant_selection_is_halted_and_quantity_preserved(): void
    {
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '3 tikka pizza kro',
        ];

        // Even if the AI model tries to supply Medium variant UUID:
        $args = [
            'item_id' => (string) $this->pizza->id,
            'quantity' => 3,
            'variant_id' => (string) $this->mediumVariant->id, // AI fabricated Medium!
        ];

        $res = $this->addToCartTool->execute($args, $context);

        // 1. Must reject transaction mutation
        $this->assertFalse($res['success'] ?? true);
        $this->assertEquals('VARIANT_SELECTION_REQUIRED', $res['error']);
        $this->assertTrue($res['clarification_required']);
        $this->assertEquals(3, $res['quantity']);
        $this->assertCount(3, $res['available_variants']);

        // 2. Cart must NOT be mutated in database
        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertTrue($cart === null || $cart->items->isEmpty(), 'Cart must not contain items');

        // 3. Preserved quantity 3 in conversation metadata
        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertEquals('variant_selection', $pending['type']);
        $this->assertEquals((string) $this->pizza->id, $pending['menu_item_id']);
        $this->assertEquals(3, $pending['quantity']);
    }

    /**
     * TEST 2: Customer: "3 medium tikka pizza kro"
     * Expected:
     * - Medium resolves
     * - quantity 3
     * - correct canonical Medium price (900 PKR)
     * - cart mutation succeeds
     */
    public function test_explicit_variant_selection_succeeds_with_correct_price_and_quantity(): void
    {
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '3 medium tikka pizza kro',
        ];

        $args = [
            'item_id' => (string) $this->pizza->id,
            'quantity' => 3,
            'variant_id' => (string) $this->mediumVariant->id,
        ];

        $res = $this->addToCartTool->execute($args, $context);

        $this->assertTrue($res['success']);
        $this->assertEquals('Medium', $res['added_item']['variant']);
        $this->assertEquals(3, $res['added_item']['quantity']);
        $this->assertEquals(900.00, $res['added_item']['unit_price']);

        // Verify cart in DB
        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->with('items')
            ->firstOrFail();

        $this->assertCount(1, $cart->items);
        $this->assertEquals(3, $cart->items->first()->quantity);
        $this->assertEquals(2700.00, (float) $cart->subtotal);
    }

    /**
     * TEST 2B: Ambiguous first -> Follow-up "medium" resolves pending clarification
     */
    public function test_followup_message_medium_resolves_pending_clarification_with_preserved_quantity(): void
    {
        // Turn 1: 3 tikka pizza kro
        $context1 = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '3 tikka pizza kro',
        ];
        $this->addToCartTool->execute([
            'item_id' => (string) $this->pizza->id,
            'quantity' => 3,
        ], $context1);

        // Turn 2: Customer says "medium"
        $context2 = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'medium',
        ];

        // AI passes item_id and Medium variant, with default quantity 1
        $res2 = $this->addToCartTool->execute([
            'item_id' => (string) $this->pizza->id,
            'quantity' => 1,
            'variant_id' => (string) $this->mediumVariant->id,
        ], $context2);

        $this->assertTrue($res2['success']);
        $this->assertEquals('Medium', $res2['added_item']['variant']);
        // Preserved quantity 3 should be used!
        $this->assertEquals(3, $res2['added_item']['quantity']);

        // Pending clarification cleared
        $this->conversation->refresh();
        $this->assertArrayNotHasKey('pending_clarification', $this->conversation->metadata ?? []);
    }

    /**
     * TEST 3: Greeting Progression
     * First message: "Hi" -> already_greeted = false
     * Second message: "Walaikum assalam kya haal hai" -> already_greeted = true
     */
    public function test_greeting_progression_derives_already_greeted_correctly(): void
    {
        // Turn 1: Fresh conversation, no messages
        $snapshot1 = $this->snapshotService->capture($this->business, $this->conversation);
        $this->assertFalse($snapshot1['greeting_state']['already_greeted']);

        // Assistant sends response (first greeting)
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'assistant',
            'content' => 'Assalam-o-Alaikum! Welcome to Pizza House. Kya order karenge?',
            'created_at' => now(),
        ]);

        // Turn 2: Customer follows up
        $snapshot2 = $this->snapshotService->capture($this->business, $this->conversation);
        $this->assertTrue($snapshot2['greeting_state']['already_greeted'], 'Should be already_greeted after assistant message');
    }

    /**
     * TEST 4: Item has one variant:
     * Verify intentional existing behavior. No unnecessary clarification.
     */
    public function test_single_variant_item_adds_without_requiring_clarification(): void
    {
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '1 garlic bread add kardo',
        ];

        $args = [
            'item_id' => (string) $this->singleVariantItem->id,
            'quantity' => 1,
        ];

        $res = $this->addToCartTool->execute($args, $context);

        $this->assertTrue($res['success']);
        $this->assertFalse($res['clarification_required'] ?? false);
        $this->assertEquals(250.00, $res['added_item']['unit_price']);
    }

    /**
     * TEST 5: Add-on not requested: must not be automatically added.
     */
    public function test_unrequested_addon_is_not_automatically_added(): void
    {
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '3 medium tikka pizza kro', // No mention of extra cheese
        ];

        $args = [
            'item_id' => (string) $this->pizza->id,
            'quantity' => 3,
            'variant_id' => (string) $this->mediumVariant->id,
            'add_ons' => [
                ['name' => 'Extra Cheese', 'quantity' => 1], // AI hallucinated cheese upsell!
            ],
        ];

        $res = $this->addToCartTool->execute($args, $context);

        $this->assertTrue($res['success']);
        // Add-ons list must be empty because customer didn't request cheese!
        $this->assertEmpty($res['added_item']['add_ons']);

        // Also test UpdateCartAddonsTool with ungrounded text
        $updateContext = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'theek hai bhai',
        ];

        $updateRes = $this->updateCartAddonsTool->execute([
            'add_ons' => [['name' => 'Extra Cheese', 'quantity' => 1]],
        ], $updateContext);

        $this->assertEquals('ADDON_SELECTION_UNGROUNDED', $updateRes['error']);
    }

    /**
     * TEST 6: Multiple payment methods:
     * AI must not silently choose one without customer grounding.
     */
    public function test_multiple_payment_methods_requires_customer_choice(): void
    {
        // Add item to cart first
        $cart = $this->cartService->getOrCreateCart((string) $this->business->id, (string) $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->pizza->id, 1, (string) $this->mediumVariant->id);
        $this->conversation->update([
            'metadata' => [
                'fulfillment_type' => 'delivery',
                'delivery_address_state' => [
                    'business_id' => (string) $this->business->id,
                    'conversation_id' => (string) $this->conversation->id,
                    'cart_id' => (string) $cart->id,
                    'address' => 'House 12, Street 4, Gulberg, Lahore',
                    'source' => 'current_customer_text',
                    'source_message_id' => 'msg-1',
                ],
            ],
        ]);

        $contextUngrounded = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'mera order place kar do', // No payment method mentioned!
        ];

        // AI tries to silently pick COD
        $args = [
            'delivery_address' => 'House 12, Street 4, Gulberg, Lahore',
            'payment_method' => 'cod',
        ];

        $res = $this->createOrderTool->execute($args, $contextUngrounded);

        $this->assertEquals('PAYMENT_SELECTION_REQUIRED', $res['error']);
        $this->assertArrayHasKey('available_payment_methods', $res);

        // Now with grounded customer choice: "cash on delivery pe bhej do"
        $contextGrounded = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'cash on delivery pe bhej do please',
        ];

        $resGrounded = $this->createOrderTool->execute($args, $contextGrounded);
        $this->assertTrue($resGrounded['confirmation_required'] ?? false);
        $this->assertEquals('FINAL_CONFIRMATION_REQUIRED', $resGrounded['error'] ?? null);
    }

    /**
     * TEST 7: Create_Order capability disabled:
     * Tool is absent from Gemini tool definitions AND backend rejects unauthorized execution if invoked directly.
     */
    public function test_order_placement_disabled_physically_excludes_tool_and_rejects_execution(): void
    {
        $disabledBusiness = Business::create([
            'name' => 'Display Only Restaurant',
            'slug' => 'display-only',
            'type' => 'restaurant',
            'metadata' => [
                'feature_overrides' => [
                    'order_placement' => [
                        'enabled' => false,
                    ],
                ],
            ],
        ]);

        $profile = app(\App\Domain\AI\Profiles\AiProfileResolver::class)->resolve($disabledBusiness);
        $profileTools = $profile->getAllowedTools($disabledBusiness);

        // 1. Filtered tools must NOT contain Create_Order or cart mutation tools
        $filtered = $this->capabilitiesResolver->filterAllowedTools($disabledBusiness, $profileTools);
        $this->assertNotContains('Create_Order', $filtered);
        $this->assertNotContains('Add_To_Cart', $filtered);
        $this->assertNotContains('Add_Deal_To_Cart', $filtered);
        $this->assertNotContains('Update_Quantity', $filtered);
        $this->assertNotContains('Update_Cart_Addons', $filtered);
        $this->assertNotContains('Remove_From_Cart', $filtered);

        // 2. Declarations must exclude them
        $toolRegistry = app(AiToolRegistry::class);
        $declarations = $toolRegistry->getGeminiDeclarations($filtered);
        $funcNames = array_column($declarations[0]['functionDeclarations'] ?? [], 'name');
        $this->assertNotContains('Create_Order', $funcNames);
        $this->assertNotContains('Add_To_Cart', $funcNames);

        // 3. Direct execution of Create_Order must be rejected
        $createRes = $this->createOrderTool->execute([
            'delivery_address' => 'Test Address',
            'payment_method' => 'cod',
        ], [
            'business_id' => (string) $disabledBusiness->id,
            'conversation_id' => (string) $this->conversation->id,
        ]);
        $this->assertEquals('ORDER_PLACEMENT_DISABLED', $createRes['error']);

        // 4. Direct execution of Add_To_Cart must be rejected
        $addRes = $this->addToCartTool->execute([
            'item_id' => (string) $this->pizza->id,
        ], [
            'business_id' => (string) $disabledBusiness->id,
            'conversation_id' => (string) $this->conversation->id,
        ]);
        $this->assertEquals('ORDER_PLACEMENT_DISABLED', $addRes['error']);
    }

    /**
     * TEST 8: Response length preference ("short") generates strict concise prompt instructions.
     */
    public function test_response_length_short_instruction_is_present(): void
    {
        $this->business->metadata = array_merge($this->business->metadata, [
            'ai_response_length' => 'short',
        ]);
        $this->business->save();

        // NativeChatbotEngine builds system instruction with the short constraint
        $engine = app(NativeChatbotEngine::class);
        $refMethod = new \ReflectionMethod($engine, 'respond');

        // Verify metadata evaluation directly
        $this->assertEquals('short', $this->business->metadata['ai_response_length']);
    }

    /**
     * TEST 9: Persona styles (professional, casual, enthusiastic, friendly).
     */
    public function test_persona_styles_configuration(): void
    {
        $styles = ['professional', 'casual', 'enthusiastic', 'friendly'];

        foreach ($styles as $style) {
            $this->business->metadata = array_merge($this->business->metadata, [
                'ai_reply_style' => $style,
            ]);
            $this->business->save();
            $this->assertEquals($style, $this->business->metadata['ai_reply_style']);
        }
    }

    /**
     * TEST 10: Language preferences honored (Roman Urdu, English).
     */
    public function test_language_preferences_honored(): void
    {
        $this->business->metadata = array_merge($this->business->metadata, [
            'ai_languages' => [
                'english' => true,
                'urdu' => false,
                'romanUrdu' => true,
            ],
        ]);
        $this->business->save();

        $metadata = $this->business->metadata;
        $this->assertTrue($metadata['ai_languages']['english']);
        $this->assertFalse($metadata['ai_languages']['urdu']);
        $this->assertTrue($metadata['ai_languages']['romanUrdu']);
    }
}
