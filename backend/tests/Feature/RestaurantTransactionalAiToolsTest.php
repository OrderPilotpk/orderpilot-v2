<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\GetCartTool;
use App\Domain\AI\Tools\RemoveFromCartTool;
use App\Domain\AI\Tools\UpdateQuantityTool;
use App\Jobs\ProcessConversationMessage;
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

    private GetCartTool $getCartTool;

    private AddToCartTool $addToCartTool;

    private UpdateQuantityTool $updateQuantityTool;

    private RemoveFromCartTool $removeFromCartTool;

    private CreateOrderTool $createOrderTool;

    protected function setUp(): void
    {
        parent::setUp();

        $this->getCartTool = app(GetCartTool::class);
        $this->addToCartTool = app(AddToCartTool::class);
        $this->updateQuantityTool = app(UpdateQuantityTool::class);
        $this->removeFromCartTool = app(RemoveFromCartTool::class);
        $this->createOrderTool = app(CreateOrderTool::class);

        // 1. Restaurant A
        $this->restaurantA = Business::create([
            'name' => 'Burger House A',
            'slug' => 'burger-house-a',
            'type' => 'restaurant',
            'phone' => '+923001112233',
            'currency' => 'PKR',
            'plan' => 'Pro',
            'metadata' => [
                'delivery_fee' => 120.00,
                'accept_orders_when_closed' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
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
            'plan' => 'Pro',
            'metadata' => [
                'delivery_fee' => 150.00,
                'accept_orders_when_closed' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
            ],
            'ai_enabled' => true,
        ]);

        // 3. Customers & Conversations for Restaurant A
        $this->customerA1 = Customer::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Customer 1',
            'phone' => '+923111111111',
            'delivery_address' => 'House 12, Street 4, Qasimabad',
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
            'address' => 'Latifabad Unit 7',
        ]);
        $this->convA2 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA2->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);

        // 4. Catalog for Restaurant A
        $categoryA = MenuCategory::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Burgers',
            'sort_order' => 1,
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
            'is_available' => true,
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
        $context = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
        ];

        $res = $this->getCartTool->execute([], $context);

        $this->assertEquals('active', $res['status']);
        $this->assertEquals('PKR', $res['currency']);
        $this->assertEquals(0, $res['items_count']);
        $this->assertEquals(0, $res['subtotal']);
        $this->assertEquals(120, $res['delivery_fee']);
        $this->assertEquals(120, $res['total']);
    }

    public function test_add_to_cart_calculates_canonical_totals_with_variants_and_addons(): void
    {
        $context = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'trusted_programmatic_context' => true,
        ];

        // Add 2 Zinger Burgers with Breast variant (700) + Extra Cheese (60) = 760 each * 2 = 1520 + 120 delivery = 1640
        $res = $this->addToCartTool->execute([
            'item_id' => $this->zinger->id,
            'quantity' => 2,
            'variant_id' => $this->zingerBreast->id,
            'add_on_ids' => [$this->extraCheese->id],
            'special_instructions' => 'Make it spicy',
        ], $context);

        $this->assertArrayNotHasKey('error', $res);
        $this->assertEquals(1, $res['items_count']);
        $this->assertEquals('Zinger Burger', $res['items'][0]['name']);
        $this->assertEquals('Breast Piece', $res['items'][0]['variant']);
        $this->assertEquals(2, $res['items'][0]['quantity']);
        $this->assertEquals(700, $res['items'][0]['unit_price']);
        $this->assertEquals(1520, $res['items'][0]['line_total']);
        $this->assertEquals(1520, $res['subtotal']);
        $this->assertEquals(120, $res['delivery_fee']);
        $this->assertEquals(1640, $res['total']);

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
        $context = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'trusted_programmatic_context' => true,
        ];

        $res = $this->addToCartTool->execute([
            'item_id' => $this->unavailablePizza->id,
            'quantity' => 1,
        ], $context);

        $this->assertArrayHasKey('error', $res);
        $this->assertSame('ITEM_UNAVAILABLE', $res['error']);
        $this->assertStringContainsString('Special Pizza', $res['message']);
    }

    public function test_add_to_cart_rejects_foreign_tenant_item(): void
    {
        $catB = MenuCategory::create(['business_id' => $this->restaurantB->id, 'name' => 'Cat B']);
        $foreignItem = MenuItem::create([
            'business_id' => $this->restaurantB->id,
            'category_id' => $catB->id,
            'name' => 'Foreign Wrap',
            'price' => 300.00,
            'is_available' => true,
        ]);

        $contextA = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'trusted_programmatic_context' => true,
        ];

        $res = $this->addToCartTool->execute([
            'item_id' => $foreignItem->id,
            'quantity' => 1,
        ], $contextA);

        $this->assertArrayHasKey('error', $res);
        $this->assertStringContainsString('does not exist on the menu', $res['error']);
    }

    public function test_update_quantity_and_remove_from_cart(): void
    {
        $context = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'trusted_programmatic_context' => true,
        ];

        // 1. Add item (plain Zinger: 650)
        $addRes = $this->addToCartTool->execute([
            'item_id' => $this->zinger->id,
            'quantity' => 1,
        ], $context);

        $this->assertArrayNotHasKey('error', $addRes);
        $cartItemId = $addRes['items'][0]['cart_item_id'];

        // 2. Update quantity to 3 (650 * 3 = 1950 + 120 = 2070)
        $updateRes = $this->updateQuantityTool->execute([
            'cart_item_id' => $cartItemId,
            'quantity' => 3,
        ], $context);

        $this->assertArrayNotHasKey('error', $updateRes);
        $this->assertEquals(3, $updateRes['items'][0]['quantity']);
        $this->assertEquals(1950, $updateRes['items'][0]['line_total']);
        $this->assertEquals(1950, $updateRes['subtotal']);
        $this->assertEquals(2070, $updateRes['total']);

        // 3. Remove item from cart
        $deleteRes = $this->removeFromCartTool->execute([
            'cart_item_id' => $cartItemId,
        ], $context);

        $this->assertArrayNotHasKey('error', $deleteRes);
        $this->assertEquals(0, $deleteRes['items_count']);
        $this->assertEquals(0, $deleteRes['subtotal']);
        $this->assertEquals(120, $deleteRes['total']);
    }

    public function test_removal_uses_bot_decision_with_customer_text_evidence_not_keyword_override(): void
    {
        $context = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'trusted_programmatic_context' => true,
        ];
        $added = $this->addToCartTool->execute(['item_id' => $this->zinger->id, 'quantity' => 1], $context);
        $cartItemId = $added['items'][0]['cart_item_id'];

        $updateContext = array_merge($context, ['incoming_text' => 'Zinger ko remove nahi karna, quantity 3 kar do']);
        $updated = $this->updateQuantityTool->execute([
            'cart_item_id' => $cartItemId,
            'quantity' => 3,
        ], $updateContext);
        $this->assertTrue($updated['success']);
        $this->assertSame(3, $updated['updated_item']['new_quantity']);

        $zeroWithoutEvidence = $this->updateQuantityTool->execute([
            'cart_item_id' => $cartItemId,
            'quantity' => 0,
        ], $updateContext);
        $this->assertSame('QUANTITY_GROUNDING_FAILED', $zeroWithoutEvidence['error']);

        $rejected = $this->removeFromCartTool->execute([
            'cart_item_id' => $cartItemId,
            'removal_evidence' => 'please delete Zinger',
        ], $updateContext);
        $this->assertSame('CUSTOMER_REMOVAL_EVIDENCE_REQUIRED', $rejected['error']);

        $removalContext = array_merge($context, ['incoming_text' => 'Zinger is order se nikaal dein']);
        $removed = $this->removeFromCartTool->execute([
            'cart_item_id' => $cartItemId,
            'removal_evidence' => 'Zinger is order se nikaal dein',
        ], $removalContext);
        $this->assertTrue($removed['success']);
        $this->assertSame(0, $removed['items_count']);
    }

    public function test_create_order_from_cart_creates_order_and_converts_cart(): void
    {
        $authContext = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue(
            (string) $this->restaurantA->id,
            (string) $this->convA1->id,
            \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
        );

        $msgInit = \App\Models\Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 Zinger Burger Street 5, Phase 2, Qasimabad cod pe',
            'status' => 'received',
        ]);

        $context = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'incoming_message_id' => (string) $msgInit->id,
            'server_auth_context' => $authContext,
            'incoming_text' => $msgInit->content,
        ];

        // Add 1 Zinger
        $this->addToCartTool->execute([
            'item_id' => $this->zinger->id,
            'quantity' => 1,
        ], $context);

        $prepRes = $this->createOrderTool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Street 5, Phase 2, Qasimabad',
            'payment_method' => 'cod',
            'notes' => 'Call before arriving',
        ], $context);

        $snapshotId = $prepRes['snapshot_id'];

        $guard = app(\App\Domain\AI\Services\OrderConfirmationGuard::class);
        $this->convA1->refresh();
        $pending = $guard->getPending($this->convA1);
        $pending['created_at'] = now()->subSeconds(10)->toIso8601String();
        $this->convA1->update(['metadata' => array_merge($this->convA1->metadata ?? [], ['pending_order_confirmation' => $pending])]);

        $promptIssuedAt = now()->subSeconds(2);
        $promptMsg = \App\Models\Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order summary prompt',
            'status' => 'sent',
            'created_at' => $promptIssuedAt,
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshotId,
            ],
        ]);

        $guard->markPromptIssued(
            $this->convA1,
            (string) $promptMsg->id,
            $snapshotId,
            $promptIssuedAt
        );

        $msgConfirm = \App\Models\Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);

        $contextConfirm = array_merge($context, [
            'incoming_message_id' => (string) $msgConfirm->id,
            'incoming_text' => $msgConfirm->content,
        ]);

        // Place order
        $orderRes = $this->createOrderTool->execute([
            'checkout_action' => 'confirm',
            'delivery_address' => 'Street 5, Phase 2, Qasimabad',
            'payment_method' => 'cod',
            'notes' => 'Call before arriving',
        ], $contextConfirm);

        $this->assertArrayNotHasKey('error', $orderRes);
        $this->assertEquals('new', $orderRes['status']);
        $this->assertEquals('delivery', $orderRes['fulfillment_type']);
        $this->assertEquals(1, $orderRes['items_count']);
        $this->assertEquals(650, $orderRes['subtotal']);
        $this->assertEquals(120, $orderRes['delivery_fee']);
        $this->assertEquals(770, $orderRes['total']);
        $this->assertFalse($orderRes['is_replay']);

        $orderNumber = $orderRes['order_number'];
        $this->assertStringStartsWith('OP-', $orderNumber);

        // Verify Cart converted
        $cart = Cart::where('conversation_id', $this->convA1->id)->where('business_id', $this->restaurantA->id)->latest()->first();
        $this->assertEquals('converted', $cart->status);

        // Verify Customer order stats for new/unsettled order remain 0 until completed
        $customer = $this->customerA1->fresh();
        $this->assertEquals(0, $customer->total_orders);
        $this->assertEquals(0.00, (float) $customer->total_spend);
    }

    public function test_create_order_idempotency_prevents_duplicate_orders(): void
    {
        $authContext = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue(
            (string) $this->restaurantA->id,
            (string) $this->convA1->id,
            \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
        );

        $msgInit = \App\Models\Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 Zinger Burger Street 5, Phase 2, Qasimabad cod pe',
            'status' => 'received',
        ]);

        $context = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'incoming_message_id' => (string) $msgInit->id,
            'server_auth_context' => $authContext,
            'incoming_text' => $msgInit->content,
        ];

        // Add item
        $this->addToCartTool->execute([
            'item_id' => $this->zinger->id,
            'quantity' => 1,
        ], $context);

        $prepRes = $this->createOrderTool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Street 5, Phase 2, Qasimabad',
            'payment_method' => 'cod',
        ], $context);

        $snapshotId = $prepRes['snapshot_id'];

        $guard = app(\App\Domain\AI\Services\OrderConfirmationGuard::class);
        $this->convA1->refresh();
        $pending = $guard->getPending($this->convA1);
        $pending['created_at'] = now()->subSeconds(10)->toIso8601String();
        $this->convA1->update(['metadata' => array_merge($this->convA1->metadata ?? [], ['pending_order_confirmation' => $pending])]);

        $promptIssuedAt = now()->subSeconds(2);
        $promptMsg = \App\Models\Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order summary prompt',
            'status' => 'sent',
            'created_at' => $promptIssuedAt,
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshotId,
            ],
        ]);

        $guard->markPromptIssued(
            $this->convA1,
            (string) $promptMsg->id,
            $snapshotId,
            $promptIssuedAt
        );

        $msgConfirm = \App\Models\Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);

        $contextConfirm = array_merge($context, [
            'incoming_message_id' => (string) $msgConfirm->id,
            'incoming_text' => $msgConfirm->content,
        ]);

        // First call
        $firstCall = $this->createOrderTool->execute([
            'checkout_action' => 'confirm',
            'delivery_address' => 'Street 5, Phase 2, Qasimabad',
            'payment_method' => 'cod',
        ], $contextConfirm);

        $this->assertArrayNotHasKey('error', $firstCall);
        $this->assertFalse($firstCall['is_replay']);
        $firstOrderNumber = $firstCall['order_number'];

        // Second call with same message context (e.g. retry)
        $secondCall = $this->createOrderTool->execute([
            'checkout_action' => 'confirm',
            'delivery_address' => 'Street 5, Phase 2, Qasimabad',
            'payment_method' => 'cod',
        ], $contextConfirm);

        $this->assertTrue($secondCall['is_replay']);
        $this->assertEquals($firstOrderNumber, $secondCall['order_number']);

        // Verify only 1 order created in DB
        $this->assertEquals(1, RestaurantOrder::where('business_id', $this->restaurantA->id)->count());
    }

    public function test_cross_customer_and_cross_tenant_cart_isolation(): void
    {
        $context1 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'trusted_programmatic_context' => true,
        ];
        $context2 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA2->id,
            'trusted_programmatic_context' => true,
        ];

        // Customer 1 adds 2 Zingers
        $this->addToCartTool->execute([
            'item_id' => $this->zinger->id,
            'quantity' => 2,
        ], $context1);

        // Customer 2 views cart
        $cart2Res = $this->getCartTool->execute([], $context2);

        // Customer 2's cart must be empty (0 items), never seeing Customer 1's items
        $this->assertEquals(0, $cart2Res['items_count']);
        $this->assertEquals(0, $cart2Res['subtotal']);
    }

    public function test_transactional_tools_rejected_in_human_mode(): void
    {
        // Switch conversation to human mode
        $this->convA1->update(['handling_mode' => 'human']);

        $incomingMsg = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Add 1 zinger',
            'status' => 'received',
        ]);

        $called = false;
        $mockEngine = new class($called) implements ChatbotEngine
        {
            public function __construct(public bool &$called) {}

            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $this->called = true;

                return ['success' => true, 'reply' => 'Should not be called'];
            }
        };

        $job = new ProcessConversationMessage($this->convA1->id, $incomingMsg->id);
        $job->handle($mockEngine);

        $this->assertFalse($called, 'AI engine must not be invoked when handling_mode is human');
    }

    public function test_transactional_tools_rejected_when_business_ai_disabled(): void
    {
        // Disable AI for Business A
        $this->restaurantA->update(['ai_enabled' => false]);

        $incomingMsg = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $this->convA1->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Add 1 zinger',
            'status' => 'received',
        ]);

        $called = false;
        $mockEngine = new class($called) implements ChatbotEngine
        {
            public function __construct(public bool &$called) {}

            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $this->called = true;

                return ['success' => true, 'reply' => 'Should not be called'];
            }
        };

        $job = new ProcessConversationMessage($this->convA1->id, $incomingMsg->id);
        $job->handle($mockEngine);

        $this->assertFalse($called, 'AI engine must not be invoked when business AI is disabled');
    }

    public function test_order_intent_segmentation_distinguishes_menu_items_from_address_and_payment(): void
    {
        $category = MenuCategory::firstOrCreate(
            ['business_id' => $this->restaurantA->id, 'name' => 'Specials'],
            ['sort_order' => 2]
        );

        $biryani = MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $category->id,
            'name' => 'Special Biryani',
            'aliases' => ['biryni', 'biryani'],
            'price' => 380.00,
            'is_available' => true,
        ]);

        $tikkaPizza = MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $category->id,
            'name' => 'Tikka Pizza',
            'aliases' => ['tikka pizza'],
            'price' => 1200.00,
            'is_available' => true,
        ]);

        $zingerFilet = MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $category->id,
            'name' => 'Zinger Filet',
            'aliases' => ['zinger filet'],
            'price' => 790.00,
            'is_available' => true,
        ]);

        $fries = MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $category->id,
            'name' => 'French Fries',
            'aliases' => ['fries'],
            'price' => 250.00,
            'is_available' => true,
        ]);

        // Scenario 1: "1 Zinger Burger Street 5, Phase 2, Qasimabad cod pe" -> one Zinger Burger, quantity 1
        $conv1 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);
        $msg1 = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv1->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 Zinger Burger Street 5, Phase 2, Qasimabad cod pe',
            'status' => 'received',
        ]);
        $context1 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv1->id,
            'incoming_message_id' => (string) $msg1->id,
            'incoming_text' => $msg1->content,
        ];
        $res1 = $this->addToCartTool->execute([], $context1);
        $this->assertArrayNotHasKey('error', $res1);
        $this->assertEquals(1, $res1['items_count']);
        $this->assertEquals('Zinger Burger', $res1['items'][0]['name']);
        $this->assertEquals(1, $res1['items'][0]['quantity']);

        // Scenario 2: "2 biryni krdo or 2 tikka pizza or 1 zinger filet krdo" -> three lines, quantities 2/2/1, correct canonical subtotal PKR 3,950
        // Subtotal: (380 * 2) + (1200 * 2) + (790 * 1) = 760 + 2400 + 790 = 3950
        $conv2 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);
        $msg2 = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv2->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 biryni krdo or 2 tikka pizza or 1 zinger filet krdo',
            'status' => 'received',
        ]);
        $context2 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv2->id,
            'incoming_message_id' => (string) $msg2->id,
            'incoming_text' => $msg2->content,
        ];
        $res2 = $this->addToCartTool->execute([
            'item_id' => (string) $biryani->id,
            'batch_items' => [
                ['item_id' => (string) $biryani->id, 'quantity' => 2],
                ['item_id' => (string) $tikkaPizza->id, 'quantity' => 2],
                ['item_id' => (string) $zingerFilet->id, 'quantity' => 1],
            ],
        ], $context2);
        $this->assertArrayNotHasKey('error', $res2);
        $this->assertEquals(3, $res2['items_count']);
        $this->assertEquals(3950, $res2['subtotal']);
        $itemsByName = collect($res2['items'])->keyBy('name');
        $this->assertEquals(2, $itemsByName['Special Biryani']['quantity']);
        $this->assertEquals(2, $itemsByName['Tikka Pizza']['quantity']);
        $this->assertEquals(1, $itemsByName['Zinger Filet']['quantity']);

        // Scenario 3: "1 burger, 2 fries, Street 5" -> both requested items, no extra items
        $conv3 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);
        $msg3 = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv3->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 burger, 2 fries, Street 5',
            'status' => 'received',
        ]);
        $context3 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv3->id,
            'incoming_message_id' => (string) $msg3->id,
            'incoming_text' => $msg3->content,
        ];
        $batchArgs3 = [
            'item_id' => (string) $this->zinger->id,
            'batch_items' => [
                ['item_id' => (string) $this->zinger->id, 'quantity' => 1],
                ['item_id' => (string) $fries->id, 'quantity' => 2],
            ],
        ];
        $res3 = $this->addToCartTool->execute($batchArgs3, $context3);
        $this->assertArrayNotHasKey('error', $res3);
        $this->assertEquals(2, $res3['items_count']);
        $cart3Items = collect($res3['items'])->keyBy('name');
        $this->assertEquals(1, $cart3Items['Zinger Burger']['quantity']);
        $this->assertEquals(2, $cart3Items['French Fries']['quantity']);

        // Negative Scenario A: "1 burger, dragon roll, Street 5" -> unknown food item must trigger atomic rejection, no partial mutation
        $convDragon1 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);
        $msgDragon1 = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $convDragon1->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 burger, dragon roll, Street 5',
            'status' => 'received',
        ]);
        $contextDragon1 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $convDragon1->id,
            'incoming_message_id' => (string) $msgDragon1->id,
            'incoming_text' => $msgDragon1->content,
        ];
        $resDragon1 = $this->addToCartTool->execute([], $contextDragon1);
        $this->assertFalse($resDragon1['success']);
        $this->assertEquals('UNMATCHED_ITEMS_IN_BATCH', $resDragon1['error']);
        $cartDragon1 = Cart::where('conversation_id', $convDragon1->id)->first();
        $this->assertTrue(! $cartDragon1 || $cartDragon1->items->isEmpty(), 'Cart must not undergo partial mutation when unknown food item is requested alongside address');

        // Negative Scenario B: "1 burger, dragon roll cod pe" -> unknown food item must trigger atomic rejection, no partial mutation
        $convDragon2 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);
        $msgDragon2 = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $convDragon2->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 burger, dragon roll cod pe',
            'status' => 'received',
        ]);
        $contextDragon2 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $convDragon2->id,
            'incoming_message_id' => (string) $msgDragon2->id,
            'incoming_text' => $msgDragon2->content,
        ];
        $resDragon2 = $this->addToCartTool->execute([], $contextDragon2);
        $this->assertFalse($resDragon2['success']);
        $this->assertEquals('UNMATCHED_ITEMS_IN_BATCH', $resDragon2['error']);
        $cartDragon2 = Cart::where('conversation_id', $convDragon2->id)->first();
        $this->assertTrue(! $cartDragon2 || $cartDragon2->items->isEmpty(), 'Cart must not undergo partial mutation when unknown food item has payment suffix');

        // Scenario 4: One real requested menu item unavailable -> no partial mutation (atomic failure)
        $conv4 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);
        $msg4 = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv4->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 burger, 1 Special Pizza, Street 5, Phase 2',
            'status' => 'received',
        ]);
        $context4 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv4->id,
            'incoming_message_id' => (string) $msg4->id,
            'incoming_text' => $msg4->content,
        ];
        $res4 = $this->addToCartTool->execute([], $context4);
        $this->assertFalse($res4['success']);
        $this->assertEquals('ITEM_UNAVAILABLE', $res4['error']);
        $cart4 = Cart::where('conversation_id', $conv4->id)->first();
        $this->assertTrue(! $cart4 || $cart4->items->isEmpty(), 'Cart must not undergo partial mutation on unavailable item');

        // Scenario 5: Ambiguous second item -> ask clarification; no partial mutation
        MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $category->id,
            'name' => 'Chicken Alfredo Pasta',
            'aliases' => ['alfredo pasta', 'pasta'],
            'price' => 800.00,
            'is_available' => true,
        ]);
        MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $category->id,
            'name' => 'Spicy Red Sauce Pasta',
            'aliases' => ['red pasta', 'pasta'],
            'price' => 750.00,
            'is_available' => true,
        ]);
        $conv5 = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $this->customerA1->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'active',
        ]);
        $msg5 = Message::create([
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv5->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 burger, 1 pasta, Street 5, Phase 2',
            'status' => 'received',
        ]);
        $context5 = [
            'business_id' => $this->restaurantA->id,
            'conversation_id' => $conv5->id,
            'incoming_message_id' => (string) $msg5->id,
            'incoming_text' => $msg5->content,
        ];
        $res5 = $this->addToCartTool->execute([], $context5);
        $this->assertFalse($res5['success']);
        $this->assertTrue($res5['clarification_required'] ?? false);
        $this->assertEquals('ITEM_SELECTION_REQUIRED', $res5['error']);
        $cart5 = Cart::where('conversation_id', $conv5->id)->first();
        $this->assertTrue(! $cart5 || $cart5->items->isEmpty(), 'Cart must not undergo partial mutation when second item is ambiguous');

        // Scenario 6: Retry same inbound message -> no duplicated cart items (idempotency)
        $res3Retry = $this->addToCartTool->execute($batchArgs3, $context3);
        $this->assertTrue($res3Retry['success']);
        $this->assertTrue($res3Retry['idempotent_replay'] ?? false);
        $this->assertEquals(2, $res3Retry['items_count']);
        $cart3Fresh = Cart::where('conversation_id', $conv3->id)->first();
        $this->assertCount(2, $cart3Fresh->items);
    }
}
