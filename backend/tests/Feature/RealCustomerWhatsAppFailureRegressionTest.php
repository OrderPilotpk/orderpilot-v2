<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\GetCartTool;
use App\Domain\AI\Tools\ProposeItemTool;
use App\Domain\AI\Tools\UpdateCartAddonsTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use Illuminate\Support\Facades\Queue;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RealCustomerWhatsAppFailureRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Conversation $conversation;

    private Customer $customer;

    private MenuCategory $category;

    private MenuItem $biryani;

    private MenuItem $pizza;

    private MenuItemVariant $pizzaSmall;

    private MenuItemVariant $pizzaMedium;

    private MenuItemVariant $pizzaLarge;

    private MenuItem $margarita;

    private RestaurantCartService $cartService;

    private OrderConfirmationGuard $confirmationGuard;

    private DeliveryAddressGrounder $addressGrounder;

    private CustomerChoiceGrounder $choiceGrounder;

    private CatalogFactualValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::create([
            'name' => 'Owner',
            'email' => 'owner_'.Str::random(6).'@example.com',
            'password' => bcrypt('secret'),
        ]);

        $this->business = Business::create([
            'user_id' => $user->id,
            'name' => 'Arab Cuisine',
            'slug' => 'arab-cuisine-'.Str::random(6),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'is_active' => true,
            'metadata' => [
                'features' => ['ai_bot' => true, 'order_placement' => true, 'catalog_browsing' => true],
                'accept_orders_when_closed' => true,
                'delivery_fee' => 150.0,
                'delivery_coverage_mode' => 'global',
                'allow_unlisted_areas' => true,
                'delivery_settings' => [
                    'enabled' => true,
                    'fee' => 150.0,
                ],
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                    'enabled_methods' => [
                        ['code' => 'cod', 'name' => 'Cash on Delivery', 'enabled' => true],
                    ],
                ],
            ],
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'kebad',
            'phone' => '+923110139271',
            'delivery_address' => 'hosue 45/c unit 8',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'status' => 'open',
            'channel' => 'whatsapp',
            'metadata' => [
                'canonical_reply_jid' => '134922136199266@lid',
            ],
        ]);

        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'phone_number' => '923001234567',
            'status' => 'connected',
            'provider' => 'baileys',
        ]);

        $this->category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Main Menu',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // Chicken Biryani: No variants, base price 380
        $this->biryani = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Biryani',
            'price' => 380.0,
            'is_available' => true,
        ]);

        // Fajita Pizza: 3 variants (Small: 550, Medium: 950, Large: 1350)
        $this->pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Fajita Pizza',
            'price' => 550.0,
            'is_available' => true,
        ]);

        $this->pizzaSmall = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'name' => 'Small',
            'price_override' => 550.0,
            'is_available' => true,
        ]);

        $this->pizzaMedium = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'name' => 'Medium',
            'price_override' => 950.0,
            'is_available' => true,
        ]);

        $this->pizzaLarge = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'name' => 'Large',
            'price_override' => 1350.0,
            'is_available' => true,
        ]);

        // Mint Margarita: Standalone item, price 290, 0 variants
        $this->margarita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Mint Margarita',
            'price' => 290.0,
            'is_available' => true,
        ]);

        $this->cartService = app(RestaurantCartService::class);
        $this->confirmationGuard = app(OrderConfirmationGuard::class);
        $this->addressGrounder = app(DeliveryAddressGrounder::class);
        $this->choiceGrounder = app(CustomerChoiceGrounder::class);
        $this->validator = app(CatalogFactualValidator::class);
    }

    /**
     * Test 4: Multi-item add ("2 chicken biryani or 3 fajita piza kro") triggers variant selection
     * and does NOT get wiped by claimsCartAddition as uncommitted mutation.
     */
    public function test_multi_item_add_prompts_for_variant_selection_without_being_wiped(): void
    {
        $inboundMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 chicken biryani or 3 fajita piza kro',
            'status' => 'received',
        ]);

        $addToCartTool = app(AddToCartTool::class);
        $toolResult = $addToCartTool->execute([
            'item_id' => (string) $this->pizza->id,
            'quantity' => 3,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '2 chicken biryani or 3 fajita piza kro',
            'incoming_message_id' => (string) $inboundMsg->id,
        ]);

        $this->assertFalse($toolResult['success']);
        $this->assertTrue($toolResult['clarification_required'] ?? false);
        $this->assertSame('VARIANT_SELECTION_REQUIRED', $toolResult['error']);

        // Check conversation metadata has pending clarification with friendly message
        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? null;
        $this->assertNotNull($pending);
        $this->assertSame('variant_selection', $pending['type']);
        $this->assertStringContainsString('Fajita Pizza', $pending['message']);

        // Verify that clarification prompt text is NOT treated as an uncommitted cart mutation claim
        $clarificationReply = 'Maazrat, Fajita Pizza ke liye size select karna zaroori hai. Aap Small, Medium ya Large mein se konsa size lena chahenge?';
        $claimsAddition = $this->validator->claimsCartAddition($clarificationReply);
        $this->assertFalse($claimsAddition, 'Clarification question should not be flagged as claiming cart addition');
    }

    /**
     * Test 5: Mint Margarita has 0 variants; validator must NOT fabricate size/variant clarification.
     */
    public function test_mint_margarita_with_no_variants_does_not_prompt_for_size(): void
    {
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'target_language' => 'roman_urdu',
        ];

        // Inquiry about price of Mint Margarita
        $inquiryReply = 'Mint Margarita ki price Rs 290 hai.';
        $validation = $this->validator->validate($inquiryReply, '1 mint margarita kitne ki hai?', $context, []);

        $this->assertTrue($validation['is_valid'] || empty(preg_grep('/^pricing_clarification_required:Mint Margarita/', $validation['violations'])));
        $this->assertStringNotContainsString('size/variant batayein', $validation['reply']);
    }

    /**
     * Test 6: OrderConfirmationGuard authoritatively authorizes when prompt message has status 'read'.
     */
    public function test_order_confirmation_guard_authorizes_when_prompt_status_is_read(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->biryani->id, 2);
        $cart->refresh();

        $addressMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'hosue 45/c unit 8 delivery kar do',
            'status' => 'received',
            'created_at' => Carbon::now()->subSeconds(20),
        ]);

        $this->addressGrounder->persistWorkflowAddress(
            $this->conversation,
            'hosue 45/c unit 8',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $addressMsg->id
        );
        $this->conversation->refresh();

        // 1. Prepare checkout
        $snapshot = $this->confirmationGuard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'delivery_address_source_message_id' => (string) $addressMsg->id,
            'payment_method' => 'cod',
            'subtotal' => 760.0,
            'delivery_fee' => 150.0,
            'total' => 910.0,
        ]);

        $this->conversation->refresh();

        // 2. Outbound summary prompt issued, then read by customer (status = 'read')
        $promptMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'business',
            'direction' => 'outbound',
            'content' => 'Order Summary: Total Rs 910. Confirm karne ke liye "Han" bolein.',
            'status' => 'read', // Real WhatsApp read receipt!
            'metadata' => [
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
            'created_at' => Carbon::now()->subSeconds(5),
        ]);

        $this->confirmationGuard->markPromptIssued(
            $this->conversation,
            (string) $promptMessage->id,
            $snapshot['snapshot_id'],
            $promptMessage->created_at
        );

        $this->conversation->refresh();

        // 3. Customer confirms
        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'han krdo',
            'status' => 'received',
            'created_at' => Carbon::now(),
        ]);

        $authorized = $this->confirmationGuard->authorize(
            $this->conversation,
            (string) $confirmMsg->id,
            $cart,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'hosue 45/c unit 8',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
                'notes' => null,
            ]
        );

        $this->assertTrue($authorized, 'OrderConfirmationGuard must authorize when prompt message has status read.');
    }

    /**
     * Test 7: CreateOrderTool creates order OP-xxxx when customer confirms summary with 'read' status.
     */
    public function test_create_order_tool_succeeds_when_prompt_status_is_read(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->biryani->id, 2);
        $cart->refresh();

        $addressMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'hosue 45/c unit 8 delivery kar do',
            'status' => 'received',
            'created_at' => Carbon::now()->subSeconds(20),
        ]);

        $this->addressGrounder->persistWorkflowAddress(
            $this->conversation,
            'hosue 45/c unit 8',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $addressMsg->id
        );
        $this->conversation->refresh();

        $snapshot = $this->confirmationGuard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'delivery_address_source_message_id' => (string) $addressMsg->id,
            'payment_method' => 'cod',
            'subtotal' => 760.0,
            'delivery_fee' => 150.0,
            'total' => 910.0,
        ]);

        $promptMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'business',
            'direction' => 'outbound',
            'content' => 'Order Summary: Total Rs 910. Confirm karein.',
            'status' => 'read',
            'metadata' => [
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
            'created_at' => Carbon::now()->subSeconds(5),
        ]);

        $this->confirmationGuard->markPromptIssued(
            $this->conversation,
            (string) $promptMessage->id,
            $snapshot['snapshot_id'],
            $promptMessage->created_at
        );

        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'han krdo',
            'status' => 'received',
            'created_at' => Carbon::now(),
        ]);

        $createOrderTool = app(CreateOrderTool::class);
        $res = $createOrderTool->execute([
            'checkout_action' => 'confirm',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'payment_method' => 'cod',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'han krdo',
            'incoming_message_id' => (string) $confirmMsg->id,
        ]);

        $this->assertTrue($res['success'] ?? false, 'CreateOrderTool must succeed with read status prompt message. Error: ' . json_encode($res));
        $this->assertNotEmpty($res['order_number'] ?? null);

        // Verify order persisted in database
        $order = RestaurantOrder::where('business_id', $this->business->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals(910.0, (float) $order->total);
        $this->assertSame('hosue 45/c unit 8', $order->delivery_address);
    }

    /**
     * Test 8: Saved address confirmation ("han krdo") grounds saved address when assistant asked.
     */
    public function test_saved_address_grounding_with_affirmative_reply(): void
    {
        // Assistant asked about saved address
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'business',
            'direction' => 'outbound',
            'content' => 'Aap ka saved address "hosue 45/c unit 8" hai. Kya main isi address par delivery confirm kar doon?',
            'status' => 'read',
            'created_at' => Carbon::now()->subSeconds(10),
        ]);

        // Customer responds affirmatively
        $grounding = $this->addressGrounder->ground(
            $this->conversation,
            $this->customer,
            null,
            'han krdo'
        );

        $this->assertTrue($grounding['grounded'], 'Saved address should be grounded when customer affirms prompt');
        $this->assertSame('hosue 45/c unit 8', $grounding['address']);
        $this->assertSame(DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED, $grounding['source']);
    }

    /**
     * Test 9: Saved address grounding with phrase "us pr hi bhej".
     */
    public function test_saved_address_grounding_with_phrase_us_pr_hi(): void
    {
        $grounding = $this->addressGrounder->ground(
            $this->conversation,
            $this->customer,
            null,
            'chuttu tere pas hega us pr hi bhej'
        );

        $this->assertTrue($grounding['grounded']);
        $this->assertSame('hosue 45/c unit 8', $grounding['address']);
        $this->assertSame(DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED, $grounding['source']);
    }

    /**
     * Test 10: Direct add command ("1 chicken biryani krdo") adds directly via AddToCartTool.
     */
    public function test_direct_add_command_adds_directly(): void
    {
        $inboundMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '1 chicken biryani krdo',
            'status' => 'received',
        ]);

        $addToCartTool = app(AddToCartTool::class);
        $res = $addToCartTool->execute([
            'item_id' => (string) $this->biryani->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '1 chicken biryani krdo',
            'incoming_message_id' => (string) $inboundMsg->id,
        ]);

        $this->assertEquals(380.0, (float) $res['subtotal']);
        $this->assertEquals(530.0, (float) $res['total']);

        // ProposeItemTool description does not encourage hijacking
        $proposeTool = app(ProposeItemTool::class);
        $this->assertStringContainsString('Do NOT use this when the customer explicitly asks to add', $proposeTool->getDescription());
    }

    /**
     * Test 11: GetCartTool returns accurate items and subtotal.
     */
    public function test_get_cart_tool_reports_truthful_state(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->biryani->id, 1);
        $this->cartService->addItem($cart, (string) $this->margarita->id, 1);

        $getCartTool = app(GetCartTool::class);
        $res = $getCartTool->execute([], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
        ]);

        $this->assertNotEmpty($res['items'] ?? []);
        $this->assertCount(2, $res['items']);
        $this->assertEquals(670.0, (float) ($res['subtotal'] ?? 0));
    }

    /**
     * Test 12: Sanitizer converts technical variant message to friendly customer prompt.
     */
    public function test_sanitizer_preserves_variant_selection_message(): void
    {
        $rawMsg = "'Fajita Pizza' has multiple sizes/variants (Small, Medium, Large). Please ask customer which variant they prefer before adding to cart. (Quantity: 3).";
        $sanitized = $this->validator->sanitizeCustomerFacingToolMessage($rawMsg, 'roman_urdu');

        $this->assertStringContainsString('Fajita Pizza', $sanitized);
        $this->assertStringContainsString('Small, Medium, Large', $sanitized);
        $this->assertStringNotContainsString('Is waqt item add nahi ho saka', $sanitized);
    }

    /**
     * Test 13: Order confirmation idempotent replay does NOT create duplicate orders.
     */
    public function test_order_confirmation_replay_does_not_duplicate(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->biryani->id, 1);
        $cart->refresh();

        $addressMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'hosue 45/c unit 8 delivery kar do',
            'status' => 'received',
            'created_at' => Carbon::now()->subSeconds(20),
        ]);

        $this->addressGrounder->persistWorkflowAddress(
            $this->conversation,
            'hosue 45/c unit 8',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $addressMsg->id
        );
        $this->conversation->refresh();

        $snapshot = $this->confirmationGuard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'delivery_address_source_message_id' => (string) $addressMsg->id,
            'payment_method' => 'cod',
            'subtotal' => 380.0,
            'delivery_fee' => 150.0,
            'total' => 530.0,
        ]);

        $promptMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'business',
            'direction' => 'outbound',
            'content' => 'Order Summary Rs 530. Confirm karein.',
            'status' => 'read',
            'metadata' => [
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
            'created_at' => Carbon::now()->subSeconds(5),
        ]);

        $this->confirmationGuard->markPromptIssued(
            $this->conversation,
            (string) $promptMessage->id,
            $snapshot['snapshot_id'],
            $promptMessage->created_at
        );

        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'han confirm krdo',
            'status' => 'received',
            'created_at' => Carbon::now(),
        ]);

        $tool = app(CreateOrderTool::class);
        $res1 = $tool->execute([
            'checkout_action' => 'confirm',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'payment_method' => 'cod',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'han confirm krdo',
            'incoming_message_id' => (string) $confirmMsg->id,
        ]);

        $this->assertTrue($res1['success'] ?? false, 'First order confirmation must succeed. Error: ' . json_encode($res1));

        // Replay with identical message
        $res2 = $tool->execute([
            'checkout_action' => 'confirm',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'payment_method' => 'cod',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'han confirm krdo',
            'incoming_message_id' => (string) $confirmMsg->id,
        ]);

        $this->assertTrue($res2['success'] ?? false, 'Replay order confirmation must succeed. Error: ' . json_encode($res2));

        // Exact 1 order exists in database
        $orderCount = RestaurantOrder::where('business_id', $this->business->id)->count();
        $this->assertSame(1, $orderCount, 'Replay must never create duplicate orders');
    }

    /**
     * Test 14: Standalone drink addition ('or 1 mint margarita bhi add kro') converted into standalone cart item.
     */
    public function test_standalone_drink_converted_to_standalone_cart_item_in_update_cart_addons_tool(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->pizza->id, 1, (string) $this->pizzaLarge->id);
        $cart->refresh();

        $tool = app(UpdateCartAddonsTool::class);
        $result = $tool->execute([
            'add_ons' => [
                ['name' => 'Mint Margarita', 'quantity' => 1],
            ],
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'or 1 mint margarita bhi add kro',
        ]);

        $this->assertTrue($result['success'] ?? false);
        $this->assertTrue($result['converted_to_standalone'] ?? false);
        $this->assertSame('Mint Margarita', $result['item_added']['name'] ?? '');
        $this->assertSame(1, $result['item_added']['quantity'] ?? 0);
        $this->assertSame(290.0, $result['item_added']['unit_price'] ?? 0.0);
        $this->assertStringContainsString('1x Mint Margarita note kar liya hai!', $result['message'] ?? '');

        // Assert persisted database state
        $cart->refresh();
        $this->assertCount(2, $cart->items);

        $pizzaItem = $cart->items->firstWhere('menu_item_id', $this->pizza->id);
        $this->assertNotNull($pizzaItem);
        $this->assertSame(1, (int) $pizzaItem->quantity);
        $this->assertEquals(1350.0, (float) $pizzaItem->unit_price);
        $this->assertEquals(1350.0, (float) $pizzaItem->line_total);

        $drinkItem = $cart->items->firstWhere('menu_item_id', $this->margarita->id);
        $this->assertNotNull($drinkItem);
        $this->assertSame(1, (int) $drinkItem->quantity);
        $this->assertEquals(290.0, (float) $drinkItem->unit_price);
        $this->assertEquals(290.0, (float) $drinkItem->line_total);

        $this->assertEquals(1640.0, (float) $cart->subtotal);
    }

    /**
     * Cart facts are supplied by the tool; the bot owns the wording of its reply.
     */
    public function test_get_cart_supplies_distinct_unit_prices_subtotal_and_total(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->pizza->id, 3, (string) $this->pizzaLarge->id);
        $this->cartService->addItem($cart, (string) $this->biryani->id, 2);
        $cart->refresh();

        $result = app(GetCartTool::class)->execute([], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
        ]);

        $pizza = collect($result['items'])->firstWhere('menu_item_id', $this->pizza->id);
        $biryani = collect($result['items'])->firstWhere('menu_item_id', $this->biryani->id);
        $this->assertSame('Large', $pizza['variant']);
        $this->assertSame(3, $pizza['quantity']);
        $this->assertSame(1350.0, $pizza['unit_price']);
        $this->assertSame(4050.0, $pizza['line_total']);
        $this->assertSame(2, $biryani['quantity']);
        $this->assertSame(380.0, $biryani['unit_price']);
        $this->assertSame(760.0, $biryani['line_total']);
        $this->assertSame(4810.0, $result['subtotal']);
        $this->assertSame(150.0, $result['delivery_fee']);
        $this->assertSame(4960.0, $result['total']);
    }

    /**
     * Test 16: Checkout summary prompt canonicalizes subtotal, delivery fee, and total against authoritative snapshot.
     */
    public function test_checkout_summary_prompt_canonicalizes_subtotal_and_fee(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->biryani->id, 2);
        $cart->refresh();

        $addressMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'hosue 45/c unit 8 delivery kar do',
            'status' => 'received',
            'created_at' => Carbon::now()->subSeconds(20),
        ]);

        $this->addressGrounder->persistWorkflowAddress(
            $this->conversation,
            'hosue 45/c unit 8',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $addressMsg->id
        );
        $this->conversation->refresh();

        $snapshot = $this->confirmationGuard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'delivery_address_source_message_id' => (string) $addressMsg->id,
            'payment_method' => 'cod',
            'subtotal' => 760.0,
            'delivery_fee' => 150.0,
            'total' => 910.0,
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $addressMsg->id);
        $reflection = new \ReflectionClass($job);
        $method = $reflection->getMethod('dispatchCheckoutSummaryPrompt');
        $method->setAccessible(true);

        // LLM hallucinated subtotal to equal total
        $hallucinatedReply = "Order Summary:\nSubtotal: Rs 910\nDelivery Fee: Rs 150\nTotal: Rs 910\nConfirm karein?";
        $msg = $method->invoke($job, $this->conversation, $hallucinatedReply, $snapshot['snapshot_id']);

        $this->assertNotNull($msg);
        $this->assertStringContainsString('2x Chicken Biryani @ Rs 380 = Rs 760', $msg->content);
        $this->assertStringContainsString('Subtotal: Rs 760', $msg->content);
        $this->assertStringContainsString('Delivery Fee: Rs 150', $msg->content);
        $this->assertStringContainsString('Delivery Address: hosue 45/c unit 8', $msg->content);
        $this->assertStringContainsString('Payment Method: COD', $msg->content);
        $this->assertStringContainsString('Total Bill: Rs 910', $msg->content);
    }

    /**
     * Greetings are routed to the conversational engine on every turn.
     */
    public function test_repeated_greeting_reaches_chatbot_engine(): void
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->exactly(2))->method('respond')
            ->willReturnOnConsecutiveCalls(
                ['success' => true, 'reply' => 'Hello from Arab Cuisine! How can I help?', 'intent' => 'greeting', 'used_tools' => [], 'tool_traces' => []],
                ['success' => true, 'reply' => 'Hello again! How can I help?', 'intent' => 'greeting', 'used_tools' => [], 'tool_traces' => []],
            );
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hi',
            'status' => 'received',
        ]);

        $job1 = new ProcessConversationMessage($this->conversation->id, $msg1->id);
        $job1->handle($engine);

        $reply1 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($reply1);
        $this->assertSame('Hello from Arab Cuisine! How can I help?', $reply1->content);

        // Second greeting in same session
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hello',
            'status' => 'received',
        ]);
        $msg2->created_at = $msg1->created_at->copy()->addSecond();
        $msg2->saveQuietly();

        $job2 = new ProcessConversationMessage($this->conversation->id, $msg2->id);
        $job2->handle($engine);

        $reply2 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('id', '!=', $reply1->id)
            ->first();

        $this->assertNotNull($reply2);
        $this->assertSame('Hello again! How can I help?', $reply2->content);
    }

    /**
     * Test 18: Slash commands remain deterministic; natural-language reset goes to the bot.
     */
    public function test_slash_reset_commands_only(): void
    {
        $this->assertTrue(ConversationSessionManager::isResetCommand('/reste'));
        $this->assertFalse(ConversationSessionManager::isResetCommand('reste'));
        $this->assertFalse(ConversationSessionManager::isResetCommand('reset cart'));
        $this->assertFalse(ConversationSessionManager::isResetCommand('clear cart'));
        $this->assertTrue(ConversationSessionManager::isResetCommand('/resetcart'));
        $this->assertTrue(ConversationSessionManager::isResetCommand('/clearcart'));

        // Substrings must still NOT trigger reset
        $this->assertFalse(ConversationSessionManager::isResetCommand('prestigious'));
        $this->assertFalse(ConversationSessionManager::isResetCommand('resetting now'));
    }

    /**
     * Test 20: Explicit 'menu' requests send a genuine WhatsApp image/media message, never Base64 text beginning /9j/.
     */
    public function test_explicit_menu_request_dispatches_genuine_media_image_never_base64_text(): void
    {
        $flyerPath = 'flyers/arab_cuisine_menu.jpg';
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], [
                'menu_flyer_images' => [
                    [
                        'id' => 'flyer-1',
                        'name' => 'arab_cuisine_menu.jpg',
                        'file_path' => $flyerPath,
                        'mime_type' => 'image/jpeg',
                        'storage_disk' => 'public',
                        'url' => 'http://127.0.0.1:8000/storage/'.$flyerPath,
                    ],
                ],
            ]),
        ]);

        Queue::fake([SendWhatsAppMessage::class]);

        $inboundMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'menu',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $inboundMsg->id);
        $reflection = new \ReflectionClass($job);
        $flyerMethod = $reflection->getMethod('dispatchFlyerMedia');
        $flyerMethod->setAccessible(true);
        $flyers = $this->business->metadata['menu_flyer_images'];
        $flyerMethod->invoke($job, $this->conversation, $flyers, (string) $inboundMsg->id);

        $outboundMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('message_type', 'image')
            ->latest('id')
            ->first();

        $this->assertNotNull($outboundMsg);
        $this->assertSame('image', $outboundMsg->message_type);
        $this->assertSame('[Menu flyer image]', $outboundMsg->content);
        $this->assertStringStartsNotWith('/9j/', $outboundMsg->content);

        Queue::assertPushed(SendWhatsAppMessage::class, function ($job) {
            return $job->content === '' &&
                ! empty($job->options['media_url']) &&
                $job->options['media_type'] === 'image';
        });
    }

    public function test_menu_media_follows_tool_decision_instead_of_message_keywords(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $flyer = [
            'id' => 'flyer-1',
            'name' => 'menu.jpg',
            'file_path' => 'flyers/menu.jpg',
            'mime_type' => 'image/jpeg',
            'storage_disk' => 'public',
            'url' => 'http://127.0.0.1:8000/storage/flyers/menu.jpg',
        ];
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->exactly(2))->method('respond')
            ->willReturnOnConsecutiveCalls(
                ['success' => true, 'reply' => 'Here are the options.', 'intent' => 'catalog_query', 'used_tools' => ['Browse_Catalog'], 'tool_traces' => [[
                    'tool' => 'Browse_Catalog',
                    'args' => ['send_menu_flyers' => true],
                    'result' => ['has_flyer_images' => true, 'flyer_images' => [$flyer]],
                ]]],
                ['success' => true, 'reply' => 'I recommend the biryani.', 'intent' => 'catalog_query', 'used_tools' => ['Browse_Catalog'], 'tool_traces' => [[
                    'tool' => 'Browse_Catalog',
                    'args' => ['send_menu_flyers' => false],
                    'result' => ['has_flyer_images' => true, 'flyer_images' => [$flyer]],
                ]]],
            );

        foreach (['Please show me the full selection', 'menu me kya recommend karenge?'] as $text) {
            $message = Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $this->conversation->id,
                'sender_type' => 'customer',
                'direction' => 'inbound',
                'content' => $text,
                'status' => 'received',
            ]);
            (new ProcessConversationMessage($this->conversation->id, $message->id))->handle($engine);
        }

        $media = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('message_type', 'image')
            ->get();
        $this->assertCount(1, $media);
        $this->assertSame('flyer-1', $media->first()->metadata['flyer_id']);
    }

    /**
     * Test 21: Authoritative inbound deduplication preserves distinct repeated customer orders with distinct message IDs.
     */
    public function test_authoritative_inbound_deduplication_preserves_distinct_repeated_orders(): void
    {
        $inboundMsg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '1 chicken biryani krdo',
            'status' => 'received',
            'created_at' => Carbon::now()->subSeconds(2),
        ]);

        $inboundMsg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '1 chicken biryani krdo',
            'status' => 'received',
            'created_at' => Carbon::now(),
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $inboundMsg1->id);
        $reflection = new \ReflectionClass($job);
        $method = $reflection->getMethod('sendDeterministicReply');
        $method->setAccessible(true);

        $method->invoke($job, $this->conversation, '1x Chicken Biryani added', [
            'source_message_id' => (string) $inboundMsg1->id,
        ]);
        $this->assertSame(1, Message::where('conversation_id', $this->conversation->id)->where('direction', 'outbound')->count());

        // A second distinct inbound message with identical text must NOT be suppressed
        $method->invoke($job, $this->conversation, '1x Chicken Biryani added', [
            'source_message_id' => (string) $inboundMsg2->id,
        ]);
        $this->assertSame(2, Message::where('conversation_id', $this->conversation->id)->where('direction', 'outbound')->count(), 'Distinct inbound message ID must never be suppressed merely because text matches');

        // But a duplicate send for the SAME source_message_id MUST be suppressed
        $method->invoke($job, $this->conversation, '1x Chicken Biryani added', [
            'source_message_id' => (string) $inboundMsg1->id,
        ]);
        $this->assertSame(2, Message::where('conversation_id', $this->conversation->id)->where('direction', 'outbound')->count(), 'Duplicate send for already-responded source_message_id must be suppressed');
    }

    /**
     * Test 22: Customer confirmation on a summary prompt with 'read' status completes fresh checkout and persists exactly 1 order.
     */
    public function test_customer_confirmation_on_read_summary_prompt_persists_exactly_one_order(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->biryani->id, 2);
        $cart->refresh();

        $addressMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'hosue 45/c unit 8 delivery kar do',
            'status' => 'received',
            'created_at' => Carbon::now()->subSeconds(20),
        ]);

        $this->addressGrounder->persistWorkflowAddress(
            $this->conversation,
            'hosue 45/c unit 8',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $addressMsg->id
        );
        $this->conversation->refresh();

        $snapshot = $this->confirmationGuard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'delivery_address_source_message_id' => (string) $addressMsg->id,
            'payment_method' => 'cod',
            'subtotal' => 760.0,
            'delivery_fee' => 150.0,
            'total' => 910.0,
        ]);

        // Outbound summary prompt marked as 'read' by customer WhatsApp client
        $summaryPromptMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => (string) Str::uuid(),
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => "Order Summary:\n2x Chicken Biryani @ Rs 380 = Rs 760\nSubtotal: Rs 760\nDelivery Fee: Rs 150\nTotal Bill: Rs 910\nKya main aap ka order confirm kar doon?",
            'status' => 'read',
            'created_at' => Carbon::now()->subSeconds(10),
            'metadata' => [
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
                'is_checkout_summary' => true,
            ],
        ]);

        $this->confirmationGuard->markPromptIssued(
            $this->conversation,
            (string) $summaryPromptMsg->id,
            $snapshot['snapshot_id']
        );
        $this->conversation->refresh();

        // Customer sends affirmative confirmation
        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'han confirm krdo',
            'status' => 'received',
            'created_at' => Carbon::now(),
        ]);

        $tool = app(CreateOrderTool::class);
        $res = $tool->execute([
            'checkout_action' => 'confirm',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'hosue 45/c unit 8',
            'payment_method' => 'cod',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'han confirm krdo',
            'incoming_message_id' => (string) $confirmMsg->id,
        ]);

        $this->assertTrue($res['success'] ?? false, 'Order confirmation on read prompt must succeed. Error: '.json_encode($res));

        $orders = RestaurantOrder::where('business_id', $this->business->id)->get();
        $this->assertCount(1, $orders);

        $order = $orders->first();
        $this->assertSame('new', $order->status);
        $this->assertEquals(760.0, (float) $order->subtotal);
        $this->assertEquals(150.0, (float) $order->delivery_fee);
        $this->assertEquals(910.0, (float) $order->total);
        $this->assertSame('hosue 45/c unit 8', $order->delivery_address);
        $this->assertSame('cod', $order->payment_method);
    }

    /**
     * Test 23: Complete 16-unit order with variant clarification, address grounding,
     * colloquial Urdu confirmation ("han krdo"), and replay idempotency protection.
     */
    public function test_16_unit_multi_item_order_with_variant_clarification_and_colloquial_confirmation(): void
    {
        // 1. Setup Arab Cuisine menu items
        $zinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Double Zinger Burger',
            'price' => 950.0,
            'is_available' => true,
        ]);

        $crispyZinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Crispy Zinger Fillet',
            'price' => 750.0,
            'is_available' => true,
        ]);

        $beefBurger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Gourmet Beef Burger',
            'price' => 850.0,
            'is_available' => true,
        ]);

        $tikkaPizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 550.0,
            'is_available' => true,
        ]);

        $pizzaS = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $tikkaPizza->id,
            'name' => 'Small',
            'price_override' => 850.0,
            'is_available' => true,
        ]);

        $pizzaM = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $tikkaPizza->id,
            'name' => 'Medium',
            'price_override' => 1050.0,
            'is_available' => true,
        ]);

        $pizzaL = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $tikkaPizza->id,
            'name' => 'Large',
            'price_override' => 1250.0,
            'is_available' => true,
        ]);

        $cheesyFries = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Cheesy Loaded Fries',
            'price' => 490.0,
            'is_available' => true,
        ]);

        $masalaFries = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Masala Fries',
            'price' => 250.0,
            'is_available' => true,
            'metadata' => ['aliases' => ['fries']],
        ]);

        $malaiBoti = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chicken Malai Boti',
            'price' => 790.0,
            'is_available' => true,
        ]);

        $shake = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Chocolate Shake',
            'price' => 450.0,
            'is_available' => true,
        ]);

        $orderText = '2 zinger burger 3 beef burger 3 tikka pizza 2 cheesy fries 1 malai boti or 5 logo k liye chocolate shake krod';

        // TURN 1: Inbound 16-unit order
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => $orderText,
            'status' => 'received',
        ]);

        $addToCartTool = app(AddToCartTool::class);
        $turn1Res = $addToCartTool->execute([], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => $orderText,
            'incoming_message_id' => (string) $msg1->id,
        ]);

        $this->assertFalse($turn1Res['success']);
        $this->assertTrue($turn1Res['clarification_required'] ?? false);
        $this->assertSame('VARIANT_SELECTION_REQUIRED', $turn1Res['error'] ?? null);
        $this->assertSame('Chicken Tikka Pizza', $turn1Res['item_name'] ?? null);
        $this->assertSame(3, $turn1Res['quantity'] ?? null);

        $this->conversation->refresh();
        $pending = $this->conversation->metadata['pending_clarification'] ?? [];
        $this->assertSame('variant_selection', $pending['type'] ?? null);
        $this->assertSame((string) $tikkaPizza->id, $pending['menu_item_id'] ?? null);

        $plan = $this->conversation->metadata['pending_order_plan'] ?? [];
        $this->assertNotEmpty($plan['intents'] ?? []);
        $intents = collect($plan['intents']);
        $this->assertCount(6, $intents);
        $this->assertTrue($intents->contains(fn ($i) => ($i['item_name'] ?? '') === 'Double Zinger Burger' && ($i['quantity'] ?? 0) === 2));
        $this->assertTrue($intents->contains(fn ($i) => ($i['item_name'] ?? '') === 'Gourmet Beef Burger' && ($i['quantity'] ?? 0) === 3));
        $this->assertTrue($intents->contains(fn ($i) => ($i['item_name'] ?? '') === 'Cheesy Loaded Fries' && ($i['quantity'] ?? 0) === 2));
        $this->assertTrue($intents->contains(fn ($i) => ($i['item_name'] ?? '') === 'Chicken Malai Boti' && ($i['quantity'] ?? 0) === 1));
        $this->assertTrue($intents->contains(fn ($i) => ($i['item_name'] ?? '') === 'Chocolate Shake' && ($i['quantity'] ?? 0) === 5));

        // TURN 2: Customer specifies variant "large"
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'large',
            'status' => 'received',
        ]);

        Queue::fake([SendWhatsAppMessage::class]);
        $job2 = new ProcessConversationMessage($this->conversation->id, $msg2->id);
        $job2->handle(
            app(\App\Domain\AI\Services\NativeChatbotEngine::class),
            app(\App\Domain\AI\Services\ConversationSessionManager::class),
            app(OrderConfirmationGuard::class),
            app(CustomerChoiceGrounder::class),
            app(CatalogFactualValidator::class)
        );

        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $cart->refresh();
        $this->assertCount(6, $cart->items);
        $totalUnits = $cart->items->sum('quantity');
        $this->assertSame(16, $totalUnits, 'Cart must contain exactly 16 units across 6 items');
        $this->assertEquals(12220.0, (float) $cart->subtotal);

        // TURN 3: Customer provides address
        $msg3 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'house 678/c unit 5 latifabad',
            'status' => 'received',
        ]);

        $this->addressGrounder->persistWorkflowAddress(
            $this->conversation,
            'house 678/c unit 5 latifabad',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $msg3->id
        );
        $this->conversation->refresh();

        // TURN 4: Order checkout preparation via CreateOrderTool
        $msg4 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'g cod',
            'status' => 'received',
        ]);

        $orderTool = app(CreateOrderTool::class);
        $prepRes = $orderTool->execute([
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'delivery_address' => 'house 678/c unit 5 latifabad',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'g cod',
            'incoming_message_id' => (string) $msg4->id,
        ]);

        $this->assertFalse($prepRes['success']);
        $this->assertTrue($prepRes['confirmation_required'] ?? false);
        $this->assertSame('FINAL_CONFIRMATION_REQUIRED', $prepRes['error'] ?? null);
        $this->assertEquals(12220.0, (float) $prepRes['subtotal']);
        $this->assertEquals(150.0, (float) $prepRes['delivery_fee']);
        $this->assertEquals(12370.0, (float) $prepRes['total']);

        $outboundMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => $prepRes['prompt'] ?? 'Checkout summary',
            'message_type' => 'text',
            'status' => 'delivered',
            'metadata' => [
                'checkout_summary_snapshot_id' => $prepRes['snapshot_id'] ?? null,
            ],
        ]);

        $this->confirmationGuard->markPromptIssued(
            $this->conversation,
            (string) $outboundMsg->id,
            $prepRes['snapshot_id']
        );
        $this->conversation->refresh();

        // TURN 5: Customer confirms with colloquial confirmation ("han krdo")
        $msg5 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'han krdo',
            'status' => 'received',
            'created_at' => Carbon::now()->addSeconds(1),
        ]);

        $confirmRes = $orderTool->execute([
            'checkout_action' => 'confirm',
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'delivery_address' => 'house 678/c unit 5 latifabad',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'han krdo',
            'incoming_message_id' => (string) $msg5->id,
        ]);

        $this->assertTrue($confirmRes['success'] ?? false, 'Order confirmation must succeed. Error: '.json_encode($confirmRes));
        $this->assertNotNull($confirmRes['order_number'] ?? null);
        $this->assertEquals(12370.0, (float) $confirmRes['total']);
        $this->assertSame(6, $confirmRes['items_count']);

        $orders = RestaurantOrder::where('business_id', $this->business->id)->with('items')->get();
        // Since test setUp may have had previous orders or not, check latest
        $placedOrder = $orders->last();
        $this->assertNotNull($placedOrder);
        $this->assertSame(16, (int) $placedOrder->items->sum('quantity'), 'Placed order must have exactly 16 units');
        $this->assertEquals(12220.0, (float) $placedOrder->subtotal);
        $this->assertEquals(150.0, (float) $placedOrder->delivery_fee);
        $this->assertEquals(12370.0, (float) $placedOrder->total);

        // TURN 6: Replay confirmation ("han kro") must not create a duplicate order
        $initialOrderCount = $orders->count();
        $msg6 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'han kro',
            'status' => 'received',
            'created_at' => Carbon::now()->addSeconds(2),
        ]);

        $replayRes = $orderTool->execute([
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'delivery_address' => 'house 678/c unit 5 latifabad',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'han kro',
            'incoming_message_id' => (string) $msg6->id,
        ]);

        $ordersAfterReplay = RestaurantOrder::where('business_id', $this->business->id)->count();
        $this->assertSame($initialOrderCount, $ordersAfterReplay, 'Order count must remain unchanged after duplicate confirmation');
    }

    /**
     * Test 24: CatalogFactualValidator rejects false cart addition claims even when closing sentence is a question.
     */
    public function test_catalog_factual_validator_rejects_hallucinated_add_to_cart_even_with_polite_closing_question(): void
    {
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'target_language' => 'roman_urdu',
        ];

        $reply = 'Aap ke cart me 3 Large Chicken Tikka Pizza add kar diye hain. Total 16 items cart me hain. Kya aap ko kuch aur bhi chahiye?';
        $claimsAddition = $this->validator->claimsCartAddition($reply);
        $this->assertTrue($claimsAddition, 'Cart addition statement should be recognized even when reply ends with a polite closing question');

        $toolTraces = [
            [
                'tool' => 'Add_To_Cart',
                'result' => [
                    'success' => false,
                    'clarification_required' => true,
                    'error' => 'VARIANT_SELECTION_REQUIRED',
                    'message' => 'Chicken Tikka Pizza has multiple sizes/variants (Small, Medium, Large).',
                ],
            ],
        ];

        $validation = $this->validator->validate($reply, '3 tikka pizza add krdo', $context, $toolTraces);
        $this->assertFalse($validation['is_valid'], 'Validator must reject false cart addition claim when tool returned clarification_required');
        $this->assertContains('uncommitted_cart_mutation_claimed_as_success', $validation['violations']);
        $this->assertStringContainsString('Chicken Tikka Pizza', $validation['reply']);
        $this->assertStringContainsString('sizes/variants', $validation['reply']);
    }

    /**
     * Test 25: OrderConfirmationGuard accepts colloquial affirmations ("kro", "han kro", "confirm kr order", "g krdo").
     */
    public function test_order_confirmation_guard_accepts_colloquial_affirmations_and_compound_phrases(): void
    {
        $colloquialAffirmations = [
            'kro',
            'han kro',
            'haan kro',
            'confirm kro',
            'confirm kr order',
            'order confirm kro',
            'confirm kr do',
            'g krdo',
            'g kardo',
            'g kro',
            'ji krdo',
            'bhai msla kia h.... confirm kr order',
            'han bilkul confirm krdo',
        ];

        foreach ($colloquialAffirmations as $phrase) {
            $this->assertTrue(
                $this->confirmationGuard->isExplicitConfirmation($phrase),
                "Phrase '{$phrase}' should be recognized as explicit confirmation"
            );
        }
    }

    /**
     * Test 26: Cheesy fries cleanly resolves to Cheesy Loaded Fries without false ambiguity against Masala Fries.
     */
    public function test_cheesy_fries_resolves_to_cheesy_loaded_fries_without_masala_fries_ambiguity(): void
    {
        $cheesy = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Cheesy Loaded Fries',
            'price' => 490.0,
            'is_available' => true,
        ]);

        $masala = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Masala Fries',
            'price' => 250.0,
            'is_available' => true,
            'metadata' => ['aliases' => ['fries']],
        ]);

        $items = MenuItem::where('business_id', $this->business->id)->get();
        $result = $this->choiceGrounder->matchPhraseToMenuItems($items, 'cheesy fries');
        $this->assertSame('resolved', $result['status'], 'Cheesy fries should resolve unambiguously');
        $this->assertSame((string) $cheesy->id, (string) $result['item']->id);
    }
}
