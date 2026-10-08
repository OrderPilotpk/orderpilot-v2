<?php

namespace Tests\Feature;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BotTransactionalSafetyPhase1Test extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Conversation $conversation;
    private Customer $customer;
    private MenuItem $item;
    private RestaurantCartService $cartService;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::create([
            'name' => 'Owner User',
            'email' => 'owner_'.Str::random(6).'@example.com',
            'password' => bcrypt('password'),
        ]);

        $this->business = Business::create([
            'user_id' => $user->id,
            'name' => 'Test Restaurant',
            'slug' => 'test-restaurant-'.Str::random(6),
            'type' => 'restaurant',
            'is_active' => true,
            'metadata' => [
                'ai_enabled' => true,
                'accept_orders_when_closed' => true,
                'delivery_fee' => 100,
                'pickup_enabled' => true,
                'fulfillment_types' => ['delivery', 'pickup'],
                'payment_settings' => [
                    'cod_enabled' => true,
                    'easypaisa' => ['enabled' => true, 'account_title' => 'Test Store', 'account_number' => '03001234567'],
                    'jazzcash' => ['enabled' => true, 'account_title' => 'Test Store', 'account_number' => '03007654321'],
                    'bank_transfer' => ['enabled' => true, 'bank_name' => 'HBL', 'account_title' => 'Test Store', 'account_number' => '1234567890'],
                ],
            ],
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Test Customer',
            'phone' => '+923001112233',
            'delivery_address' => 'House 42, Block B, Qasimabad',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'handling_mode' => 'ai',
            'metadata' => [],
        ]);

        $this->item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Zinger Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $this->cartService = app(RestaurantCartService::class);
    }

    private function createCustomerMessage(
        string $content,
        ?Conversation $conversation = null,
        ?Business $business = null,
        string $direction = 'inbound',
        string $senderType = 'customer',
        ?Carbon $createdAt = null
    ): Message {
        $conv = $conversation ?? $this->conversation;
        $biz = $business ?? $this->business;

        return Message::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => $direction,
            'sender_type' => $senderType,
            'message_type' => 'text',
            'content' => $content,
            'created_at' => $createdAt ?? now(),
        ]);
    }

    private function createActiveCartWithItem(): Cart
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, $this->item->id, 1);

        return $cart->fresh();
    }

    /**
     * Requirement 8.1: Arbitrary UUID cannot authorize a confirmation.
     */
    public function test_1_arbitrary_uuid_cannot_authorize_a_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $fakeUuid = (string) Str::uuid();
        $authorized = $guard->authorize($this->conversation, $fakeUuid, $cart);

        $this->assertFalse($authorized);
        $this->assertEquals(0, RestaurantOrder::count());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FINAL_CONFIRMATION_REQUIRED');

        $guard->assertAuthorizedForOrder($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);
    }

    /**
     * Requirement 8.2: Null confirmation message ID cannot authorize a confirmation.
     */
    public function test_2_null_confirmation_message_id_cannot_authorize_a_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $authorized = $guard->authorize($this->conversation, null, $cart);

        $this->assertFalse($authorized);
        $this->assertEquals(0, RestaurantOrder::count());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FINAL_CONFIRMATION_REQUIRED');

        $guard->assertAuthorizedForOrder($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);
    }

    /**
     * Requirement 8.3: Outbound assistant message cannot authorize an order.
     */
    public function test_3_outbound_assistant_message_cannot_authorize_an_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $outboundMsg = $this->createCustomerMessage(
            'Order confirm kar dein',
            null,
            null,
            'outbound',
            'ai',
            now()->addSecond()
        );

        $authorized = $guard->authorize($this->conversation, (string) $outboundMsg->id, $cart);

        $this->assertFalse($authorized);
        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Requirement 8.4: Inbound message from another conversation or business cannot authorize an order.
     */
    public function test_4_inbound_message_from_another_conversation_or_business_cannot_authorize_an_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $otherBiz = Business::create([
            'user_id' => $this->business->user_id,
            'name' => 'Other Restaurant',
            'slug' => 'other-'.Str::random(6),
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $otherConv = Conversation::create([
            'business_id' => $otherBiz->id,
            'customer_id' => $this->customer->id,
            'handling_mode' => 'ai',
        ]);

        $foreignMsg = $this->createCustomerMessage(
            'haan confirm kar do',
            $otherConv,
            $otherBiz,
            'inbound',
            'customer',
            now()->addSecond()
        );

        $authorized = $guard->authorize($this->conversation, (string) $foreignMsg->id, $cart);

        $this->assertFalse($authorized);
        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Requirement 8.5: Inbound customer message received before final-summary preparation cannot authorize the later checkout.
     */
    public function test_5_inbound_customer_message_received_before_final_summary_preparation_cannot_authorize_later_checkout(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        // Message received 5 minutes prior to checkout preparation
        $staleMessage = $this->createCustomerMessage(
            'haan confirm',
            null,
            null,
            'inbound',
            'customer',
            now()->subMinutes(5)
        );

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $authorized = $guard->authorize($this->conversation, (string) $staleMessage->id, $cart);

        $this->assertFalse($authorized);
        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Requirement 8.6: Customer "ok" without active confirmation cannot create an order.
     */
    public function test_6_customer_ok_without_active_confirmation_cannot_create_an_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $this->assertNull($guard->getPending($this->conversation));

        $msg = $this->createCustomerMessage('ok');

        $authorized = $guard->authorize($this->conversation, (string) $msg->id, $cart);
        $this->assertFalse($authorized);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FINAL_CONFIRMATION_REQUIRED');

        app(RestaurantOrderService::class)->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'House 42',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
            ]
        );

        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Requirement 8.7: Forged address expansion is rejected.
     */
    public function test_7_forged_address_expansion_is_rejected(): void
    {
        $cart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        // Customer text is merely "Qasimabad", LLM proposes expanded "House 42, Block B, Qasimabad"
        $grounding = $grounder->ground(
            $this->conversation,
            null,
            'House 42, Block B, Qasimabad',
            'Qasimabad',
            false,
            $cart
        );

        $this->assertFalse($grounding['grounded']);
        $this->assertEquals('DELIVERY_ADDRESS_NOT_GROUNDED', $grounding['error']);

        // Check via CreateOrderTool execution
        $tool = app(CreateOrderTool::class);
        $res = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'Qasimabad',
        ]);

        $this->assertEquals('DELIVERY_ADDRESS_NOT_GROUNDED', $res['error']);
        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Requirement 8.8: Equal-price item substitution invalidates old confirmation.
     */
    public function test_8_equal_price_item_substitution_invalidates_old_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        // Item 2 has the exact same price (500 PKR)
        $item2 = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->item->category_id,
            'name' => 'Beef Gourmet Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        // Substitute item 1 with item 2 (totals remain 500 subtotal, 600 total)
        $firstCartItem = $cart->items->first();
        $this->cartService->removeItem($cart, (string) $firstCartItem->id);
        $this->cartService->addItem($cart, (string) $item2->id, 1);
        $cart->refresh();

        $this->assertEquals(500.00, (float) $cart->subtotal);

        $msg = $this->createCustomerMessage('haan confirm kar do', null, null, 'inbound', 'customer', now()->addSecond());

        $authorized = $guard->authorize($this->conversation, (string) $msg->id, $cart);
        $this->assertFalse($authorized);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('STALE_FINAL_CONFIRMATION');

        $guard->assertAuthorizedForOrder($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);
    }

    /**
     * Requirement 8.9: Add-on or special-instruction changes invalidate old confirmation even if total remains identical.
     */
    public function test_9_special_instruction_changes_invalidate_old_confirmation_even_if_total_remains_identical(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $cartItem = $cart->items->first();
        $cartItem->update(['special_instructions' => 'No mayo']);
        $cart->refresh();

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        // Change special instructions without altering monetary total
        $cartItem->update(['special_instructions' => 'Extra spicy, extra mayo']);
        $cart->refresh();

        $msg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'customer', now()->addSecond());

        $authorized = $guard->authorize($this->conversation, (string) $msg->id, $cart);
        $this->assertFalse($authorized);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('STALE_FINAL_CONFIRMATION');

        $guard->assertAuthorizedForOrder($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);
    }

    /**
     * Requirement 8.10: Changed delivery address or payment method invalidates the old confirmation.
     */
    public function test_10_changed_delivery_address_or_payment_method_invalidates_the_old_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Original Street 1',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $msg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'customer', now()->addSecond());

        // 1. Changing delivery address mismatch
        $authAddressChange = $guard->authorize($this->conversation, (string) $msg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Changed Street 99',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);
        $this->assertFalse($authAddressChange);

        // 2. Changing payment method mismatch
        $authPaymentChange = $guard->authorize($this->conversation, (string) $msg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Original Street 1',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'easypaisa',
        ]);
        $this->assertFalse($authPaymentChange);
    }

    /**
     * Requirement 8.11: Missing/null address provenance is rejected for WhatsApp AI delivery.
     */
    public function test_11_missing_null_address_provenance_is_rejected_for_whatsapp_ai_delivery(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $orderService = app(RestaurantOrderService::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => null,
            'payment_method' => 'cod',
        ]);

        $msg = $this->createCustomerMessage('confirm', null, null, 'inbound', 'customer', now()->addSecond());
        $guard->authorize($this->conversation, (string) $msg->id, $cart);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('DELIVERY_ADDRESS_PROVENANCE_REQUIRED');

        $orderService->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'House 42, Block B, Qasimabad',
                'delivery_address_source' => null,
                'payment_method' => 'cod',
            ]
        );
    }

    /**
     * Requirement 8.12: Outbound messages and tool responses never expose the confirmation token.
     */
    public function test_12_outbound_messages_and_tool_responses_never_expose_the_confirmation_token(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $this->assertArrayHasKey('confirmation_token', $snapshot);

        // 1. Sanitize snapshot representation
        $sanitized = $guard->sanitizeSnapshotForExposure($snapshot);
        $this->assertArrayNotHasKey('confirmation_token', $sanitized);
        $this->assertArrayNotHasKey('authorized', $sanitized);

        // 2. Tool response check
        $tool = app(CreateOrderTool::class);
        $toolResponse = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'House 42, Block B, Qasimabad, pay COD',
        ]);

        $this->assertArrayNotHasKey('confirmation_token', $toolResponse);
        $this->assertStringNotContainsString((string) $snapshot['confirmation_token'], json_encode($toolResponse));
    }

    /**
     * Requirement 8.13: Payment selection without a grounded fulfillment choice cannot silently default to delivery.
     */
    public function test_13_payment_selection_without_grounded_fulfillment_choice_cannot_silently_default_to_delivery(): void
    {
        $this->createActiveCartWithItem();
        $grounder = app(CustomerChoiceGrounder::class);

        // Both delivery and pickup are enabled on this restaurant
        $enabled = $grounder->getEnabledFulfillmentTypes($this->business);
        $this->assertContains('delivery', $enabled);
        $this->assertContains('pickup', $enabled);

        // Customer mentions only "EasyPaisa" without indicating fulfillment mode
        $grounded = $grounder->resolveGroundedFulfillment('EasyPaisa', $this->conversation, $this->business, null);

        // Must NOT assume delivery; returns null requiring explicit fulfillment choice
        $this->assertNull($grounded);
    }

    /**
     * Requirement 8.14: Duplicate confirmed-message processing creates exactly one order.
     */
    public function test_14_duplicate_confirmed_message_processing_creates_exactly_one_order(): void
    {
        $this->createActiveCartWithItem();
        $tool = app(CreateOrderTool::class);

        // Step 1: Prepare confirmation
        $prep = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'House 42, Block B, Qasimabad, pay COD',
        ]);
        $this->assertTrue($prep['confirmation_required']);

        // Persist real inbound confirmation message
        $confirmMsg = $this->createCustomerMessage(
            'haan confirm kar do',
            null,
            null,
            'inbound',
            'customer',
            now()->addSecond()
        );

        // Execution 1: Order created
        $res1 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'haan confirm kar do',
            'incoming_message_id' => (string) $confirmMsg->id,
        ]);

        $this->assertTrue($res1['success']);
        $this->assertNotNull($res1['order_id']);
        $this->assertEquals(1, RestaurantOrder::count());

        // Execution 2: Duplicate message replay returns same order
        $res2 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'haan confirm kar do',
            'incoming_message_id' => (string) $confirmMsg->id,
        ]);

        $this->assertEquals(1, RestaurantOrder::count());
        $this->assertEquals($res1['order_id'], $res2['order_id']);
        $this->assertTrue($res2['is_replay']);
    }

    /**
     * Integration test: Explicit final confirmation creates exactly one order with real persisted message.
     */
    public function test_explicit_final_confirmation_creates_exactly_one_order(): void
    {
        $this->createActiveCartWithItem();
        $tool = app(CreateOrderTool::class);

        $step1 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'House 42, Block B, Qasimabad, pay COD',
        ]);
        $this->assertTrue($step1['confirmation_required']);
        $this->assertEquals(0, RestaurantOrder::count());

        $msg = $this->createCustomerMessage(
            'ha confirm kar do',
            null,
            null,
            'inbound',
            'customer',
            now()->addSecond()
        );

        $step2 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'ha confirm kar do',
            'incoming_message_id' => (string) $msg->id,
        ]);

        $this->assertTrue($step2['success']);
        $this->assertEquals(1, RestaurantOrder::count());
        $order = RestaurantOrder::first();
        $this->assertEquals('new', $order->status);
        $this->assertEquals('cod', $order->payment_method);
    }

    /**
     * Integration test: "ok" while in awaiting_final_confirmation state allows order with real message.
     */
    public function test_ok_while_awaiting_final_confirmation_allows_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $this->assertTrue($guard->isExplicitConfirmation('ok'));

        $msg = $this->createCustomerMessage(
            'ok',
            null,
            null,
            'inbound',
            'customer',
            now()->addSecond()
        );

        $authorized = $guard->authorize($this->conversation, (string) $msg->id, $cart);
        $this->assertTrue($authorized);

        $orderData = app(RestaurantOrderService::class)->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'House 42, Block B, Qasimabad',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
            ]
        );

        $this->assertNotNull($orderData['order_id']);
        $this->assertEquals(1, RestaurantOrder::count());
    }

    public static function pickupPaymentMethodsProvider(): array
    {
        return [
            'pickup + saved address + COD' => ['cod'],
            'pickup + saved address + EasyPaisa' => ['easypaisa'],
            'pickup + saved address + JazzCash' => ['jazzcash'],
            'pickup + saved address + Bank Transfer' => ['bank_transfer'],
        ];
    }

    /**
     * Test: Payment selection must NEVER turn pickup into delivery even if saved address exists.
     */
    #[DataProvider('pickupPaymentMethodsProvider')]
    public function test_pickup_with_saved_address_remains_pickup(string $paymentMethod): void
    {
        $this->createActiveCartWithItem();
        $this->conversation->update([
            'metadata' => array_merge($this->conversation->metadata ?? [], ['fulfillment_type' => 'pickup']),
        ]);

        $tool = app(CreateOrderTool::class);

        $res1 = $tool->execute([
            'fulfillment_type' => 'pickup',
            'payment_method' => $paymentMethod,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => "pickup karo and {$paymentMethod}",
        ]);

        $this->assertTrue($res1['confirmation_required']);
        $this->assertEquals('pickup', $res1['fulfillment_type']);
        $this->assertEquals(0, $res1['delivery_fee']);

        $msg = $this->createCustomerMessage(
            'ha confirm',
            null,
            null,
            'inbound',
            'customer',
            now()->addSecond()
        );

        $res2 = $tool->execute([
            'fulfillment_type' => 'pickup',
            'payment_method' => $paymentMethod,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'ha confirm',
            'incoming_message_id' => (string) $msg->id,
        ]);

        $this->assertTrue($res2['success']);
        $order = RestaurantOrder::first();
        $this->assertEquals('pickup', $order->fulfillment_type);
        $this->assertEquals(0.00, (float) $order->delivery_fee);
    }

    /**
     * Delivery address from current customer text is accepted.
     */
    public function test_address_from_current_customer_text_is_accepted(): void
    {
        $this->createActiveCartWithItem();
        $setAddressTool = app(SetDeliveryAddressTool::class);

        $res = $setAddressTool->execute([
            'delivery_address' => 'Flat 4B, Gulshan e Iqbal',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'Mera address Flat 4B, Gulshan e Iqbal hai',
        ]);

        $this->assertTrue($res['success']);
        $this->assertEquals(DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT, $res['delivery_address_source']);
    }

    /**
     * Saved address explicitly selected by customer ("wahi address") is accepted.
     */
    public function test_saved_address_explicitly_selected_by_customer_is_accepted(): void
    {
        $cart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        $grounding = $grounder->ground(
            $this->conversation,
            $this->customer,
            null,
            'wahi address par bhej do',
            false,
            $cart
        );

        $this->assertTrue($grounding['grounded']);
        $this->assertEquals('House 42, Block B, Qasimabad', $grounding['address']);
        $this->assertEquals(DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED, $grounding['source']);
    }

    /**
     * LLM-only fabricated address is rejected.
     */
    public function test_llm_fabricated_address_is_rejected(): void
    {
        $this->createActiveCartWithItem();
        $setAddressTool = app(SetDeliveryAddressTool::class);

        $res = $setAddressTool->execute([
            'delivery_address' => 'Fabricated Street 123',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'Burger chahiye',
        ]);

        $this->assertFalse($res['success']);
        $this->assertEquals('DELIVERY_ADDRESS_NOT_GROUNDED', $res['error']);
    }

    /**
     * Voice input is NOT automatically trusted.
     */
    public function test_voice_input_is_not_automatically_trusted(): void
    {
        $cart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        $grounding = $grounder->ground(
            $this->conversation,
            $this->customer,
            'Fabricated Address',
            '🎤 [Voice Note Recording]',
            false,
            $cart
        );

        $this->assertFalse($grounding['grounded']);
    }

    /**
     * trusted_programmatic_context = true allows programmatic data but requires final customer consent.
     */
    public function test_trusted_programmatic_context_requires_final_confirmation(): void
    {
        $this->createActiveCartWithItem();
        $tool = app(CreateOrderTool::class);

        $res = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Programmatic Location 12',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'trusted_programmatic_context' => true,
        ]);

        $this->assertFalse($res['success'] ?? true);
        $this->assertTrue($res['confirmation_required']);
        $this->assertEquals(0, RestaurantOrder::count());
    }
}
