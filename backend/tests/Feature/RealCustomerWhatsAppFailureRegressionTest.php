<?php

namespace Tests\Feature;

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
     * Test 1: Menu questions ("is menu ki sbse achi dish konsi h?") must NOT be intercepted as static menu requests.
     */
    public function test_menu_question_is_not_intercepted_by_static_menu_flyer(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'is menu ki sbse achi dish konsi h?',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $message->id);
        $reflection = new \ReflectionClass($job);
        $method = $reflection->getMethod('isExplicitMenuRequest');
        $method->setAccessible(true);

        $result = $method->invoke($job, $message, $message->content);
        $this->assertFalse($result, 'Menu recommendation question should not be intercepted as a static menu request');
    }

    /**
     * Test 2: Item count question ("menu me kitne item hein?") must NOT be intercepted as static menu requests.
     */
    public function test_menu_item_count_question_is_not_intercepted_by_static_menu_flyer(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'menu me kitne item hein?',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $message->id);
        $reflection = new \ReflectionClass($job);
        $method = $reflection->getMethod('isExplicitMenuRequest');
        $method->setAccessible(true);

        $result = $method->invoke($job, $message, $message->content);
        $this->assertFalse($result, 'Item count question should not be intercepted as a static menu request');
    }

    /**
     * Test 3: Explicit menu request ("menu", "send menu", "rate list") MUST be identified as explicit menu request.
     */
    public function test_explicit_menu_commands_are_recognized(): void
    {
        $job = new ProcessConversationMessage($this->conversation->id, 'dummy');
        $reflection = new \ReflectionClass($job);
        $method = $reflection->getMethod('isExplicitMenuRequest');
        $method->setAccessible(true);

        foreach (['menu', 'send menu', 'rate list', 'flyer', 'show menu'] as $cmd) {
            $msg = Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $this->conversation->id,
                'sender_type' => 'customer',
                'direction' => 'inbound',
                'content' => $cmd,
                'status' => 'received',
            ]);

            $result = $method->invoke($job, $msg, $cmd);
            $this->assertTrue($result, "Command '{$cmd}' should be recognized as explicit menu request");
        }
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
     * Test 15: Cart read query formatting provides distinct DB-backed unit prices, variants, subtotal, and total.
     */
    public function test_cart_read_formatting_contains_distinct_unit_prices_subtotal_and_total(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, (string) $this->pizza->id, 3, (string) $this->pizzaLarge->id);
        $this->cartService->addItem($cart, (string) $this->biryani->id, 2);
        $cart->refresh();

        $inboundMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'cart me kya h?',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $inboundMsg->id);
        app()->call([$job, 'handle']);

        $reply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($reply);
        $content = $reply->content;
        $this->assertStringContainsString('3x Fajita Pizza (Large) @ Rs 1,350 = Rs 4,050', $content);
        $this->assertStringContainsString('2x Chicken Biryani @ Rs 380 = Rs 760', $content);
        $this->assertStringContainsString('Subtotal: Rs 4,810', $content);
        $this->assertStringContainsString('Delivery Fee: Rs 150', $content);
        $this->assertStringContainsString('Total: Rs 4,960', $content);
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
     * Test 17: Repeated greeting in active session returns natural follow-up without duplicate brand intro.
     */
    public function test_repeated_greeting_suppresses_duplicate_brand_intro(): void
    {
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hi',
            'status' => 'received',
        ]);

        $job1 = new ProcessConversationMessage($this->conversation->id, $msg1->id);
        app()->call([$job1, 'handle']);

        $reply1 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($reply1);
        $this->assertStringContainsString('Arab Cuisine se khidmat mein hazir hain', $reply1->content);

        // Second greeting in same session
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'Hello',
            'status' => 'received',
        ]);

        $job2 = new ProcessConversationMessage($this->conversation->id, $msg2->id);
        app()->call([$job2, 'handle']);

        $reply2 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('id', '!=', $reply1->id)
            ->first();

        $this->assertNotNull($reply2);
        $this->assertStringContainsString('Ji kahiye, main aap ki kya madad kar sakta hoon?', $reply2->content);
        $this->assertStringNotContainsString('Arab Cuisine se khidmat mein hazir hain', $reply2->content);
    }

    /**
     * Test 18: Customer typo /reste and cart-specific reset commands trigger deterministic session reset.
     */
    public function test_reste_typo_and_cart_clear_trigger_reset(): void
    {
        $this->assertTrue(ConversationSessionManager::isResetCommand('/reste'));
        $this->assertTrue(ConversationSessionManager::isResetCommand('reste'));
        $this->assertTrue(ConversationSessionManager::isResetCommand('reset cart'));
        $this->assertTrue(ConversationSessionManager::isResetCommand('clear cart'));
        $this->assertTrue(ConversationSessionManager::isResetCommand('/resetcart'));
        $this->assertTrue(ConversationSessionManager::isResetCommand('/clearcart'));

        // Substrings must still NOT trigger reset
        $this->assertFalse(ConversationSessionManager::isResetCommand('prestigious'));
        $this->assertFalse(ConversationSessionManager::isResetCommand('resetting now'));
    }

    /**
     * Test 19: Menu flyer media is suppressed during item addition or non-menu turns.
     */
    public function test_menu_flyer_media_suppressed_when_item_added(): void
    {
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 chicken biryani add krdo',
            'status' => 'received',
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $reflection = new \ReflectionClass($job);

        // Verify that hasCartMutationIntent correctly identifies addition intent
        $mutationMethod = $reflection->getMethod('hasCartMutationIntent');
        $mutationMethod->setAccessible(true);
        $this->assertTrue($mutationMethod->invoke($job, '2 chicken biryani add krdo'));

        // Verify that isExplicitMenuRequest returns false for item addition
        $menuMethod = $reflection->getMethod('isExplicitMenuRequest');
        $menuMethod->setAccessible(true);
        $this->assertFalse($menuMethod->invoke($job, $msg, '2 chicken biryani add krdo'));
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
        $menuMethod = $reflection->getMethod('isExplicitMenuRequest');
        $menuMethod->setAccessible(true);
        $this->assertTrue($menuMethod->invoke($job, $inboundMsg, 'menu'));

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
}
