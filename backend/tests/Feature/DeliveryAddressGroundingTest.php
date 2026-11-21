<?php

namespace Tests\Feature;

use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\GetCartTool;
use App\Domain\AI\Tools\GetCurrentOrderTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveryAddressGroundingTest extends TestCase
{
    protected bool $paygFixtureDefaults = true;

    use RefreshDatabase;

    private Business $restaurant;
    private Customer $customer;
    private Conversation $conversation;
    private MenuItem $zinger;
    private AddToCartTool $addToCartTool;
    private GetCartTool $getCartTool;
    private CreateOrderTool $createOrderTool;
    private GetCurrentOrderTool $getCurrentOrderTool;

    protected function setUp(): void
    {
        parent::setUp();

        $this->addToCartTool = app(AddToCartTool::class);
        $this->getCartTool = app(GetCartTool::class);
        $this->createOrderTool = app(CreateOrderTool::class);
        $this->getCurrentOrderTool = app(GetCurrentOrderTool::class);

        $this->restaurant = Business::create([
            'name' => 'Fast Food Central',
            'slug' => 'fast-food-central',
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
                'feature_overrides' => [
                    'order_placement' => true,
                ],
                'delivery_zones' => [
                    [
                        'name' => 'Qasimabad Zone',
                        'fee' => 150.00,
                        'keywords' => ['qasimabad', 'qasimabad phase 1'],
                    ],
                ],
            ],
            'ai_enabled' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->restaurant->id,
            'name' => 'Ali Khan',
            'phone' => '+923111223344',
            'delivery_address' => 'House 465/c, Qasimabad',
            'address' => 'House 465/c, Qasimabad',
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
            'name' => 'Burgers',
        ]);

        $this->zinger = MenuItem::create([
            'business_id' => $this->restaurant->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 650.00,
            'is_available' => true,
        ]);
    }

    /**
     * TARGETED TEST:
     * When customer has a saved address (House 465/c, Qasimabad):
     * 1. Get_Cart returns saved_delivery_address, has_saved_delivery_address = true, exact zone delivery fee (150).
     * 2. Delivery instruction states DO NOT ask for delivery address again.
     */
    public function test_get_cart_exposes_saved_delivery_address_and_prevents_reasking(): void
    {
        $context = [
            'business_id' => (string) $this->restaurant->id,
            'conversation_id' => (string) $this->conversation->id,
            'trusted_programmatic_context' => true,
        ];

        // 1. Add item to cart
        $this->addToCartTool->execute([
            'item_id' => (string) $this->zinger->id,
            'quantity' => 1,
        ], $context);

        // 2. Inspect active cart
        $cartResult = $this->getCartTool->execute([], $context);

        $this->assertEquals(650.00, $cartResult['subtotal']);
        $this->assertEquals(150.00, $cartResult['delivery_fee']); // Qasimabad zone rate
        $this->assertEquals(800.00, $cartResult['total']);
        $this->assertTrue($cartResult['has_saved_delivery_address']);
        $this->assertEquals('House 465/c, Qasimabad', $cartResult['saved_delivery_address']);
        $this->assertEquals('House 465/c, Qasimabad', $cartResult['customer_delivery_address']);
        $this->assertStringContainsString('ALREADY KNOWN & SAVED', $cartResult['delivery_instruction']);
        $this->assertStringContainsString('DO NOT ask the customer', $cartResult['delivery_instruction']);
    }

    /**
     * TARGETED TEST:
     * When an order is created, Get_Current_Order exposes the exact saved delivery_address.
     */
    public function test_get_current_order_exposes_saved_delivery_address(): void
    {
        $authContext = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue(
            (string) $this->restaurant->id,
            (string) $this->conversation->id,
            \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
        );

        $msgInit = \App\Models\Message::create([
            'business_id' => $this->restaurant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 zinger burger delivery to House 465/c, Qasimabad cod pe',
            'status' => 'received',
            'created_at' => now()->subSeconds(10),
        ]);

        $context = [
            'business_id' => (string) $this->restaurant->id,
            'conversation_id' => (string) $this->conversation->id,
            'customer_id' => (string) $this->customer->id,
            'server_auth_context' => $authContext,
            'incoming_text' => '1 zinger burger delivery to House 465/c, Qasimabad cod pe',
            'incoming_message_id' => (string) $msgInit->id,
        ];

        // 1. Add item and create order
        $this->addToCartTool->execute([
            'item_id' => (string) $this->zinger->id,
            'quantity' => 1,
        ], $context);

        $prepRes = $this->createOrderTool->execute([
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'delivery_address' => 'House 465/c, Qasimabad',
        ], $context);

        $snapshotId = $prepRes['snapshot_id'];

        $issuedAt = now();
        $promptMsg = \App\Models\Message::create([
            'business_id' => $this->restaurant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order summary prompt',
            'status' => 'sent',
            'metadata' => ['checkout_summary_snapshot_id' => $snapshotId],
            'created_at' => $issuedAt,
        ]);

        app(\App\Domain\AI\Services\OrderConfirmationGuard::class)->markPromptIssued(
            $this->conversation,
            (string) $promptMsg->id,
            $snapshotId,
            $issuedAt
        );

        $msgConfirm = \App\Models\Message::create([
            'business_id' => $this->restaurant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'status' => 'received',
            'created_at' => $issuedAt->copy()->addSeconds(2),
        ]);

        $context['incoming_message_id'] = (string) $msgConfirm->id;
        $context['incoming_text'] = $msgConfirm->content;

        $orderRes = $this->createOrderTool->execute([
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'delivery_address' => 'House 465/c, Qasimabad',
        ], $context);

        $this->assertTrue($orderRes['success'] ?? false);
        $this->assertEquals('House 465/c, Qasimabad', $orderRes['delivery_address']);

        // 2. Fetch current order
        $currentOrderRes = $this->getCurrentOrderTool->execute([], $context);

        $this->assertTrue($currentOrderRes['found']);
        $this->assertEquals('House 465/c, Qasimabad', $currentOrderRes['delivery_address']);
        $this->assertEquals('House 465/c, Qasimabad', $currentOrderRes['saved_delivery_address']);
        $this->assertTrue($currentOrderRes['has_delivery_address']);
    }
}
