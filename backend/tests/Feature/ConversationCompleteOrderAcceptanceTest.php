<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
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
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppGatewayEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Controlled automated E2E integration test converted from the verified complete-conversation acceptance runner.
 *
 * Exercises continuous multi-turn ordering flow:
 * 1. Greeting & catalog browse
 * 2. Multi-item cart with variants and add-ons
 * 3. Delivery address provenance & zone fee resolution
 * 4. Checkout summary prompt issuance (OrderConfirmationGuard STATE_AWAITING)
 * 5. Explicit customer confirmation & single persisted order with correct financial breakdown
 * 6. Duplicate confirmation replay protection
 */
class ConversationCompleteOrderAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private WhatsAppConnection $connection;
    private Customer $customer;
    private Conversation $conversation;
    private MenuItem $pizza;
    private MenuItemVariant $pizzaLarge;
    private MenuItemAddOn $extraCheese;
    private MenuItem $lemonade;

    /**
     * Captured outbound WhatsApp messages from the controlled fake gateway.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $outboundDispatches = [];

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Controlled Fake WhatsApp Gateway
        $this->outboundDispatches = [];
        $fakeGateway = new class($this->outboundDispatches) implements WhatsAppGateway {
            public function __construct(public array &$dispatches) {}
            public function connect(WhatsAppConnection $c): array { return ['status' => 'connected']; }
            public function disconnect(WhatsAppConnection $c): bool { return true; }
            public function reconnect(WhatsAppConnection $c): array { return ['status' => 'connected']; }
            public function sendMessage(WhatsAppConnection $c, string $to, string $text, array $options = []): array {
                $msgId = 'BAE5_E2E_' . Str::random(10);
                $this->dispatches[] = [
                    'to' => $to,
                    'text' => $text,
                    'client_message_id' => $options['client_message_id'] ?? null,
                    'message_id' => $msgId,
                    'options' => $options,
                ];
                return ['success' => true, 'message_id' => $msgId];
            }
            public function getConnectionStatus(WhatsAppConnection $c): string { return 'connected'; }
        };
        $this->app->instance(WhatsAppGateway::class, $fakeGateway);

        // 2. Isolated Test Business & Feature Overrides
        $this->business = Business::create([
            'name' => 'Pizza Pilot Staging Acceptance',
            'slug' => 'pizza-pilot-staging-' . Str::random(6),
            'type' => 'restaurant',
            'city' => 'Islamabad',
            'currency' => 'PKR',
            'is_active' => true,
            'plan' => 'enterprise',
            'ai_enabled' => true,
            'metadata' => [
                'plan' => 'enterprise',
                'ai_active' => true,
                'ai_enabled' => true,
                'feature_overrides' => [
                    'ai_bot' => true,
                    'ai_ordering' => true,
                    'order_placement' => true,
                    'catalog_sync' => true,
                    'baileys_gateway' => true,
                ],
                'accept_orders_when_closed' => true,
                'delivery_fee' => 150,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
                'delivery_zones' => [
                    [
                        'id' => 'zone_f7',
                        'name' => 'F-7 Islamabad',
                        'fee' => 150,
                        'min_order' => 500,
                        'keywords' => ['f-7', 'f-7/2', 'islamabad'],
                    ],
                ],
            ],
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => 'session_' . $this->business->id,
            'status' => 'connected',
            'phone_number' => '+923009988111',
            'transport' => 'baileys',
        ]);

        // 3. Catalog Seed
        $catPizza = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Pizzas',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $catDrinks = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Beverages',
            'sort_order' => 2,
            'is_active' => true,
        ]);

        $this->pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $catPizza->id,
            'name' => 'Chicken Tikka Pizza',
            'description' => 'Smoked tikka chunks with onions and special sauce',
            'price' => 1200,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'name' => 'Small',
            'price_override' => 800,
            'sort_order' => 1,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'name' => 'Medium',
            'price_override' => 1200,
            'sort_order' => 2,
        ]);

        $this->pizzaLarge = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'name' => 'Large',
            'price_override' => 1800,
            'sort_order' => 3,
        ]);

        $this->extraCheese = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'name' => 'Extra Cheese',
            'price' => 200,
            'is_available' => true,
        ]);

        $this->lemonade = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $catDrinks->id,
            'name' => 'Mint Lemonade',
            'description' => 'Chilled fresh mint with lemon',
            'price' => 350,
            'is_available' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Acceptance Customer',
            'phone' => '+923005544332',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923005544332@s.whatsapp.net',
            'handling_mode' => 'ai',
            'metadata' => [],
        ]);
    }

    /**
     * Dispatches an inbound webhook message and runs the synchronous turn worker.
     */
    private function executeInboundTurn(string $text): Message
    {
        $this->travel(1)->seconds();

        $gatewaySecret = config('services.whatsapp_gateway.secret') ?: 'dev_gateway_secret_12345';
        $eventId = 'evt_' . Str::random(12);
        $wamid = 'wamid_' . Str::random(12);

        $payload = [
            'event_id' => $eventId,
            'event_type' => 'message.received',
            'session_id' => $this->connection->session_id,
            'connection_id' => (string) $this->connection->id,
            'occurred_at' => now()->toIso8601String(),
            'payload' => [
                'whatsapp_message_id' => $wamid,
                'remote_jid' => $this->conversation->remote_jid,
                'from_phone' => $this->customer->phone,
                'text' => $text,
                'content' => $text,
                'message_type' => 'text',
                'raw' => [
                    'key' => [
                        'remoteJid' => $this->conversation->remote_jid,
                        'fromMe' => false,
                        'id' => $wamid,
                    ],
                    'message' => [
                        'conversation' => $text,
                    ],
                    'messageTimestamp' => time(),
                ],
            ],
        ];

        $response = $this->postJson('/api/internal/v1/whatsapp/events', $payload, [
            'X-Gateway-Secret' => $gatewaySecret,
        ]);

        $response->assertStatus(200);

        // Fetch ingested inbound message and process turn
        $inboundMessage = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'inbound')
            ->latest('created_at')
            ->firstOrFail();

        $engine = $this->app->make(NativeChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation->id, $inboundMessage->id))->handle($engine);

        return $inboundMessage;
    }

    /**
     * Binds a controlled deterministic LLM client for testing.
     *
     * @param array<int, AiLlmResponse> $stepResponses
     */
    private function bindControlledLlm(array $stepResponses): void
    {
        $fakeLlm = new class($stepResponses) implements AiLlmClient {
            private int $step = 0;
            /**
             * @param array<int, AiLlmResponse> $responses
             */
            public function __construct(private array $responses) {}

            public function generateContent(
                array $messages,
                array $tools = [],
                ?string $systemInstruction = null,
                ?AiProviderCallContext $meteringContext = null
            ): AiLlmResponse {
                $idx = $this->step;
                $this->step++;
                return $this->responses[$idx] ?? new AiLlmResponse(text: 'Aap ka shukriya.', toolCalls: []);
            }

            public function getModel(): string { return 'test-controlled-fake-llm'; }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
    }

    /**
     * Verifies the complete 6-turn ordering conversation lifecycle.
     */
    public function test_complete_continuous_ordering_conversation_flow(): void
    {
        // -------------------------------------------------------------
        // TURN 1: Inbound Greeting & Menu Request
        // -------------------------------------------------------------
        $this->bindControlledLlm([
            new AiLlmResponse(
                text: null,
                toolCalls: [new AiToolCallDTO('Search_Catalog', ['query' => 'menu'], 'call_search_1')]
            ),
            new AiLlmResponse(
                text: "Assalam o Alaikum! OrderPilot Pizza mein khushamdeed.\nMenu mein Chicken Tikka Pizza aur Mint Lemonade shamil hain. Aap kya mangwana chahenge?",
                toolCalls: []
            ),
        ]);

        $this->executeInboundTurn("Assalam o Alaikum, menu dekhna hai");

        $outMsg1 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('created_at')
            ->firstOrFail();

        $this->assertStringContainsString('Chicken Tikka Pizza', $outMsg1->content);

        // -------------------------------------------------------------
        // TURN 2: Multi-Item Order (Variant + Addon)
        // -------------------------------------------------------------
        $this->bindControlledLlm([
            new AiLlmResponse(
                text: null,
                toolCalls: [
                    new AiToolCallDTO('Add_To_Cart', [
                        'item_id' => $this->pizza->id,
                        'quantity' => 2,
                        'variant_id' => 'Large',
                        'add_ons' => ['Extra Cheese'],
                    ], 'call_add_pizza'),
                    new AiToolCallDTO('Add_To_Cart', [
                        'item_id' => $this->lemonade->id,
                        'quantity' => 1,
                    ], 'call_add_drink'),
                ]
            ),
            new AiLlmResponse(
                text: "2 Large Chicken Tikka Pizza with Extra Cheese aur 1 Mint Lemonade aap ke cart mein add kar diye hain. Meharbani farma kar delivery address share karein.",
                toolCalls: []
            ),
        ]);

        $this->executeInboundTurn("2 Chicken Tikka Pizza Large chahiye Extra Cheese ke sath aur 1 Mint Lemonade");

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->firstOrFail();

        $this->assertSame(2, $cart->items()->count());
        $this->assertEquals(3, (int) $cart->items()->sum('quantity'));
        // 2 * (1800 + 200) + 350 = 4350
        $this->assertEquals(4350.0, (float) $cart->subtotal);

        // -------------------------------------------------------------
        // TURN 3: Delivery Address Provenance & Zone Fee
        // -------------------------------------------------------------
        $this->bindControlledLlm([
            new AiLlmResponse(
                text: null,
                toolCalls: [
                    new AiToolCallDTO('Set_Delivery_Address', [
                        'delivery_address' => 'House 42, Street 10, F-7/2, Islamabad',
                    ], 'call_set_addr'),
                ]
            ),
            new AiLlmResponse(
                text: "Aap ka delivery address House 42, Street 10, F-7/2, Islamabad note kar liya hai. Delivery charges PKR 150 hain. Summary check karein?",
                toolCalls: []
            ),
        ]);

        $this->executeInboundTurn("Mera address House 42, Street 10, F-7/2, Islamabad hai");

        $this->conversation->refresh();
        $deliveryState = $this->conversation->metadata['delivery_address_state'] ?? [];
        $this->assertNotEmpty($deliveryState);
        $this->assertStringContainsString('F-7/2, Islamabad', $deliveryState['address'] ?? '');

        // -------------------------------------------------------------
        // TURN 4: Checkout Summary Prompt (OrderConfirmationGuard)
        // -------------------------------------------------------------
        $this->bindControlledLlm([
            new AiLlmResponse(
                text: null,
                toolCalls: [
                    new AiToolCallDTO('Create_Order', [
                        'fulfillment_type' => 'delivery',
                        'delivery_address' => 'House 42, Street 10, F-7/2, Islamabad',
                        'payment_method' => 'cod',
                    ], 'call_create_order_summary'),
                ]
            ),
            new AiLlmResponse(
                text: "Aap ka order summary:\n- 2x Chicken Tikka Pizza Large (Extra Cheese)\n- 1x Mint Lemonade\nSubtotal: PKR 4,350\nDelivery: PKR 150\nTotal: PKR 4,500 (Cash on Delivery)\nKya main order confirm kar doon?",
                toolCalls: []
            ),
        ]);

        $this->executeInboundTurn("COD pe summary bata kar confirm karein");

        $guard = $this->app->make(OrderConfirmationGuard::class);
        $pending = $guard->getPending($this->conversation->fresh());

        $this->assertNotNull($pending);
        $this->assertSame(OrderConfirmationGuard::STATE_AWAITING, $pending['state']);
        $this->assertTrue((bool) ($pending['prompt_issued'] ?? false));
        $this->assertEquals(4500.0, (float) $pending['total']);

        // -------------------------------------------------------------
        // TURN 5: Explicit Confirmation & Single Persisted Order
        // -------------------------------------------------------------
        $this->executeInboundTurn("ji bilkul confirm");

        $orders = RestaurantOrder::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->get();

        $this->assertCount(1, $orders);
        $order = $orders->first();

        $this->assertEquals(4500.0, (float) $order->total);
        $this->assertEquals(4350.0, (float) $order->subtotal);
        $this->assertEquals(150.0, (float) $order->delivery_fee);
        $this->assertSame('delivery', $order->fulfillment_type);
        $this->assertSame('cod', strtolower($order->payment_method));

        // Outbound reply must contain order number and link to conversation
        $outMsg5 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('created_at')
            ->firstOrFail();

        $this->assertStringContainsString($order->order_number, $outMsg5->content);
        $this->assertSame($this->conversation->id, $outMsg5->conversation_id);

        // -------------------------------------------------------------
        // TURN 6: Duplicate Confirmation / Replay Protection
        // -------------------------------------------------------------
        $this->executeInboundTurn("ji bilkul confirm");

        $ordersAfterReplay = RestaurantOrder::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->count();

        $this->assertSame(1, $ordersAfterReplay, 'Duplicate confirmation must never create a second order');
    }
}
