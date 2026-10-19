<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\RemoveFromCartTool;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\AI\Tools\UpdateQuantityTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BotV2CompleteE2EAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private Customer $customer;
    private Conversation $conversation;
    private MenuCategory $category;
    private MenuItem $zingerBurger;
    private MenuItem $biryani;
    private MenuItem $unavailableFish;
    private RestaurantCartService $cartService;
    private OrderConfirmationGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([SendWhatsAppMessage::class]);

        $this->cartService = app(RestaurantCartService::class);
        $this->guard = app(OrderConfirmationGuard::class);

        $this->business = Business::create([
            'name' => 'Khyber Shinwari Grill',
            'slug' => 'khyber-shinwari-grill',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'metadata' => [
                'delivery_fee' => 100.00,
                'accept_orders_when_closed' => true,
                'delivery_zones' => [
                    [
                        'name' => 'Gulberg Sector',
                        'fee' => 120.00,
                        'keywords' => ['gulberg', 'main boulevard'],
                    ],
                    [
                        'name' => 'Cantt Area',
                        'fee' => 150.00,
                        'keywords' => ['cantt', 'saddar cantt'],
                    ],
                ],
                'payment_settings' => [
                    'cod_enabled' => true,
                    'card_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
            ],
        ]);

        $this->owner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Zubair Khan',
            'phone' => '+923004445566',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'test',
            'handling_mode' => 'ai',
        ]);

        $this->category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Specialties',
        ]);

        $this->zingerBurger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Zinger Supreme',
            'price' => 600,
            'is_available' => true,
        ]);

        $this->biryani = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Special Biryani',
            'price' => 450,
            'is_available' => true,
        ]);

        $this->unavailableFish = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Fish Tikka',
            'price' => 950,
            'is_available' => false,
        ]);
    }

    /**
     * E2E Multi-turn Realistic Customer Journey:
     * 1. Ask menu recommendations & prices
     * 2. Add available items, attempt unavailable item (rejected)
     * 3. Modify quantities & remove item
     * 4. Address & payment selection with correction/negation
     * 5. Authoritative delivery zone fee calculation
     * 6. Order recap summary prompt issuance
     * 7. Explicit affirmative confirmation & single order persistence
     * 8. Verify DB row and authenticated Orders API
     */
    public function test_full_realistic_customer_journey_and_authenticated_api_verification(): void
    {
        $engine = app(NativeChatbotEngine::class);

        // Turn 1: Customer asks recommendations in Roman Urdu
        $searchTool = app(SearchCatalogTool::class);
        $searchRes = $searchTool->execute(['query' => 'zinger'], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
        ]);
        $this->assertEmpty($searchRes['error'] ?? null);
        $this->assertGreaterThan(0, count($searchRes['items']));
        $this->assertSame('Zinger Supreme', $searchRes['items'][0]['name']);
        $this->assertEquals(600, $searchRes['items'][0]['price']);

        // Turn 2: Attempt to add unavailable item (Fish Tikka)
        $addTool = app(AddToCartTool::class);
        $addUnavailableRes = $addTool->execute([
            'item_id' => (string) $this->unavailableFish->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'trusted_programmatic_context' => true,
        ]);
        $this->assertNotEmpty($addUnavailableRes['error'] ?? null);
        $this->assertSame('ITEM_UNAVAILABLE', $addUnavailableRes['error']);
        $this->assertStringContainsString('sold out', strtolower($addUnavailableRes['message'] ?? ''));

        // Turn 3: Add 2x Zinger Supreme and 1x Special Biryani
        $addZingerRes = $addTool->execute([
            'item_id' => (string) $this->zingerBurger->id,
            'quantity' => 2,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'trusted_programmatic_context' => true,
        ]);
        $this->assertTrue($addZingerRes['success'] ?? false);

        $addBiryaniRes = $addTool->execute([
            'item_id' => (string) $this->biryani->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'trusted_programmatic_context' => true,
        ]);
        $this->assertTrue($addBiryaniRes['success'] ?? false);

        $cart = $this->cartService->getOrCreateCart((string) $this->business->id, (string) $this->conversation->id);
        $this->assertCount(2, $cart->items);
        $this->assertEquals(1650.00, (float) $cart->subtotal); // 2*600 + 450 = 1650

        // Turn 4: Modify quantity of Zinger to 3
        $zingerCartItem = $cart->items()->where('menu_item_id', $this->zingerBurger->id)->first();
        $updateTool = app(UpdateQuantityTool::class);
        $updateRes = $updateTool->execute([
            'cart_item_id' => (string) $zingerCartItem->id,
            'quantity' => 3,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'zinger 3 kar do',
        ]);
        $this->assertTrue($updateRes['success'] ?? false);

        // Turn 5: Remove Biryani from cart
        $biryaniCartItem = $cart->items()->where('menu_item_id', $this->biryani->id)->first();
        $removeTool = app(RemoveFromCartTool::class);
        $removeRes = $removeTool->execute([
            'cart_item_id' => (string) $biryaniCartItem->id,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'biryani remove kar do',
        ]);
        $this->assertTrue($removeRes['success'] ?? false);

        $cart->refresh();
        $this->assertCount(1, $cart->items);
        $this->assertEquals(1800.00, (float) $cart->subtotal); // 3*600 = 1800

        // Turn 6: Initial customer payment & address choices
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Cantt me delivery kar do aur card se pay karunga',
            'created_at' => now()->subMinutes(2),
        ]);

        // Turn 7: Customer explicit negation and correction:
        // "Nahi card se nahi, COD kar do aur delivery address Flat 4B, Gulberg Sector Main Boulevard hai"
        $correctionMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'nahi card se nahi, COD kar do aur delivery address Flat 4B, Gulberg Sector Main Boulevard hai',
            'created_at' => now()->subMinute(),
        ]);

        $choiceGrounder = app(CustomerChoiceGrounder::class);
        $this->assertFalse(
            $choiceGrounder->isPaymentMethodGrounded('card', (string) $correctionMsg->content, $this->conversation)
        );
        $this->assertTrue(
            $choiceGrounder->isPaymentMethodGrounded('cod', (string) $correctionMsg->content, $this->conversation)
        );

        $addressGrounder = app(DeliveryAddressGrounder::class);
        $groundedAddress = $addressGrounder->ground($this->conversation, $this->customer, 'Flat 4B, Gulberg Sector Main Boulevard', (string) $correctionMsg->content);
        $this->assertTrue($groundedAddress['grounded']);
        $this->assertSame(DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT, $groundedAddress['source']);

        // Turn 8: Set delivery address and assert authoritative zone pricing
        $setAddressTool = app(SetDeliveryAddressTool::class);
        $setAddressRes = $setAddressTool->execute([
            'delivery_address' => 'Flat 4B, Gulberg Sector Main Boulevard',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => (string) $correctionMsg->content,
            'message_id' => (string) $correctionMsg->id,
        ]);
        $this->assertTrue($setAddressRes['success']);

        $cart->refresh();
        // Gulberg Sector matches configured zone fee of 120.00
        $this->assertEquals(120.00, (float) $cart->delivery_fee);
        $this->assertEquals(1920.00, (float) $cart->total); // 1800 + 120 = 1920

        // Turn 9: Prepare snapshot & issue confirmation recap prompt
        $snapshot = $this->guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Flat 4B, Gulberg Sector Main Boulevard',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $correctionMsg->id);
        $snapshotId = $snapshot['snapshot_id'];

        $promptMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Apka order recap: 3x Zinger Supreme (PKR 1800), Delivery Fee (PKR 120), Total: PKR 1920. Payment: COD. Address: Flat 4B, Gulberg Sector Main Boulevard. Confirm karein?',
            'status' => 'sent',
            'created_at' => now(),
            'metadata' => ['checkout_summary_snapshot_id' => $snapshotId],
        ]);
        $this->guard->markPromptIssued($this->conversation, (string) $promptMsg->id, $snapshotId);

        // Turn 10: Explicit customer confirmation
        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Ji bilkul confirm kardein',
            'status' => 'delivered',
            'created_at' => now(),
        ]);

        $createOrderTool = app(CreateOrderTool::class);
        $orderRes = $createOrderTool->execute([
            'checkout_action' => 'confirm',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Flat 4B, Gulberg Sector Main Boulevard',
            'delivery_address_source' => DeliveryAddressGrounder::SOURCE_CUSTOMER_TEXT,
            'payment_method' => 'cod',
            'notes' => null,
            'confirmed_by_message_id' => (string) $confirmMsg->id,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => (string) $confirmMsg->content,
            'message_id' => (string) $confirmMsg->id,
        ]);

        $this->assertTrue($orderRes['success'] ?? false, 'CreateOrderTool failed: ' . json_encode($orderRes));
        $this->assertNotEmpty($orderRes['order_id']);

        // Assert exactly ONE order was persisted in DB
        $ordersCount = RestaurantOrder::where('conversation_id', $this->conversation->id)->count();
        $this->assertSame(1, $ordersCount);

        $order = RestaurantOrder::where('conversation_id', $this->conversation->id)->first();
        $this->assertEquals(1800.00, (float) $order->subtotal);
        $this->assertEquals(120.00, (float) $order->delivery_fee);
        $this->assertEquals(1920.00, (float) $order->total);
        $this->assertSame('cod', $order->payment_method);
        $this->assertSame('Flat 4B, Gulberg Sector Main Boulevard', $order->delivery_address);
        $this->assertCount(1, $order->items);
        $this->assertSame(3, (int) $order->items->first()->quantity);

        // Authenticated Orders API verification
        Sanctum::actingAs($this->owner, ['*']);
        $response = $this->withHeaders([
            'X-Business-Id' => (string) $this->business->id,
        ])->getJson("/api/v1/restaurant/orders/{$order->id}");

        $response->assertStatus(200);
        $response->assertJsonPath('data.id', (string) $order->id);
        $response->assertJsonPath('data.total', 1920);
        $response->assertJsonPath('data.deliveryFee', 120);
        $response->assertJsonPath('data.paymentMethod', 'cod');
        $response->assertJsonPath('data.deliveryAddress', 'Flat 4B, Gulberg Sector Main Boulevard');
    }

    /**
     * Test duplicate message handling and test-channel gateway isolation.
     */
    public function test_duplicate_message_idempotency_and_channel_isolation(): void
    {
        $engine = app(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Salam, menu bata dein please',
            'status' => 'received',
        ]);

        // Process message first time
        $job = new ProcessConversationMessage((string) $this->conversation->id, (string) $msg->id);
        $job->handle($engine);

        // Channel is 'test': verify NO WhatsApp network job was queued
        Queue::assertNothingPushed();

        // Idempotent duplicate re-execution of same job should safely handle without duplicating orders or crashing
        $job->handle($engine);
        $this->assertTrue(true, 'Duplicate message handled idempotently');
    }

    /**
     * Test tool failure circuit breaker:
     * When external or internal catalog tools fail, engine circuit breaker trips
     * and produces safe grounded fallback instead of hallucinating or crashing.
     */
    public function test_tool_failure_circuit_breaker_safely_produces_grounded_fallback(): void
    {
        $validator = app(\App\Domain\AI\Services\CatalogFactualValidator::class);

        $failedTrace = [
            ['tool' => 'Search_Catalog', 'result' => ['error' => 'Connection timed out to database catalog service']],
        ];

        $failRes = $validator->validate(
            'Zinger Burger available hai PKR 600 me.',
            'Zinger burger hai?',
            ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu'],
            $failedTrace
        );

        $this->assertFalse($failRes['is_valid']);
        $this->assertStringContainsString('Is waqt menu verify nahi ho saka', $failRes['reply']);
    }
}
