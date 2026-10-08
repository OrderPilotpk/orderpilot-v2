<?php

namespace Tests\Feature;

use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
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

    /**
     * Test A1: No final customer confirmation -> zero orders created.
     */
    public function test_no_final_confirmation_results_in_zero_orders(): void
    {
        $cart = $this->createActiveCartWithItem();
        $tool = app(CreateOrderTool::class);

        // Step 1: LLM/checkout tool is invoked with customer address text. Prepares confirmation, no order created.
        $step1 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'House 42, Block B, Qasimabad, pay COD',
            'trusted_programmatic_context' => false,
        ]);

        $this->assertFalse($step1['success'] ?? true);
        $this->assertEquals('FINAL_CONFIRMATION_REQUIRED', $step1['error']);
        $this->assertTrue($step1['confirmation_required']);
        $this->assertEquals(0, RestaurantOrder::count());

        // Step 2: Unrelated customer message "Bhejo de2" is NOT an explicit confirmation. No order created.
        $step2 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'Bhejo de2',
            'trusted_programmatic_context' => false,
        ]);

        $this->assertFalse($step2['success'] ?? true);
        $this->assertEquals('FINAL_CONFIRMATION_REQUIRED', $step2['error']);
        $this->assertTrue($step2['confirmation_required']);
        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Test A2: Explicit final confirmation bound to pending checkout -> exactly one order.
     */
    public function test_explicit_final_confirmation_creates_exactly_one_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $tool = app(CreateOrderTool::class);

        // Step 1: Tool call returns confirmation required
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

        // Step 2: Customer responds with explicit confirmation "ha confirm kar do"
        $step2 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Block B, Qasimabad',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'ha confirm kar do',
            'incoming_message_id' => (string) Str::uuid(),
        ]);

        $this->assertTrue($step2['success']);
        $this->assertEquals(1, RestaurantOrder::count());
        $order = RestaurantOrder::first();
        $this->assertEquals('new', $order->status);
        $this->assertEquals('cod', $order->payment_method);
    }

    /**
     * Test A3: "ok" without awaiting_final_confirmation state -> zero orders.
     */
    public function test_ok_without_awaiting_final_confirmation_state_creates_zero_orders(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $this->assertNull($guard->getPending($this->conversation));

        $isConfirmed = $guard->isExplicitConfirmation('ok');
        $this->assertTrue($isConfirmed);

        $authorized = $guard->authorize($this->conversation, (string) Str::uuid(), $cart);
        $this->assertFalse($authorized);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FINAL_CONFIRMATION_REQUIRED');

        app(RestaurantOrderService::class)->createFromCart(
            $this->business->id,
            $this->conversation->id,
            ['fulfillment_type' => 'delivery', 'delivery_address' => 'House 42', 'payment_method' => 'cod']
        );

        $this->assertEquals(0, RestaurantOrder::count());
    }

    /**
     * Test A4: "ok" while in awaiting_final_confirmation state -> order allowed.
     */
    public function test_ok_while_awaiting_final_confirmation_allows_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42, Qasimabad',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
        ]);

        $this->assertTrue($guard->isExplicitConfirmation('ok'));

        $authorized = $guard->authorize($this->conversation, (string) Str::uuid(), $cart);
        $this->assertTrue($authorized);

        $orderData = app(RestaurantOrderService::class)->createFromCart(
            $this->business->id,
            $this->conversation->id,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'House 42, Qasimabad',
                'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
                'payment_method' => 'cod',
            ]
        );

        $this->assertNotNull($orderData['order_id']);
        $this->assertEquals(1, RestaurantOrder::count());
    }

    /**
     * Test A5: Material cart change invalidates old final confirmation.
     */
    public function test_material_cart_change_invalidates_old_final_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
        $guard = app(OrderConfirmationGuard::class);

        $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42',
            'payment_method' => 'cod',
        ]);

        $this->cartService->addItem($cart, $this->item->id, 2);
        $cart->refresh();

        $authorized = $guard->authorize($this->conversation, (string) Str::uuid(), $cart);
        $this->assertFalse($authorized);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('STALE_FINAL_CONFIRMATION');

        app(RestaurantOrderService::class)->createFromCart(
            $this->business->id,
            $this->conversation->id,
            ['fulfillment_type' => 'delivery', 'delivery_address' => 'House 42', 'payment_method' => 'cod']
        );
    }

    /**
     * Test A6: Retried final confirmation returns same order (idempotency).
     */
    public function test_retried_final_confirmation_returns_same_order(): void
    {
        $cart = $this->createActiveCartWithItem();
        $tool = app(CreateOrderTool::class);

        $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'House 42, pay COD',
        ]);

        $msgId = (string) Str::uuid();
        $res1 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'confirm',
            'incoming_message_id' => $msgId,
        ]);

        $res2 = $tool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 42',
            'payment_method' => 'cod',
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'confirm',
            'incoming_message_id' => $msgId,
        ]);

        $this->assertEquals(1, RestaurantOrder::count());
        $this->assertEquals($res1['order_id'], $res2['order_id']);
        $this->assertTrue($res2['is_replay']);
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
     * Test B: Payment selection must NEVER turn pickup into delivery even if saved address exists.
     */
    #[DataProvider('pickupPaymentMethodsProvider')]
    public function test_pickup_with_saved_address_remains_pickup(string $paymentMethod): void
    {
        $cart = $this->createActiveCartWithItem();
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

        $res2 = $tool->execute([
            'fulfillment_type' => 'pickup',
            'payment_method' => $paymentMethod,
        ], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_text' => 'ha confirm',
            'incoming_message_id' => (string) Str::uuid(),
        ]);

        $this->assertTrue($res2['success']);
        $order = RestaurantOrder::first();
        $this->assertEquals('pickup', $order->fulfillment_type);
        $this->assertEquals(0.00, (float) $order->delivery_fee);
    }

    /**
     * Test C1: Delivery address from current customer text is accepted.
     */
    public function test_address_from_current_customer_text_is_accepted(): void
    {
        $cart = $this->createActiveCartWithItem();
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
     * Test C2: Saved address explicitly selected by customer ("wahi address") is accepted.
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
            false
        );

        $this->assertTrue($grounding['grounded']);
        $this->assertEquals('House 42, Block B, Qasimabad', $grounding['address']);
        $this->assertEquals(DeliveryAddressGrounder::SOURCE_SAVED_CONFIRMED, $grounding['source']);
    }

    /**
     * Test C3: Saved address merely existing is NOT automatically authorized without customer selection.
     */
    public function test_saved_address_merely_existing_is_not_automatically_authorized(): void
    {
        $cart = $this->createActiveCartWithItem();
        $grounder = app(DeliveryAddressGrounder::class);

        $grounding = $grounder->ground(
            $this->conversation,
            $this->customer,
            'House 99, Random Street',
            'Khana pack kar do',
            false
        );

        $this->assertFalse($grounding['grounded']);
        $this->assertEquals('DELIVERY_ADDRESS_NOT_GROUNDED', $grounding['error']);
    }

    /**
     * Test C4: LLM-only fabricated address is rejected.
     */
    public function test_llm_fabricated_address_is_rejected(): void
    {
        $cart = $this->createActiveCartWithItem();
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
     * Test D1: Voice input is NOT automatically trusted.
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
            false
        );

        $this->assertFalse($grounding['grounded']);
    }

    /**
     * Test D2: trusted_programmatic_context = true allows programmatic data but requires final customer consent.
     */
    public function test_trusted_programmatic_context_requires_final_confirmation(): void
    {
        $cart = $this->createActiveCartWithItem();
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

    private function createActiveCartWithItem(): Cart
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, $this->item->id, 1);
        return $cart->fresh();
    }
}
