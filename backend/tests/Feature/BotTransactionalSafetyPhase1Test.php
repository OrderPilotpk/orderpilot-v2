<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\GetCartTool;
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
use App\Services\BusinessPaymentMethodService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Support\CheckoutSummaryFixture;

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
                'features' => [
                    'order_placement' => true,
                    'catalog_sync' => true,
                    'ai_bot' => true,
                ],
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

    protected function issueCheckoutSummaryPrompt(
        Conversation $conversation,
        ?array $snapshot = null,
        ?Carbon $issuedAt = null
    ): Message {
        $guard = app(OrderConfirmationGuard::class);
        $pending = $guard->getPending($conversation);
        $snapshotId = $snapshot['snapshot_id'] ?? $pending['snapshot_id'] ?? null;
        if (! $snapshotId) {
            throw new InvalidArgumentException('No snapshot ID available to issue checkout summary prompt.');
        }

        $issuedTime = $issuedAt ?? now()->subSeconds(2);
        $summaryMsg = $this->createCustomerMessage(
            'Order summary prompt',
            $conversation,
            null,
            'outbound',
            'ai',
            $issuedTime
        );
        $summaryMsg->update([
            'status' => 'sent',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshotId,
            ],
        ]);

        $guard->markPromptIssued($conversation, (string) $summaryMsg->id, $snapshotId, $issuedTime);

        return $summaryMsg;
    }

    private function failingEngine(): ChatbotEngine
    {
        return new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                throw new \RuntimeException('AI ChatbotEngine should not be called for deterministic flow.');
            }
        };
    }

    private function semanticConfirmationEngine(): ChatbotEngine
    {
        return new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $args = ['checkout_action' => 'confirm'];
                $result = app(CreateOrderTool::class)->execute($args, [
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'incoming_message_id' => $message->id,
                    'incoming_text' => $message->content,
                ]);

                return [
                    'success' => true,
                    'reply' => 'Order receive ho gaya hai.',
                    'intent' => 'order_created',
                    'used_tools' => ['Create_Order'],
                    'tool_traces' => [[
                        'tool' => 'Create_Order',
                        'args' => $args,
                        'result' => $result,
                    ]],
                ];
            }
        };
    }

    private function semanticPaymentPreparationEngine(string $fulfillment, string $payment, ?string $address = null): ChatbotEngine
    {
        return new class($fulfillment, $payment, $address) implements ChatbotEngine
        {
            public function __construct(
                private readonly string $fulfillment,
                private readonly string $payment,
                private readonly ?string $address
            ) {}

            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $args = [
                    'checkout_action' => 'prepare',
                    'fulfillment_type' => $this->fulfillment,
                    'payment_method' => $this->payment,
                ];
                if ($this->address !== null) {
                    $args['delivery_address'] = $this->address;
                }
                $result = app(CreateOrderTool::class)->execute($args, [
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                    'incoming_message_id' => $message->id,
                    'incoming_text' => $message->content,
                ]);

                return [
                    'success' => true,
                    'reply' => CheckoutSummaryFixture::fromFacts($result),
                    'intent' => 'final_confirmation_required',
                    'checkout_summary_ready' => true,
                    'used_tools' => ['Create_Order'],
                    'tool_traces' => [['tool' => 'Create_Order', 'args' => $args, 'result' => $result]],
                ];
            }
        };
    }

    private function dummyEngine(): ChatbotEngine
    {
        return new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                return [
                    'success' => true,
                    'reply' => 'Maaf kijiye ga, abhi aap ka order confirm nahi ho sakta.',
                    'intent' => 'fallback',
                ];
            }
        };
    }

    public function test_cart_question_is_answered_through_bot_tool_flow(): void
    {
        $this->createActiveCartWithItem();
        $this->conversation->update(['metadata' => ['is_test' => true]]);
        $message = $this->createCustomerMessage('What is in my current order?');

        $engine = new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $cart = app(GetCartTool::class)->execute([], [
                    'business_id' => $conversation->business_id,
                    'conversation_id' => $conversation->id,
                ]);

                return [
                    'success' => true,
                    'reply' => 'Your current order has '.$cart['items_count'].' item and totals Rs '.$cart['total'].'.',
                    'intent' => 'cart_read',
                    'used_tools' => ['Get_Cart'],
                    'tool_traces' => [['tool' => 'Get_Cart', 'args' => [], 'result' => $cart]],
                ];
            }
        };

        (new ProcessConversationMessage($this->conversation->id, $message->id))->handle($engine);

        $reply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')->latest('id')->firstOrFail();
        $this->assertStringContainsString('1 item', $reply->content);
        $this->assertStringContainsString('Rs 600', $reply->content);
        $this->assertFalse((bool) ($reply->metadata['is_deterministic'] ?? false));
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

        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => null,
            'payment_method' => 'cod',
        ]);

        $this->issueCheckoutSummaryPrompt($this->conversation, $snapshot);
        $msg = $this->createCustomerMessage('confirm', null, null, 'inbound', 'customer', now()->addSecond());
        $guard->authorize($this->conversation, (string) $msg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => null,
            'payment_method' => 'cod',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FINAL_CONFIRMATION_REQUIRED');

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

        // Step 1: Persist address message and prepare confirmation
        $addrMsg = $this->createCustomerMessage(
            'House 42, Block B, Qasimabad, pay COD',
            null,
            null,
            'inbound',
            'customer',
            now()->subSeconds(2)
        );

        $prep = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'House 42, Block B, Qasimabad, pay COD',
            'incoming_message_id' => (string) $addrMsg->id,
        ]);
        $this->assertTrue($prep['confirmation_required']);
        $this->issueCheckoutSummaryPrompt($this->conversation);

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
            'checkout_action' => 'confirm',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'haan confirm kar do',
            'incoming_message_id' => (string) $confirmMsg->id,
        ]);

        $this->assertTrue($res1['success'] ?? false);
        $this->assertNotNull($res1['order_id']);
        $this->assertEquals(1, RestaurantOrder::count());

        // Execution 2: Duplicate message replay returns same order
        $res2 = $tool->execute([
            'checkout_action' => 'confirm',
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

        $addrMsg = $this->createCustomerMessage(
            'House 42, Block B, Qasimabad, pay COD',
            null,
            null,
            'inbound',
            'customer',
            now()->subSeconds(2)
        );

        $step1 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'House 42, Block B, Qasimabad, pay COD',
            'incoming_message_id' => (string) $addrMsg->id,
        ]);
        $this->assertTrue($step1['confirmation_required']);
        $this->assertEquals(0, RestaurantOrder::count());
        $this->issueCheckoutSummaryPrompt($this->conversation);

        $consentText = 'I approve the exact summary you showed me; please proceed';
        $this->assertFalse(app(OrderConfirmationGuard::class)->isExplicitFinalConfirmation($consentText));
        $msg = $this->createCustomerMessage(
            $consentText,
            null,
            null,
            'inbound',
            'customer',
            now()->addSecond()
        );

        $step2 = $tool->execute([
            'checkout_action' => 'confirm',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => $consentText,
            'incoming_message_id' => (string) $msg->id,
        ]);

        $this->assertTrue($step2['success']);
        $this->assertEquals(1, RestaurantOrder::count());
        $order = RestaurantOrder::first();
        $this->assertEquals('new', $order->status);
        $this->assertEquals('cod', $order->payment_method);
    }

    public function test_decline_tool_clears_only_a_later_customer_checkout_decision(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $tool = app(\App\Domain\AI\Tools\DeclineOrderTool::class);
        $this->assertSame('{}', json_encode($tool->getParameters()['properties']));

        $this->assertSame('NO_CURRENT_ORDER_CONFIRMATION', $tool->execute([], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
        ])['error']);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'pickup',
            'payment_method' => 'cod',
            'notes' => null,
        ]);
        $this->issueCheckoutSummaryPrompt($this->conversation);

        $message = $this->createCustomerMessage(
            'I want to change this order before placing it',
            null,
            null,
            'inbound',
            'customer',
            now()->addSecond()
        );
        $result = $tool->execute([], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_message_id' => (string) $message->id,
        ]);

        $this->assertTrue($result['checkout_declined']);
        $this->assertNull($guard->getPending($this->conversation->fresh()));
        $this->assertSame('active', $cart->fresh()->status);
        $this->assertSame(0, RestaurantOrder::count());
    }

    /**
     * Integration test: "ok" while in awaiting_final_confirmation state allows order with real message.
     */
    public function test_ok_while_awaiting_final_confirmation_allows_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $addrMsg = $this->createCustomerMessage(
            'House 42, Block B, Qasimabad',
            null,
            null,
            'inbound',
            'customer',
            now()->subSeconds(2)
        );
        app(DeliveryAddressGrounder::class)->persistWorkflowAddress(
            $this->conversation,
            'House 42, Block B, Qasimabad',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $addrMsg->id
        );

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
        ]);
        $this->issueCheckoutSummaryPrompt($this->conversation);

        $this->assertTrue($guard->isExplicitConfirmation('ok'));
        $this->assertTrue($guard->isExplicitFinalConfirmation('G'));
        $this->assertTrue($guard->isExplicitFinalConfirmation('G yes'));
        $this->assertTrue($guard->isExplicitFinalConfirmation('Han krdo'));

        $msg = $this->createCustomerMessage(
            'ok',
            null,
            null,
            'inbound',
            'customer',
            now()->addSecond()
        );

        $authorized = $guard->authorize($this->conversation, (string) $msg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
        ]);
        $this->assertTrue($authorized);

        $orderData = app(RestaurantOrderService::class)->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'House 42, Block B, Qasimabad',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
                'notes' => null,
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
        $this->issueCheckoutSummaryPrompt($this->conversation);

        $msg = $this->createCustomerMessage(
            'ha confirm',
            null,
            null,
            'inbound',
            'customer',
            now()->addSecond()
        );

        $res2 = $tool->execute([
            'checkout_action' => 'confirm',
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

        $authContext = ServerIssuedAuthorizationContext::issue(
            (string) $this->business->id,
            (string) $this->conversation->id,
            ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
        );

        $res = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Programmatic Location 12',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'server_auth_context' => $authContext,
        ]);

        $this->assertFalse($res['success'] ?? true);
        $this->assertTrue($res['confirmation_required']);
        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * FIX 7.1 — Earlier affirmative message within the old two-second tolerance cannot confirm an order.
     */
    public function test_earlier_affirmative_message_within_two_second_tolerance_cannot_confirm_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $prepMsg = $this->createCustomerMessage('Order my cart please', null, null, 'inbound', 'customer', now()->subSeconds(5));
        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        $this->issueCheckoutSummaryPrompt($this->conversation, $snapshot, now()->subSeconds(2));

        // Message arrived 1 second BEFORE snapshot was prepared (within old 2s tolerance)
        $earlyConfirm = $this->createCustomerMessage(
            'yes confirm',
            null,
            null,
            'inbound',
            'customer',
            Carbon::parse($snapshot['created_at'])->subSecond()
        );

        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ];

        // authorize() MUST fail closed (return false)
        $authorized = $guard->authorize($this->conversation, (string) $earlyConfirm->id, $cart, $canonicalParams);
        $this->assertFalse($authorized);

        // assertAuthorizedForOrder MUST fail closed with STALE_FINAL_CONFIRMATION
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('STALE_FINAL_CONFIRMATION: Confirmation message was created before checkout snapshot was prepared.');

        $metadata = $this->conversation->metadata;
        $metadata['pending_order_confirmation']['authorized'] = true;
        $metadata['pending_order_confirmation']['state'] = OrderConfirmationGuard::STATE_AUTHORIZED;
        $metadata['pending_order_confirmation']['confirmed_by_message_id'] = (string) $earlyConfirm->id;
        $this->conversation->update(['metadata' => $metadata]);

        $guard->assertAuthorizedForOrder($this->conversation, $cart, $canonicalParams);
    }

    /**
     * FIX 7.2 — Confirmation cannot succeed before the customer-facing summary is issued.
     */
    public function test_confirmation_cannot_succeed_before_summary_issued(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ]);

        $confirmMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'customer', now()->addSecond());

        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ];

        // authorize() returns false
        $this->assertFalse($guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, $canonicalParams));

        // assertAuthorizedForOrder throws exception
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FINAL_CONFIRMATION_REQUIRED: Customer-facing confirmation summary has not been issued yet.');
        $guard->assertAuthorizedForOrder($this->conversation, $cart, $canonicalParams);
    }

    /**
     * FIX 7.3 — Legacy workflow address without cart_id is rejected.
     */
    public function test_legacy_workflow_address_without_cart_id_is_rejected(): void
    {
        $cart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        // Seed legacy metadata lacking cart_id
        $this->conversation->update([
            'metadata' => [
                'delivery_address' => 'House 42, Block B, Qasimabad',
                'delivery_address_state' => [
                    'business_id' => (string) $this->business->id,
                    'conversation_id' => (string) $this->conversation->id,
                    // cart_id omitted
                    'address' => 'House 42, Block B, Qasimabad',
                    'source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                ],
            ],
        ]);

        $res = $grounder->ground(
            $this->conversation,
            $this->customer,
            'House 42, Block B, Qasimabad',
            'Please deliver it',
            false,
            $cart
        );

        $this->assertFalse($res['grounded']);
        $this->assertEquals('DELIVERY_ADDRESS_NOT_GROUNDED', $res['error']);
    }

    /**
     * FIX 7.4 — Workflow address from a previous cart is rejected.
     */
    public function test_workflow_address_from_previous_cart_is_rejected(): void
    {
        $oldCart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        // Persist address tied to $oldCart (distinct from customer's saved address)
        $grounder->persistWorkflowAddress(
            $this->conversation,
            'Office 101, Main Boulevard, Gulberg',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $oldCart->id
        );

        // New cart created
        $newCart = Cart::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'status' => 'active',
            'version' => 1,
            'subtotal' => 500,
            'total' => 600,
        ]);

        $res = $grounder->ground(
            $this->conversation,
            $this->customer,
            'Office 101, Main Boulevard, Gulberg',
            'deliver there please',
            false,
            $newCart
        );

        $this->assertFalse($res['grounded']);
        $this->assertEquals('DELIVERY_ADDRESS_NOT_GROUNDED', $res['error']);
    }

    /**
     * FIX 7.5 — Delivery provenance source with no matching evidence is rejected.
     */
    public function test_delivery_provenance_with_no_matching_evidence_is_rejected(): void
    {
        $cart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        // 1. Direct grounder evidence check fails without matching inbound customer message
        $isProven = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            'Sector F-7/2, Islamabad',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            null
        );
        $this->assertFalse($isProven);

        // 2. Domain order service createFromCart fails closed with DELIVERY_ADDRESS_PROVENANCE_REQUIRED
        $prepMsg = $this->createCustomerMessage('Order', null, null, 'inbound', 'customer', now()->subSeconds(4));
        $guard = app(OrderConfirmationGuard::class);
        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Sector F-7/2, Islamabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);
        $this->issueCheckoutSummaryPrompt($this->conversation, null, now()->subSeconds(2));

        $confirmMsg = $this->createCustomerMessage('haan confirm kar do', null, null, 'inbound', 'customer', now()->addSecond());
        $guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Sector F-7/2, Islamabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('DELIVERY_ADDRESS_PROVENANCE_REQUIRED');

        app(RestaurantOrderService::class)->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Sector F-7/2, Islamabad',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
                'notes' => null,
            ]
        );
    }

    /**
     * FIX 7.6 — Changing only the provenance label cannot bypass verification.
     */
    public function test_changing_only_provenance_label_cannot_bypass_verification(): void
    {
        $cart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        // Customer's saved address is House 42, Block B, Qasimabad
        // Caller claims saved_address_confirmed for unverified address
        $fakeAddress = 'Random Apartment 101, Karachi';

        $isProven = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $fakeAddress,
            DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
            null
        );
        $this->assertFalse($isProven);

        // Caller claims trusted_programmatic without trusted invocation
        $isProvenTrusted = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $fakeAddress,
            DeliveryAddressGrounder::SOURCE_TRUSTED_PROGRAMMATIC,
            null,
            false
        );
        $this->assertFalse($isProvenTrusted);
    }

    /**
     * FIX 7.7 — Empty/partial authorization params are rejected.
     */
    public function test_empty_or_partial_authorization_params_are_rejected(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $prepMsg = $this->createCustomerMessage('Place order', null, null, 'inbound', 'customer', now()->subSeconds(3));
        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);
        $this->issueCheckoutSummaryPrompt($this->conversation, null, now()->subSecond());

        $confirmMsg = $this->createCustomerMessage('haan confirm kar do', null, null, 'inbound', 'customer', now());

        // Empty array
        $this->assertFalse($guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, []));

        // Partial array missing payment_method and notes
        $this->assertFalse($guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
        ]));

        // Partial array missing delivery_address
        $this->assertFalse($guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'notes' => null,
        ]));
    }

    /**
     * FIX 7.8 — Valid customer/client sender classifications behave consistently across both guards.
     */
    public function test_customer_and_client_senders_behave_consistently_and_others_are_rejected(): void
    {
        $guard = app(OrderConfirmationGuard::class);

        // 1. customer sender is valid
        $custMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'customer');
        $this->assertTrue($guard->isValidCustomerMessage($custMsg, $this->conversation));

        // 2. client sender is valid
        $clientMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'client');
        $this->assertTrue($guard->isValidCustomerMessage($clientMsg, $this->conversation));

        // 3. staff/operator sender is rejected
        $staffMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'operator');
        $this->assertFalse($guard->isValidCustomerMessage($staffMsg, $this->conversation));

        // 4. ai/bot sender is rejected
        $aiMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'ai');
        $this->assertFalse($guard->isValidCustomerMessage($aiMsg, $this->conversation));

        // 5. outbound message is rejected even if customer
        $outboundMsg = $this->createCustomerMessage('yes confirm', null, null, 'outbound', 'customer');
        $this->assertFalse($guard->isValidCustomerMessage($outboundMsg, $this->conversation));
    }

    /**
     * FIX 7.9 — Delivery-zone/fee change invalidates the previous summary.
     */
    public function test_delivery_fee_change_invalidates_previous_summary(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $prepMsg = $this->createCustomerMessage('Order', null, null, 'inbound', 'customer', now()->subSeconds(5));
        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'delivery_fee' => 100.00,
            'total' => 600.00,
            'notes' => null,
        ], (string) $prepMsg->id);
        $this->issueCheckoutSummaryPrompt($this->conversation, $snapshot);

        $confirmMsg = $this->createCustomerMessage('confirm order', null, null, 'inbound', 'customer', now()->addSecond());

        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ];

        $authorized = $guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, $canonicalParams);
        $this->assertTrue($authorized);

        // Zone/fee changes after confirmation was prepared
        $cart->update([
            'delivery_fee' => 150.00,
            'total' => 650.00,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('STALE_FINAL_CONFIRMATION: Authoritative delivery fee does not match confirmed summary.');

        $guard->assertAuthorizedForOrder($this->conversation, $cart, $canonicalParams);
    }

    /**
     * FIX 7.10 — Failed confirmation-prompt issuance never authorizes a subsequent order.
     */
    public function test_failed_confirmation_prompt_issuance_never_authorizes_subsequent_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $prepMsg = $this->createCustomerMessage('Order', null, null, 'inbound', 'customer', now()->subSeconds(3));
        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        // Mark prompt issuance as failed (e.g. gateway socket error)
        $guard->markPromptIssuanceFailed($this->conversation, 'WhatsApp Gateway connection refused');

        $confirmMsg = $this->createCustomerMessage('haan confirm kar do', null, null, 'inbound', 'customer', now());

        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ];

        // authorize() returns false
        $this->assertFalse($guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, $canonicalParams));

        // assertAuthorizedForOrder fails closed
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FINAL_CONFIRMATION_REQUIRED: Customer-facing confirmation summary has not been issued yet.');

        $guard->assertAuthorizedForOrder($this->conversation, $cart, $canonicalParams);
    }

    /**
     * FIX 1 Integration — An unrelated greeting does not mark the prompt issued.
     */
    public function test_unrelated_greeting_does_not_mark_prompt_issued(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg = $this->createCustomerMessage('Order now', null, null, 'inbound', 'customer', now()->subSeconds(5));
        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        $greetingMsg = $this->createCustomerMessage('Assalam o Alaikum! Welcome to our restaurant.', null, null, 'outbound', 'system', now()->subSeconds(2));
        $greetingMsg->update(['status' => 'sent', 'metadata' => []]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('UNVERIFIED_PROMPT_MESSAGE');

        $guard->markPromptIssued($this->conversation, (string) $greetingMsg->id, $snapshot['snapshot_id']);
    }

    /**
     * FIX 1 Integration — A cart-read reply does not mark the prompt issued.
     */
    public function test_cart_read_reply_does_not_mark_prompt_issued(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg = $this->createCustomerMessage('Show my cart', null, null, 'inbound', 'customer', now()->subSeconds(5));
        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        $cartReadMsg = $this->createCustomerMessage('Aap ki cart mein 1x Chicken Biryani shamil hai.', null, null, 'outbound', 'system', now()->subSeconds(2));
        $cartReadMsg->update(['status' => 'sent', 'metadata' => ['is_cart_read' => true]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('UNVERIFIED_PROMPT_MESSAGE');

        $guard->markPromptIssued($this->conversation, (string) $cartReadMsg->id, $snapshot['snapshot_id']);
    }

    /**
     * FIX 1 Integration — A failed WhatsApp dispatch cannot authorize checkout.
     */
    public function test_failed_whatsapp_dispatch_cannot_authorize_checkout(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg = $this->createCustomerMessage('Order now', null, null, 'inbound', 'customer', now()->subSeconds(5));
        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        $failedSummaryMsg = $this->createCustomerMessage('Total: Rs 500. Reply yes to confirm.', null, null, 'outbound', 'system', now()->subSeconds(2));
        $failedSummaryMsg->update([
            'status' => 'failed',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
        ]);

        try {
            $guard->markPromptIssued($this->conversation, (string) $failedSummaryMsg->id, $snapshot['snapshot_id']);
            $this->fail('Expected exception for failed prompt message status');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('unissued or failed status', $e->getMessage());
        }

        $guard->markPromptIssuanceFailed($this->conversation, 'Gateway transport failed', $snapshot['snapshot_id']);

        $confirmMsg = $this->createCustomerMessage('confirm', null, null, 'inbound', 'customer', now());
        $authorized = $guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ]);
        $this->assertFalse($authorized);
    }

    /**
     * FIX 1 Integration — A correctly issued checkout summary allows a later explicit customer confirmation.
     */
    public function test_correctly_issued_checkout_summary_allows_later_explicit_customer_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg = $this->createCustomerMessage('Order now', null, null, 'inbound', 'customer', now()->subSeconds(5));
        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ];
        $snapshot = $guard->prepare($this->conversation, $cart, $canonicalParams, (string) $prepMsg->id);

        $summaryMsg = $this->createCustomerMessage('Order summary: 1x Biryani. Total: Rs 500. Confirm please?', null, null, 'outbound', 'system', now()->subSeconds(2));
        $summaryMsg->update([
            'status' => 'queued',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
        ]);

        $guard->markPromptIssued($this->conversation, (string) $summaryMsg->id, $snapshot['snapshot_id'], now()->subSeconds(2));

        $confirmMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'customer', now()->addSecond());
        $authorized = $guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, $canonicalParams);

        $this->assertTrue($authorized);
        $guard->assertAuthorizedForOrder($this->conversation, $cart, $canonicalParams);
    }

    /**
     * Deterministic regression: A legitimate customer confirmation received in the same second as prompt issuance
     * is authorized, while strictly earlier messages, preparation message replay, or prompt message impersonation are rejected.
     */
    public function test_deterministic_same_second_customer_confirmation_is_authorized_while_strictly_earlier_message_is_rejected(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $frozenSecond = now()->startOfSecond();
        $prepMsg = $this->createCustomerMessage('Order now', null, null, 'inbound', 'customer', $frozenSecond);
        $prepMsg->update(['turn_sequence' => 1]);

        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ];
        $snapshot = $guard->prepare($this->conversation, $cart, $canonicalParams, (string) $prepMsg->id);

        $summaryMsg = $this->createCustomerMessage('Order summary: 1x Biryani. Total: Rs 500. Confirm please?', null, null, 'outbound', 'system', $frozenSecond);
        $summaryMsg->update([
            'status' => 'queued',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
        ]);
        $guard->markPromptIssued($this->conversation, (string) $summaryMsg->id, $snapshot['snapshot_id'], $frozenSecond);

        // Subcase 1: Strictly earlier message (1 second before frozenSecond) fails authorization
        $earlierMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'customer', $frozenSecond->copy()->subSecond());
        $earlierMsg->update(['turn_sequence' => 0]);
        $this->assertFalse($guard->authorize($this->conversation, (string) $earlierMsg->id, $cart, $canonicalParams));

        // Subcase 2: Preparation message replay in the same second fails authorization
        $this->assertFalse($guard->authorize($this->conversation, (string) $prepMsg->id, $cart, $canonicalParams));

        // Subcase 3: Prompt outbound message itself fails authorization
        $this->assertFalse($guard->authorize($this->conversation, (string) $summaryMsg->id, $cart, $canonicalParams));

        // Subcase 4: Legitimate customer confirmation in the EXACT SAME SECOND is authorized
        $sameSecondConfirm = $this->createCustomerMessage('haan confirm kar do', null, null, 'inbound', 'customer', $frozenSecond);
        $sameSecondConfirm->update(['turn_sequence' => 2]);
        $authorized = $guard->authorize($this->conversation, (string) $sameSecondConfirm->id, $cart, $canonicalParams);
        $this->assertTrue($authorized);

        // Verification: assertAuthorizedForOrder succeeds with same-second confirmation
        $authorizedSnapshot = $guard->assertAuthorizedForOrder($this->conversation, $cart, $canonicalParams);
        $this->assertTrue($authorizedSnapshot['authorized']);
        $this->assertSame((string) $sameSecondConfirm->id, $authorizedSnapshot['confirmed_by_message_id']);
    }

    /**
     * FIX 1 Integration — A replacement summary invalidates confirmation against the older snapshot.
     */
    public function test_replacement_summary_invalidates_confirmation_against_older_snapshot(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg1 = $this->createCustomerMessage('Order now', null, null, 'inbound', 'customer', now()->subSeconds(10));
        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => 'current_customer_text',
            'payment_method' => 'cod',
            'notes' => null,
        ];
        $snapshot1 = $guard->prepare($this->conversation, $cart, $canonicalParams, (string) $prepMsg1->id);

        $summaryMsg1 = $this->createCustomerMessage('Summary 1', null, null, 'outbound', 'system', now()->subSeconds(8));
        $summaryMsg1->update([
            'status' => 'sent',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshot1['snapshot_id'],
            ],
        ]);
        $guard->markPromptIssued($this->conversation, (string) $summaryMsg1->id, $snapshot1['snapshot_id'], now()->subSeconds(8));

        // Customer modifies order / replaces summary
        $prepMsg2 = $this->createCustomerMessage('Wait change notes', null, null, 'inbound', 'customer', now()->subSeconds(5));
        $canonicalParams2 = array_merge($canonicalParams, ['notes' => 'No onions']);
        $snapshot2 = $guard->prepare($this->conversation, $cart, $canonicalParams2, (string) $prepMsg2->id);

        $this->assertNotEquals($snapshot1['snapshot_id'], $snapshot2['snapshot_id']);

        // Older prompt issuance cannot be used on new snapshot
        try {
            $guard->markPromptIssued($this->conversation, (string) $summaryMsg1->id, $snapshot1['snapshot_id']);
            $this->fail('Expected STALE_FINAL_CONFIRMATION for older snapshot prompt');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('STALE_FINAL_CONFIRMATION', $e->getMessage());
        }

        // Customer attempts to confirm without summary 2 having been issued
        $confirmMsg = $this->createCustomerMessage('confirm', null, null, 'inbound', 'customer', now());
        $this->assertFalse($guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, $canonicalParams2));
    }

    /**
     * FIX 2 Regression — Forged trusted_programmatic_context = true in order params is rejected.
     */
    public function test_forged_trusted_programmatic_context_in_order_params_is_rejected(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $service = app(RestaurantOrderService::class);

        // Confirmation prepared with trusted_programmatic source
        $custMsg = $this->createCustomerMessage('Deliver to Programmatic Location 12', null, null, 'inbound', 'customer', now()->subSeconds(6));
        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Programmatic Location 12',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_TRUSTED_PROGRAMMATIC,
            'payment_method' => 'cod',
            'notes' => null,
        ];
        $snapshot = $guard->prepare($this->conversation, $cart, $canonicalParams, (string) $custMsg->id);
        $summaryMsg = $this->createCustomerMessage('Total: Rs 500. Reply yes to confirm.', null, null, 'outbound', 'system', now()->subSeconds(3));
        $summaryMsg->update([
            'status' => 'sent',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
        ]);
        $guard->markPromptIssued($this->conversation, (string) $summaryMsg->id, $snapshot['snapshot_id'], now()->subSeconds(2));
        $confirmMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'customer', now()->addSecond());
        $guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, $canonicalParams);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('DELIVERY_ADDRESS_PROVENANCE_REQUIRED');

        // Caller attempts to establish trusted authorization via order params without ServerIssuedAuthorizationContext
        $service->createFromCart(
            $this->business->id,
            $this->conversation->id,
            array_merge($canonicalParams, [
                'trusted_programmatic_context' => true,
            ])
        );
    }

    /**
     * FIX 2 Regression — A valid customer-grounded delivery order remains functional.
     */
    public function test_valid_customer_grounded_delivery_order_remains_functional(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $service = app(RestaurantOrderService::class);

        $custMsg = $this->createCustomerMessage('Deliver to House 42, Block B, Qasimabad', null, null, 'inbound', 'customer', now()->subSeconds(6));
        $canonicalParams = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
        ];
        $snapshot = $guard->prepare($this->conversation, $cart, $canonicalParams, (string) $custMsg->id);

        $summaryMsg = $this->createCustomerMessage('Total: Rs 500. Reply yes to confirm.', null, null, 'outbound', 'system', now()->subSeconds(3));
        $summaryMsg->update([
            'status' => 'sent',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
        ]);
        $guard->markPromptIssued($this->conversation, (string) $summaryMsg->id, $snapshot['snapshot_id'], now()->subSeconds(2));

        $confirmMsg = $this->createCustomerMessage('yes confirm', null, null, 'inbound', 'customer', now()->addSecond());
        $this->assertTrue($guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, $canonicalParams));

        $order = $service->createFromCart($this->business->id, $this->conversation->id, $canonicalParams);
        $this->assertNotNull($order);
        $this->assertEquals('House 42, Block B, Qasimabad', $order['delivery_address'] ?? null);
    }

    /**
     * FIX 2 Regression — Verified internal authority cannot cross tenant boundaries.
     */
    public function test_verified_internal_authority_cannot_cross_tenant_boundaries(): void
    {
        $bizOther = Business::create([
            'name' => 'Other Restaurant',
            'slug' => 'other-restaurant-'.Str::random(6),
            'phone' => '+923009999999',
            'currency' => 'PKR',
            'status' => 'active',
        ]);
        $convOther = Conversation::create([
            'business_id' => $bizOther->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'customer_identifier' => '+923008888888',
            'status' => 'active',
        ]);

        $authContextThisBiz = ServerIssuedAuthorizationContext::issue(
            (string) $this->business->id,
            (string) $this->conversation->id,
            ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
        );

        // Verification for other business/conversation fails closed
        $this->assertFalse(
            $authContextThisBiz->verify(
                (string) $bizOther->id,
                (string) $convOther->id,
                ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
            )
        );

        $grounder = app(DeliveryAddressGrounder::class);
        $cartOther = Cart::create([
            'business_id' => $bizOther->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $convOther->id,
            'status' => 'active',
            'currency' => 'PKR',
        ]);

        $isProven = $grounder->verifyProvenanceEvidence(
            $convOther,
            $cartOther,
            null,
            'Some Address',
            DeliveryAddressGrounder::SOURCE_TRUSTED_PROGRAMMATIC,
            null,
            $authContextThisBiz
        );
        $this->assertFalse($isProven);
    }

    /**
     * FIX 2 Regression — Trusted address provenance does not skip final customer consent.
     */
    public function test_trusted_address_provenance_does_not_skip_final_customer_consent(): void
    {
        $cart = $this->createActiveCartWithItem();
        $service = app(RestaurantOrderService::class);

        $authContext = ServerIssuedAuthorizationContext::issue(
            (string) $this->business->id,
            (string) $this->conversation->id,
            ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
        );

        // createFromCart without customer confirmation fails closed
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FINAL_CONFIRMATION_REQUIRED');

        $service->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Internal Warehouse 5',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_TRUSTED_PROGRAMMATIC,
                'payment_method' => 'cod',
            ],
            null,
            $authContext
        );
    }

    /**
     * Integration test: Bot selects COD through Create_Order prepare (Pickup),
     * summary is generated and issued, then separate inbound confirm creates exactly one order.
     */
    public function test_bot_prepares_pickup_cod_summary_and_customer_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
        $this->conversation->update([
            'metadata' => array_merge($this->conversation->metadata ?? [], [
                'fulfillment_type' => 'pickup',
                'is_test' => true,
            ]),
        ]);
        app(CustomerChoiceGrounder::class)->storePendingPaymentSelection(
            $this->conversation,
            app(BusinessPaymentMethodService::class)->getEnabledMethods($this->business)
        );

        $inboundPaymentMsg = $this->createCustomerMessage(
            'cod',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->subSeconds(2)
        );

        // Run the job with a bot decision to prepare the checkout snapshot.
        (new ProcessConversationMessage($this->conversation->id, $inboundPaymentMsg->id))
            ->handle($this->semanticPaymentPreparationEngine('pickup', 'cod'));
        $this->conversation->refresh();

        // Verify summary message was created and prompt marked issued
        $guard = app(OrderConfirmationGuard::class);
        $pending = $guard->getPending($this->conversation);
        $this->assertNotNull($pending);
        $this->assertEquals(OrderConfirmationGuard::STATE_AWAITING, $pending['state']);
        $this->assertTrue($pending['prompt_issued']);
        $this->assertNotEmpty($pending['prompt_snapshot_id']);
        $this->assertNotEmpty($pending['prompt_message_id']);
        $this->assertEquals('pickup', $pending['fulfillment_type']);
        $this->assertEquals('cod', $pending['payment_method']);
        $this->assertEquals(0, $pending['delivery_fee']);

        // Verify outbound message was created with checkout_summary_snapshot_id metadata
        $summaryMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('id', $pending['prompt_message_id'])
            ->first();
        $this->assertNotNull($summaryMsg);
        $this->assertEquals('outbound', $summaryMsg->direction);
        $this->assertEquals($pending['snapshot_id'], $summaryMsg->metadata['checkout_summary_snapshot_id'] ?? null);
        $this->assertTrue($summaryMsg->metadata['is_checkout_summary'] ?? false);
        $this->assertEquals(0, RestaurantOrder::count());

        // Step 2: Customer sends separate inbound confirmation
        $inboundConfirmMsg = $this->createCustomerMessage(
            'haan confirm kar do',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->addSecond()
        );

        (new ProcessConversationMessage($this->conversation->id, $inboundConfirmMsg->id))->handle($this->semanticConfirmationEngine());
        $this->conversation->refresh();

        // Assert exactly one order is created
        $this->assertEquals(1, RestaurantOrder::count());
        $order = RestaurantOrder::first();
        $this->assertEquals('new', $order->status);
        $this->assertEquals('pickup', $order->fulfillment_type);
        $this->assertEquals('cod', $order->payment_method);
        $this->assertEquals(0, (float) $order->delivery_fee);
        $this->assertEquals(500.0, (float) $order->total);
    }

    /**
     * Integration test: Bot selects JazzCash through Create_Order prepare (Delivery with grounded address),
     * summary is generated and issued, then separate inbound confirm creates exactly one delivery order.
     */
    public function test_bot_prepares_delivery_jazzcash_summary_and_customer_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        $addrMsg = $this->createCustomerMessage(
            'House 42, Block B, Qasimabad',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->subSeconds(4)
        );

        $grounder->persistWorkflowAddress(
            $this->conversation,
            'House 42, Block B, Qasimabad',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $addrMsg->id
        );

        $this->conversation->update([
            'metadata' => array_merge($this->conversation->metadata ?? [], [
                'fulfillment_type' => 'delivery',
                'is_test' => true,
            ]),
        ]);
        app(CustomerChoiceGrounder::class)->storePendingPaymentSelection(
            $this->conversation,
            app(BusinessPaymentMethodService::class)->getEnabledMethods($this->business)
        );

        $inboundPaymentMsg = $this->createCustomerMessage(
            'jazzcash',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->subSeconds(2)
        );

        (new ProcessConversationMessage($this->conversation->id, $inboundPaymentMsg->id))
            ->handle($this->semanticPaymentPreparationEngine('delivery', 'jazzcash', 'House 42, Block B, Qasimabad'));
        $this->conversation->refresh();

        $guard = app(OrderConfirmationGuard::class);
        $pending = $guard->getPending($this->conversation);
        $this->assertNotNull($pending);
        $this->assertEquals(OrderConfirmationGuard::STATE_AWAITING, $pending['state']);
        $this->assertTrue($pending['prompt_issued']);
        $this->assertEquals('delivery', $pending['fulfillment_type']);
        $this->assertEquals('jazzcash', $pending['payment_method']);
        $this->assertEquals('House 42, Block B, Qasimabad', $pending['delivery_address']);
        $this->assertEquals(100, $pending['delivery_fee']);

        // Step 2: Customer sends separate inbound confirmation
        $inboundConfirmMsg = $this->createCustomerMessage(
            'confirm',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->addSecond()
        );

        (new ProcessConversationMessage($this->conversation->id, $inboundConfirmMsg->id))->handle($this->semanticConfirmationEngine());
        $this->conversation->refresh();

        // Assert exactly one order is created
        $this->assertEquals(1, RestaurantOrder::count());
        $order = RestaurantOrder::first();
        $this->assertEquals('new', $order->status);
        $this->assertEquals('delivery', $order->fulfillment_type);
        $this->assertEquals('jazzcash', $order->payment_method);
        $this->assertEquals('House 42, Block B, Qasimabad', $order->delivery_address);
        $this->assertEquals(100, (float) $order->delivery_fee);
        $this->assertEquals(600.0, (float) $order->total);

        $replay = app(CreateOrderTool::class)->execute(['checkout_action' => 'confirm'], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_message_id' => $inboundConfirmMsg->id,
            'incoming_text' => $inboundConfirmMsg->content,
        ]);
        $this->assertTrue($replay['success']);
        $this->assertSame('03007654321', $replay['payment_details']['account_number'] ?? null);
    }

    /**
     * Integration test: Outbound WhatsApp dispatch failure in payment interceptor leaves confirmation unauthorized.
     */
    public function test_checkout_summary_dispatch_failure_leaves_confirmation_unauthorized(): void
    {
        $this->createActiveCartWithItem();
        \App\Models\WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'transport' => 'baileys',
            'status' => 'connected',
            'phone_number' => '923001234567',
        ]);
        // Configure conversation without valid recipient targets and not in test mode
        $this->conversation->update([
            'channel' => 'whatsapp',
            'canonical_reply_jid' => null,
            'remote_jid' => null,
            'metadata' => [
                'fulfillment_type' => 'pickup',
                'is_test' => false,
                'transport' => 'whatsapp',
            ],
        ]);
        $this->customer->update([
            'phone' => null,
            'whatsapp_jid' => null,
        ]);
        app(CustomerChoiceGrounder::class)->storePendingPaymentSelection(
            $this->conversation,
            app(BusinessPaymentMethodService::class)->getEnabledMethods($this->business)
        );

        $inboundPaymentMsg = $this->createCustomerMessage(
            'cod',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->subSeconds(2)
        );

        (new ProcessConversationMessage($this->conversation->id, $inboundPaymentMsg->id))
            ->handle($this->semanticPaymentPreparationEngine('pickup', 'cod'));
        $this->conversation->refresh();

        $guard = app(OrderConfirmationGuard::class);
        $pending = $guard->getPending($this->conversation);
        $this->assertNotNull($pending);
        $this->assertFalse($pending['prompt_issued']);
        $this->assertTrue($pending['prompt_issuance_failed'] ?? false);

        // Outbound summary message was marked failed
        $summaryMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();
        $this->assertNotNull($summaryMsg);
        $this->assertEquals('failed', $summaryMsg->status);

        // Customer attempts to confirm
        $inboundConfirmMsg = $this->createCustomerMessage(
            'confirm',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->addSecond()
        );

        (new ProcessConversationMessage($this->conversation->id, $inboundConfirmMsg->id))->handle($this->dummyEngine());
        $this->conversation->refresh();

        // Zero orders created
        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * An unrelated bot reply (e.g. cart read) does not mark checkout issued.
     */
    public function test_unrelated_bot_reply_does_not_mark_checkout_issued(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg = $this->createCustomerMessage('Order now', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(5));
        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'pickup',
            'delivery_address' => 'Pickup / Counter',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        $pending = $guard->getPending($this->conversation);
        $this->assertFalse($pending['prompt_issued']);

        // Customer sends cart read query: "cart dikhao"
        $cartReadMsg = $this->createCustomerMessage(
            'cart dikhao',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->subSeconds(2)
        );

        (new ProcessConversationMessage($this->conversation->id, $cartReadMsg->id))->handle($this->dummyEngine());

        // Pending confirmation is still unissued
        $pendingAfter = $guard->getPending($this->conversation);
        $this->assertFalse($pendingAfter['prompt_issued']);
        $this->assertNull($pendingAfter['prompt_snapshot_id'] ?? null);

        // Attempting to confirm fails closed
        $confirmMsg = $this->createCustomerMessage('confirm', $this->conversation, $this->business, 'inbound', 'customer', now()->addSecond());
        (new ProcessConversationMessage($this->conversation->id, $confirmMsg->id))->handle($this->dummyEngine());

        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Unit & Guard test: Wrong snapshot ID cannot mark prompt issued.
     */
    public function test_wrong_snapshot_id_cannot_mark_issuance(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg = $this->createCustomerMessage('Order', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(5));
        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'pickup',
            'delivery_address' => 'Pickup / Counter',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        $summaryMsg = $this->createCustomerMessage('Order summary', $this->conversation, $this->business, 'outbound', 'ai', now()->subSeconds(2));
        $summaryMsg->update([
            'status' => 'sent',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => 'different-snapshot-uuid',
            ],
        ]);

        // Mismatched snapshot ID in argument
        try {
            $guard->markPromptIssued($this->conversation, (string) $summaryMsg->id, 'wrong-snapshot-id');
            $this->fail('Expected InvalidArgumentException for mismatched snapshot ID');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('STALE_FINAL_CONFIRMATION', $e->getMessage());
        }

        // Matching snapshot argument but mismatched message metadata snapshot ID
        try {
            $guard->markPromptIssued($this->conversation, (string) $summaryMsg->id, $snapshot['snapshot_id']);
            $this->fail('Expected InvalidArgumentException for unverified outbound message metadata snapshot');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('UNVERIFIED_PROMPT_MESSAGE', $e->getMessage());
        }
    }

    /**
     * Integration test: A summary for an obsolete snapshot cannot authorize an order.
     */
    public function test_obsolete_snapshot_summary_cannot_authorize_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $prepMsg1 = $this->createCustomerMessage('Order 1', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(10));
        $snapshot1 = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'pickup',
            'delivery_address' => 'Pickup / Counter',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg1->id);

        // Summary 1 is issued for snapshot 1
        $summaryMsg1 = $this->createCustomerMessage('Summary 1', $this->conversation, $this->business, 'outbound', 'ai', now()->subSeconds(8));
        $summaryMsg1->update([
            'status' => 'sent',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshot1['snapshot_id'],
            ],
        ]);
        $guard->markPromptIssued($this->conversation, (string) $summaryMsg1->id, $snapshot1['snapshot_id'], now()->subSeconds(8));

        // Order is modified (e.g. extra item added, preparing a new snapshot 2)
        $prepMsg2 = $this->createCustomerMessage('Add extra drink and order', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(4));
        $snapshot2 = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'pickup',
            'delivery_address' => 'Pickup / Counter',
            'payment_method' => 'cod',
            'notes' => 'Extra spicy',
        ], (string) $prepMsg2->id);

        $this->assertNotEquals($snapshot1['snapshot_id'], $snapshot2['snapshot_id']);
        $pending = $guard->getPending($this->conversation);
        $this->assertFalse($pending['prompt_issued']);

        // Customer attempts to confirm before snapshot 2 summary is issued
        $confirmMsg = $this->createCustomerMessage('haan confirm kar do', $this->conversation, $this->business, 'inbound', 'customer', now()->addSecond());
        (new ProcessConversationMessage($this->conversation->id, $confirmMsg->id))->handle($this->dummyEngine());

        // Order was NOT created
        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Mandatory security negative tests covering P0 order confirmation bypass requirements.
     */
    public function test_mandatory_security_negative_assertions_for_order_confirmation_bypass(): void
    {
        $service = app(RestaurantOrderService::class);
        $cart = $this->createActiveCartWithItem();

        // 1. Calling createFromCart without pending confirmation or provenance must fail closed
        try {
            $service->createFromCart($this->business->id, $this->conversation->id, [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 4B, Latifabad Unit 7',
                'payment_method' => 'cod',
            ]);
            $this->fail('Expected InvalidArgumentException when calling createFromCart without confirmation');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('FINAL_CONFIRMATION_REQUIRED', $e->getMessage());
        }

        // 2. Supplying is_trusted = true in params must not bypass confirmation
        try {
            $service->createFromCart($this->business->id, $this->conversation->id, [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 4B, Latifabad Unit 7',
                'payment_method' => 'cod',
                'is_trusted' => true,
                'trusted_programmatic_context' => true,
            ]);
            $this->fail('Expected InvalidArgumentException when supplying is_trusted flag in params');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('FINAL_CONFIRMATION_REQUIRED', $e->getMessage());
        }

        // 3. Supplying a customer saved address must not bypass consent
        $this->customer->update(['delivery_address' => 'Flat 4B, Latifabad Unit 7']);
        try {
            $service->createFromCart($this->business->id, $this->conversation->id, [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 4B, Latifabad Unit 7',
                'payment_method' => 'cod',
            ]);
            $this->fail('Expected InvalidArgumentException when supplying customer saved address without confirmation');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('FINAL_CONFIRMATION_REQUIRED', $e->getMessage());
        }

        // 4. Removing delivery_address_source must not bypass authorization
        try {
            $service->createFromCart($this->business->id, $this->conversation->id, [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 4B, Latifabad Unit 7',
                'payment_method' => 'cod',
            ]);
            $this->fail('Expected InvalidArgumentException when delivery_address_source is omitted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('FINAL_CONFIRMATION_REQUIRED', $e->getMessage());
        }

        // 5. Calling from a different business or conversation must fail
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg = $this->createCustomerMessage('1 Zinger Flat 4B, Latifabad Unit 7 cod', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(20));
        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Flat 4B, Latifabad Unit 7',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        $pending = $guard->getPending($this->conversation);
        $pending['created_at'] = now()->subSeconds(15)->toIso8601String();
        $this->conversation->update([
            'metadata' => array_merge($this->conversation->metadata ?? [], [
                'pending_order_confirmation' => $pending,
            ]),
        ]);

        $promptMsg = $this->createCustomerMessage('Summary Prompt', $this->conversation, $this->business, 'outbound', 'system', now()->subSeconds(8));
        $promptMsg->update([
            'status' => 'sent',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
        ]);
        $guard->markPromptIssued($this->conversation, (string) $promptMsg->id, $snapshot['snapshot_id'], now()->subSeconds(8));

        $confirmMsg = $this->createCustomerMessage('ji confirm kar do', $this->conversation, $this->business, 'inbound', 'customer', now()->addSeconds(2));
        $authorized = $guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Flat 4B, Latifabad Unit 7',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
        ]);
        $this->assertTrue($authorized);

        // Cross-business / cross-conversation call must fail
        $otherBiz = \App\Models\Business::create(['name' => 'Other Biz', 'slug' => 'other-biz-'.(string) \Illuminate\Support\Str::uuid(), 'metadata' => ['accept_orders_when_closed' => true]]);
        $otherCart = Cart::create([
            'business_id' => $otherBiz->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
            'status' => 'active',
            'subtotal' => 500,
            'total' => 500,
        ]);
        $firstItem = $cart->items->first();
        \App\Models\CartItem::create([
            'cart_id' => $otherCart->id,
            'menu_item_id' => $firstItem->menu_item_id,
            'item_name_snapshot' => $firstItem->item_name_snapshot,
            'unit_price' => 500,
            'unit_price_snapshot' => 500,
            'quantity' => 1,
            'line_total' => 500,
        ]);

        try {
            $service->createFromCart($otherBiz->id, $this->conversation->id, [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 4B, Latifabad Unit 7',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
                'notes' => null,
            ]);
            $this->fail('Expected InvalidArgumentException for cross-business createFromCart call');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('STALE_FINAL_CONFIRMATION', $e->getMessage());
        }

        // 6. Legitimate authenticated non-AI order creation must still work via ServerIssuedAuthorizationContext
        $nonAiConv = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'system',
            'status' => 'active',
        ]);
        $nonAiCart = Cart::create([
            'business_id' => $this->business->id,
            'conversation_id' => $nonAiConv->id,
            'customer_id' => $this->customer->id,
            'status' => 'active',
            'subtotal' => 500,
            'total' => 500,
        ]);
        $cat = MenuCategory::firstOrCreate(['business_id' => $this->business->id], ['name' => 'Main']);
        $item = MenuItem::create(['business_id' => $this->business->id, 'category_id' => $cat->id, 'name' => 'Non AI Item', 'price' => 500, 'is_available' => true]);
        \App\Models\CartItem::create([
            'cart_id' => $nonAiCart->id,
            'menu_item_id' => $item->id,
            'item_name_snapshot' => $item->name,
            'unit_price' => 500,
            'unit_price_snapshot' => 500,
            'quantity' => 1,
            'line_total' => 500,
        ]);

        $serverAuthContext = ServerIssuedAuthorizationContext::issue($this->business->id, $nonAiCart->conversation_id, ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER);
        $orderRes = $service->createFromCart(
            $this->business->id,
            $nonAiCart->conversation_id,
            [
                'fulfillment_type' => 'pickup',
                'payment_method' => 'cod',
            ],
            'non_ai_idempotency_key_1',
            $serverAuthContext
        );
        $this->assertArrayHasKey('order_number', $orderRes);

        // 7. Repeated confirmed WhatsApp requests create exactly one order
        $idempotencyKey = 'confirmed_order_idempotency_key_123';
        $res1 = $service->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 4B, Latifabad Unit 7',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
                'notes' => null,
            ],
            $idempotencyKey
        );
        $this->assertFalse($res1['is_replay'] ?? false);

        $res2 = $service->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Flat 4B, Latifabad Unit 7',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
                'notes' => null,
            ],
            $idempotencyKey
        );
        $this->assertTrue($res2['is_replay']);
        $this->assertEquals($res1['order_number'], $res2['order_number']);
    }

    /**
     * Mandatory delivery provenance security verification tests:
     * - Forged caller-supplied incoming_text is rejected.
     * - Unverified delivery_address_state.source_text is rejected.
     * - Valid persisted inbound customer message with exact address succeeds.
     * - Outbound AI messages cannot establish address provenance.
     * - Staff messages cannot establish address provenance.
     * - Cross-tenant or cross-conversation messages fail.
     * - Preserved workflow address retains valid original customer-message evidence.
     * - Normal COD and manual-payment checkout still complete successfully.
     */
    public function test_delivery_provenance_mandatory_security_rules(): void
    {
        $grounder = app(DeliveryAddressGrounder::class);
        $cart = $this->createActiveCartWithItem();
        $targetAddress = 'House 123, Street 5, Gulshan Block 4';

        // 1. Forged caller-supplied incoming_text is rejected if no persisted inbound customer message exists
        $isProven1 = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $targetAddress,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            null,
            null,
            $targetAddress
        );
        $this->assertFalse($isProven1, 'Forged caller-supplied incoming_text must be rejected when no DB message exists');

        // 2. Unverified delivery_address_state.source_text alone is rejected
        $this->conversation->update([
            'metadata' => [
                'delivery_address_state' => [
                    'business_id' => (string) $this->business->id,
                    'conversation_id' => (string) $this->conversation->id,
                    'cart_id' => (string) $cart->id,
                    'address' => $targetAddress,
                    'source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                    'source_text' => $targetAddress,
                ],
            ],
        ]);
        $isProven2 = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $targetAddress,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            null
        );
        $this->assertFalse($isProven2, 'Unverified delivery_address_state.source_text must be rejected');

        // 3. Outbound AI messages cannot establish address provenance
        $aiMsg = $this->createCustomerMessage($targetAddress, $this->conversation, $this->business, 'outbound', 'bot');
        $isProven3 = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $targetAddress,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $aiMsg->id
        );
        $this->assertFalse($isProven3, 'Outbound AI messages must not establish address provenance');

        // 4. Staff messages cannot establish address provenance
        $staffMsg = $this->createCustomerMessage($targetAddress, $this->conversation, $this->business, 'inbound', 'agent');
        $isProven4 = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $targetAddress,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $staffMsg->id
        );
        $this->assertFalse($isProven4, 'Staff messages must not establish address provenance');

        // 5. Cross-tenant or cross-conversation messages fail
        $otherBiz = \App\Models\Business::create(['name' => 'Other Biz', 'slug' => 'other-biz-'.(string) \Illuminate\Support\Str::uuid()]);
        $otherConv = Conversation::create(['business_id' => $otherBiz->id, 'customer_id' => $this->customer->id, 'channel' => 'whatsapp', 'status' => 'active']);
        $crossMsg = $this->createCustomerMessage($targetAddress, $otherConv, $otherBiz, 'inbound', 'customer');
        $isProven5 = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $targetAddress,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $crossMsg->id
        );
        $this->assertFalse($isProven5, 'Cross-tenant or cross-conversation messages must fail');

        // 6. Valid persisted inbound customer message with exact address succeeds
        $validMsg = $this->createCustomerMessage('Deliver to ' . $targetAddress, $this->conversation, $this->business, 'inbound', 'customer');
        $isProven6 = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $targetAddress,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $validMsg->id
        );
        $this->assertTrue($isProven6, 'Valid persisted inbound customer message must succeed');

        // 7. Preserved workflow address retains valid original customer-message evidence
        $grounder->persistWorkflowAddress(
            $this->conversation,
            $targetAddress,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $cart->id,
            (string) $validMsg->id,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'Deliver to ' . $targetAddress
        );
        $this->conversation->refresh();
        $isProven7 = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $cart,
            $this->customer,
            $targetAddress,
            DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED,
            null
        );
        $this->assertTrue($isProven7, 'Preserved workflow address with valid customer-message evidence must succeed');

        // 8. Historical-address reuse without current-cart selection is rejected
        $oldHistMsg = $this->createCustomerMessage('Deliver to Old Historical Street 99', $this->conversation, $this->business, 'inbound', 'customer', now()->subHours(2));
        $newCart = Cart::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'status' => 'active',
            'created_at' => now(),
        ]);
        $isProvenHistorical = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $newCart,
            $this->customer,
            'Old Historical Street 99',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            null
        );
        $this->assertFalse($isProvenHistorical, 'Historical address from previous session without current-cart selection must be rejected');

        // 9. Saved address without explicit selection in current-cart workflow is rejected
        $this->customer->update(['delivery_address' => 'House 42, Block B, Qasimabad']);
        $isProvenUnselectedSaved = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $newCart,
            $this->customer,
            'House 42, Block B, Qasimabad',
            DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
            null
        );
        $this->assertFalse($isProvenUnselectedSaved, 'Saved address without explicit selection in current cart workflow must be rejected');

        // 10. Explicit saved-address selection during current cart workflow succeeds
        $selectSavedMsg = $this->createCustomerMessage('purana address use kar lo', $this->conversation, $this->business, 'inbound', 'customer', now());
        $grounder->persistWorkflowAddress(
            $this->conversation,
            'House 42, Block B, Qasimabad',
            DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
            (string) $newCart->id,
            (string) $selectSavedMsg->id,
            DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
            'purana address use kar lo'
        );
        $this->conversation->refresh();
        $isProvenSavedSelection = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $newCart,
            $this->customer,
            'House 42, Block B, Qasimabad',
            DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED,
            null
        );
        $this->assertTrue($isProvenSavedSelection, 'Explicit saved-address selection in current cart workflow must succeed');
    }

    /**
     * Regression test: A historical customer message created only 5 minutes before the cart
     * MUST fail provenance verification without explicit current-cart binding.
     */
    public function test_historical_message_5_minutes_older_than_cart_fails_without_explicit_cart_binding(): void
    {
        $grounder = app(DeliveryAddressGrounder::class);

        // 1. Create a historical message 5 minutes older than the cart
        $recentHistMsg = $this->createCustomerMessage(
            'Deliver to Recent Street 55, Block 8',
            $this->conversation,
            $this->business,
            'inbound',
            'customer',
            now()->subMinutes(5)
        );

        // 2. Create a new active cart at current timestamp
        $recentCart = Cart::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'status' => 'active',
            'created_at' => now(),
        ]);

        // 3. Ensure metadata is not bound to this new cart
        $this->conversation->update([
            'metadata' => array_merge($this->conversation->metadata ?? [], [
                'delivery_address_state' => null,
            ]),
        ]);

        // 4. Verify provenance: must FAIL because message is not explicitly bound to current cart
        $isProvenWithoutBinding = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $recentCart,
            $this->customer,
            'Recent Street 55, Block 8',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            null
        );

        $this->assertFalse(
            $isProvenWithoutBinding,
            'Historical message 5 minutes older than cart MUST fail without explicit current-cart binding'
        );

        // 5. Explicitly bind evidence to the current cart
        $grounder->persistWorkflowAddress(
            $this->conversation,
            'Recent Street 55, Block 8',
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            (string) $recentCart->id,
            (string) $recentHistMsg->id,
            DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'Deliver to Recent Street 55, Block 8'
        );
        $this->conversation->refresh();

        // 6. Verify provenance again: MUST succeed once explicitly bound
        $isProvenWithBinding = $grounder->verifyProvenanceEvidence(
            $this->conversation,
            $recentCart,
            $this->customer,
            'Recent Street 55, Block 8',
            DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED,
            null
        );

        $this->assertTrue(
            $isProvenWithBinding,
            'Explicitly bound evidence for 5-minute-old message MUST succeed for current cart'
        );
    }

    /**
     * Cart Initialization Provenance Boundary Tests:
     * 1. Previous-cart address cannot silently transfer to a new cart.
     * 2. Missing source_message_id cannot be reconstructed from historical messages.
     * 3. Valid explicitly recorded pre-cart address successfully binds to its first cart.
     * 4. Existing active-cart evidence remains unchanged.
     */
    public function test_cart_initialization_provenance_boundary_rules(): void
    {
        $cartService = app(RestaurantCartService::class);
        $grounder = app(DeliveryAddressGrounder::class);

        // 1. Previous-cart address cannot silently transfer to a new cart
        $oldMsg = $this->createCustomerMessage('Deliver to Old Cart Street 100', $this->conversation, $this->business, 'inbound', 'customer');
        $oldCart = Cart::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'status' => 'converted',
        ]);
        $this->conversation->update([
            'metadata' => [
                'delivery_address_state' => [
                    'business_id' => (string) $this->business->id,
                    'conversation_id' => (string) $this->conversation->id,
                    'cart_id' => (string) $oldCart->id,
                    'address' => 'Old Cart Street 100',
                    'source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                    'original_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                    'source_message_id' => (string) $oldMsg->id,
                ],
            ],
        ]);

        $newCart = $cartService->getOrCreateCart((string) $this->business->id, (string) $this->conversation->id);
        $this->conversation->refresh();
        $stateAfterNewCart = $this->conversation->metadata['delivery_address_state'] ?? [];

        $this->assertEquals((string) $oldCart->id, $stateAfterNewCart['cart_id'] ?? null, 'Previous-cart address must not be transferred to a new cart');
        $this->assertFalse(
            $grounder->verifyProvenanceEvidence($this->conversation, $newCart, $this->customer, 'Old Cart Street 100', DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT, null),
            'Previous-cart address evidence must fail verification for a new cart'
        );

        // 2. Missing source_message_id cannot be reconstructed from historical messages
        $histMsg = $this->createCustomerMessage('Deliver to Unreconstructed Street 200', $this->conversation, $this->business, 'inbound', 'customer');
        $this->conversation->update([
            'metadata' => [
                'delivery_address_state' => [
                    'business_id' => (string) $this->business->id,
                    'conversation_id' => (string) $this->conversation->id,
                    'cart_id' => null,
                    'address' => 'Unreconstructed Street 200',
                    'source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                    'original_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                    'source_message_id' => null,
                ],
            ],
        ]);

        $cartService->bindPreCartAddressToCart($this->conversation, $newCart);
        $this->conversation->refresh();
        $stateNoMsg = $this->conversation->metadata['delivery_address_state'] ?? [];

        $this->assertNull($stateNoMsg['cart_id'] ?? null, 'Missing source_message_id must not be bound or reconstructed from historical messages');

        // 3. Valid explicitly recorded pre-cart address successfully binds to its first cart
        $preCartMsg = $this->createCustomerMessage('Deliver to Valid PreCart Street 300', $this->conversation, $this->business, 'inbound', 'customer');
        $this->conversation->update([
            'metadata' => [
                'delivery_address_state' => [
                    'business_id' => (string) $this->business->id,
                    'conversation_id' => (string) $this->conversation->id,
                    'cart_id' => null,
                    'address' => 'Valid PreCart Street 300',
                    'source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                    'original_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                    'source_message_id' => (string) $preCartMsg->id,
                ],
            ],
        ]);

        $cartService->bindPreCartAddressToCart($this->conversation, $newCart);
        $this->conversation->refresh();
        $stateBound = $this->conversation->metadata['delivery_address_state'] ?? [];

        $this->assertEquals((string) $newCart->id, $stateBound['cart_id'] ?? null, 'Valid pre-cart address with explicit source_message_id must bind to its first cart');
        $this->assertTrue(
            $grounder->verifyProvenanceEvidence($this->conversation, $newCart, $this->customer, 'Valid PreCart Street 300', DeliveryAddressGrounder::SOURCE_WORKFLOW_PRESERVED, null),
            'Explicitly bound pre-cart address evidence must succeed for its first cart'
        );

        // 4. Existing active-cart evidence remains unchanged
        $cartService->bindPreCartAddressToCart($this->conversation, $newCart);
        $this->conversation->refresh();
        $stateActiveUnchanged = $this->conversation->metadata['delivery_address_state'] ?? [];

        $this->assertEquals((string) $newCart->id, $stateActiveUnchanged['cart_id'] ?? null);
        $this->assertEquals((string) $preCartMsg->id, $stateActiveUnchanged['source_message_id'] ?? null);
        $this->assertEquals('Valid PreCart Street 300', $stateActiveUnchanged['address'] ?? null);
    }

    /**
     * Saved-Address Checkout Flow Regression Tests:
     * 1. Full saved-address flow with COD: payment message ("COD") does not overwrite address source_message_id ("purana address use kar lo").
     * 2. Full saved-address flow with JazzCash: payment message ("JazzCash") does not overwrite address source_message_id.
     * 3. Explicit customer confirmation creates exactly one order with correct payment method and delivery address.
     * 4. Invalid historical/cross-cart evidence remains rejected.
     */
    public function test_saved_address_checkout_flow_preserves_address_provenance_across_payment_methods(): void
    {
        $savedAddress = 'House 12, Block B, Latifabad';
        $this->customer->update(['delivery_address' => $savedAddress]);
        $this->customer->refresh();

        $guard = app(OrderConfirmationGuard::class);
        $grounder = app(DeliveryAddressGrounder::class);
        $orderService = app(RestaurantOrderService::class);

        // --- 1. COD Saved-Address Checkout Flow ---
        $cartCod = $this->createActiveCartWithItem();

        // Step A: Address selection message
        $msgAddrCod = $this->createCustomerMessage('purana address use kar lo', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(10));

        $grounder->persistWorkflowAddress(
            $this->conversation,
            $savedAddress,
            DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
            (string) $cartCod->id,
            (string) $msgAddrCod->id
        );

        // Step B: Payment selection message ("COD")
        $msgPaymentCod = $this->createCustomerMessage('COD', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(5));

        $paramsCod = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => $savedAddress,
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
            'payment_method' => 'cod',
            'delivery_address_source_message_id' => (string) $msgAddrCod->id,
            'notes' => null,
        ];

        $snapshotCod = $guard->prepare($this->conversation, $cartCod, $paramsCod, (string) $msgPaymentCod->id);

        $this->conversation->refresh();
        $stateCod = $this->conversation->metadata['delivery_address_state'] ?? [];

        // Critical Assertion: Payment message ("COD") MUST NOT overwrite the address selection message ID ("purana address use kar lo")
        $this->assertEquals((string) $msgAddrCod->id, $stateCod['source_message_id'] ?? null, 'Payment selection message must not overwrite address source_message_id');
        $this->assertNotEquals((string) $msgPaymentCod->id, $stateCod['source_message_id'] ?? null);

        // Step C: Prompt issuance & explicit customer confirmation ("confirm order")
        $this->issueCheckoutSummaryPrompt($this->conversation, $snapshotCod, now()->addSecond());
        $msgConfirmCod = $this->createCustomerMessage('confirm order', $this->conversation, $this->business, 'inbound', 'customer', now()->addSeconds(2));

        $authorizedCod = $guard->authorize($this->conversation, (string) $msgConfirmCod->id, $cartCod, $paramsCod);
        $this->assertTrue($authorizedCod, 'COD order confirmation must be authorized');

        $resCod = $orderService->createFromCart(
            (string) $this->business->id,
            (string) $this->conversation->id,
            $paramsCod
        );

        $orderCod = RestaurantOrder::find($resCod['order_id'] ?? null);
        $this->assertInstanceOf(RestaurantOrder::class, $orderCod);
        $this->assertEquals('cod', $resCod['payment_method']);
        $this->assertEquals($savedAddress, $resCod['delivery_address']);
        $this->assertEquals(1, RestaurantOrder::count(), 'Exactly one order must be created for COD saved-address checkout');

        // --- 2. JazzCash Saved-Address Checkout Flow ---
        $cartJazz = $this->createActiveCartWithItem();

        // Step A: Address selection message
        $msgAddrJazz = $this->createCustomerMessage('purana address use kar lo', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(10));

        $grounder->persistWorkflowAddress(
            $this->conversation,
            $savedAddress,
            DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
            (string) $cartJazz->id,
            (string) $msgAddrJazz->id
        );

        // Step B: Payment selection message ("JazzCash")
        $msgPaymentJazz = $this->createCustomerMessage('JazzCash', $this->conversation, $this->business, 'inbound', 'customer', now()->subSeconds(5));

        $paramsJazz = [
            'fulfillment_type' => 'delivery',
            'delivery_address' => $savedAddress,
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
            'payment_method' => 'jazzcash',
            'delivery_address_source_message_id' => (string) $msgAddrJazz->id,
            'notes' => null,
        ];

        $snapshotJazz = $guard->prepare($this->conversation, $cartJazz, $paramsJazz, (string) $msgPaymentJazz->id);

        $this->conversation->refresh();
        $stateJazz = $this->conversation->metadata['delivery_address_state'] ?? [];

        // Critical Assertion: Payment message ("JazzCash") MUST NOT overwrite the address selection message ID ("purana address use kar lo")
        $this->assertEquals((string) $msgAddrJazz->id, $stateJazz['source_message_id'] ?? null, 'JazzCash payment selection message must not overwrite address source_message_id');
        $this->assertNotEquals((string) $msgPaymentJazz->id, $stateJazz['source_message_id'] ?? null);

        // Step C: Prompt issuance & explicit customer confirmation ("confirm order")
        $this->issueCheckoutSummaryPrompt($this->conversation, $snapshotJazz, now()->addSecond());
        $msgConfirmJazz = $this->createCustomerMessage('confirm order', $this->conversation, $this->business, 'inbound', 'customer', now()->addSeconds(2));

        $authorizedJazz = $guard->authorize($this->conversation, (string) $msgConfirmJazz->id, $cartJazz, $paramsJazz);
        $this->assertTrue($authorizedJazz, 'JazzCash order confirmation must be authorized');

        $resJazz = $orderService->createFromCart(
            (string) $this->business->id,
            (string) $this->conversation->id,
            $paramsJazz
        );

        $orderJazz = RestaurantOrder::find($resJazz['order_id'] ?? null);
        $this->assertInstanceOf(RestaurantOrder::class, $orderJazz);
        $this->assertEquals('jazzcash', $resJazz['payment_method']);
        $this->assertEquals($savedAddress, $resJazz['delivery_address']);
        $this->assertEquals(2, RestaurantOrder::count(), 'Exactly two orders created in total (one per cart)');

        // --- 3. Invalid Historical / Cross-Cart Evidence Rejection ---
        $cartInvalid = $this->createActiveCartWithItem();

        // Attempting to verify with a message belonging to a different cart or conversation
        $this->assertFalse(
            $grounder->verifyProvenanceEvidence(
                $this->conversation,
                $cartInvalid,
                $this->customer,
                $savedAddress,
                DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED,
                (string) $msgAddrCod->id // Belongs to $cartCod, not $cartInvalid
            ),
            'Cross-cart message evidence must be rejected'
        );
    }
}
