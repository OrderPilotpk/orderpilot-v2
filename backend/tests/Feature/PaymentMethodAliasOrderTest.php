<?php

namespace Tests\Feature;

use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\Restaurant\Services\PaymentMethodResolver;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentMethodAliasOrderTest extends TestCase
{
    protected bool $paygFixtureDefaults = true;

    use RefreshDatabase;

    public function test_esypsa_resolves_to_easypaisa_and_creates_awaiting_receipt_order(): void
    {
        // 1. Resolver normalization assertion
        $canonical = PaymentMethodResolver::resolve('esypsa');
        $this->assertEquals('easypaisa', $canonical);

        $this->assertEquals('easypaisa', PaymentMethodResolver::resolve('easypaisa'));
        $this->assertEquals('easypaisa', PaymentMethodResolver::resolve('easy paisa'));
        $this->assertEquals('easypaisa', PaymentMethodResolver::resolve('easypesa'));
        $this->assertEquals('easypaisa', PaymentMethodResolver::resolve('easypsa'));

        // 2. Setup restaurant, customer, conversation, menu item & cart
        $business = Business::create([
            'name' => 'Burger House Test',
            'slug' => 'burger-house-test',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'plan' => 'Pro',
            'metadata' => [
                'accept_orders_when_closed' => true,
                'delivery_fee' => 120.00,
                'payment_settings' => [
                    'easypaisa' => [
                        'enabled' => true,
                        'account_title' => 'Test Owner',
                        'account_number' => '03001234567',
                    ],
                    'receipt_required' => true,
                ],
            ],
            'ai_enabled' => true,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Customer',
            'phone' => '+923009876543',
            'delivery_address' => 'House 12, Latifabad Unit 7',
            'address' => 'House 12, Latifabad Unit 7',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Burgers',
        ]);

        $menuItem = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 650.00,
            'is_available' => true,
        ]);

        $cart = Cart::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'subtotal' => 650.00,
            'delivery_fee' => 120.00,
            'total' => 770.00,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'menu_item_id' => $menuItem->id,
            'item_name_snapshot' => $menuItem->name,
            'unit_price' => 650.00,
            'quantity' => 1,
            'line_total' => 650.00,
        ]);

        // 3. Execute CreateOrderTool passing typo 'esypsa'
        /** @var CreateOrderTool $tool */
        $tool = app(CreateOrderTool::class);

        $authContext = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue(
            (string) $business->id,
            (string) $conversation->id,
            \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_DELIVERY_PROVENANCE
        );

        $msgInit = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'House 12, Latifabad Unit 7 esypsa',
            'status' => 'received',
            'created_at' => now()->subSeconds(10),
        ]);

        $context = [
            'business_id' => (string) $business->id,
            'conversation_id' => (string) $conversation->id,
            'customer_id' => (string) $customer->id,
            'server_auth_context' => $authContext,
            'incoming_text' => 'House 12, Latifabad Unit 7 esypsa',
            'incoming_message_id' => (string) $msgInit->id,
        ];

        $prepRes = $tool->execute([
            'delivery_address' => 'House 12, Latifabad Unit 7',
            'payment_method' => 'esypsa',
        ], $context);

        $snapshotId = $prepRes['snapshot_id'];

        $issuedAt = now();
        $promptMsg = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order summary prompt',
            'status' => 'sent',
            'metadata' => ['checkout_summary_snapshot_id' => $snapshotId],
            'created_at' => $issuedAt,
        ]);

        app(\App\Domain\AI\Services\OrderConfirmationGuard::class)->markPromptIssued(
            $conversation,
            (string) $promptMsg->id,
            $snapshotId,
            $issuedAt
        );

        $msgConfirm = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'status' => 'received',
            'created_at' => $issuedAt->copy()->addSeconds(2),
        ]);

        $context['incoming_message_id'] = (string) $msgConfirm->id;
        $context['incoming_text'] = $msgConfirm->content;

        $result = $tool->execute([
            'delivery_address' => 'House 12, Latifabad Unit 7',
            'payment_method' => 'esypsa',
        ], $context);

        $this->assertTrue($result['success'] ?? false);
        $this->assertEquals('new', $result['status']);
        $this->assertEquals('awaiting_receipt', $result['payment_status']);
        $this->assertEquals('easypaisa', $result['payment_method']);

        // 4. Verify RestaurantOrder in database
        $order = RestaurantOrder::where('business_id', $business->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals('new', $order->status);
        $this->assertEquals('awaiting_receipt', $order->payment_status);
        $this->assertEquals('easypaisa', $order->payment_method);
        $this->assertEquals(770.00, (float) $order->total);
    }
}
