<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Services\AiResponseSanitizer;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\CreateOrderTool;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StagingBotConversationP0RegressionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Conversation $conversation;

    private Customer $customer;

    private MenuItem $itemBiryani;

    private MenuItem $itemKarahi;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::create([
            'name' => 'Owner',
            'email' => 'owner_'.Str::random(6).'@orderpilot.test',
            'password' => bcrypt('secret123'),
        ]);

        $this->business = Business::create([
            'user_id' => $user->id,
            'name' => 'Staging Desi Restaurant',
            'slug' => 'staging-desi-restaurant-'.Str::random(6),
            'type' => 'restaurant',
            'status' => 'active',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'is_active' => true,
            'phone' => '+923001234567',
            'metadata' => [
                'ai_active' => true,
                'ai_languages' => [
                    'english' => true,
                    'roman_urdu' => true,
                    'urdu' => true,
                ],
                'currency' => 'PKR',
                'delivery_fee' => 0.00,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
                'payment_methods' => [
                    ['code' => 'cod', 'name' => 'Cash on Delivery', 'is_enabled' => true],
                ],
                'accept_orders_when_closed' => true,
            ],
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Test Customer',
            'phone' => '+923009876543',
            'whatsapp_jid' => '923009876543@s.whatsapp.net',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'remote_jid' => '923009876543@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
            'ai_status' => 'idle',
            'metadata' => [
                'is_test' => true,
            ],
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Main Courses',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->itemBiryani = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Biryani',
            'price' => 500.00,
            'is_available' => true,
        ]);

        $this->itemKarahi = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Beef Karahi',
            'price' => 1200.00,
            'is_available' => true,
        ]);
    }

    /**
     * Test 1: Grounded Catalog Recommendations
     * Customer asks: "Aapki sab se achi dish konsi hai?"
     * Model cannot invent fictional dishes (e.g. "Malai Boti") or unproven popularity claims.
     * Response is grounded in canonical dishes and preserves Roman Urdu.
     */
    public function test_catalog_recommendation_never_invents_dish_and_preserves_roman_urdu(): void
    {
        $fakeLlm = new class implements AiLlmClient
        {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                // Hallucinated reply attempting to recommend fictional Malai Boti as best dish
                return new AiLlmResponse(
                    text: 'Hamari sab se achi dish Malai Boti hai, PKR 650 mein available hai!',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-fake-llm';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Aapki sab se achi dish konsi hai?',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(10),
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $job->handle($engine);

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('created_at')
            ->first();

        $this->assertNotNull($outbound);
        // Malai Boti must NOT be in the outbound response
        $this->assertStringNotContainsString('Malai Boti', $outbound->content);
        // Canonical items must be offered as suggestions
        $this->assertStringContainsString('Chicken Biryani', $outbound->content);
        // Must remain in Roman Urdu
        $this->assertStringContainsString('try kar sakte hain', $outbound->content);
    }

    /**
     * TASK 2: Complete Checkout Flow Orchestration
     * Full orchestration regression WITHOUT manually constructing confirmation snapshots:
     * 1. Customer adds 2 items ("2 Chicken Biryani add kar do") via Add_To_Cart
     * 2. Customer provides delivery address ("Mera delivery address Gulshan block 5 hai") via Set_Delivery_Address
     * 3. Customer corrects address ("Nahi, mera address update kar do Gulshan block 13D") via Set_Delivery_Address
     * 4. Customer requests COD checkout ("COD pe order summary bhej do") -> Create_Order naturally returns confirmation_required and summary prompt is dispatched
     * 5. Customer confirms with "han krdo" -> Section 4.1 intercepts, creates exactly 1 order in DB
     * 6. Verify: correct address (Gulshan block 13D), items (2x Chicken Biryani), total (PKR 1,000), payment method (COD), real order number
     * 7. Repeated confirmation ("han krdo") produces 0 duplicates
     * 8. Missing / expired confirmation state does not cause an endless loop
     */
    public function test_complete_checkout_flow_orchestration_without_manual_snapshots(): void
    {
        // TURN 1: Customer selects 2 items
        $llmTurn1 = new class implements AiLlmClient
        {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Add_To_Cart', [
                                'item_name' => 'Chicken Biryani',
                                'quantity' => 2,
                            ], 'call_add_1'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: '2 Chicken Biryani aap ke cart mein add kar di gayi hain. Cart total: PKR 1,000.',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-fake-llm';
            }
        };

        $this->app->instance(AiLlmClient::class, $llmTurn1);
        $engine1 = $this->app->make(NativeChatbotEngine::class);

        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 Chicken Biryani add kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(30),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine1);

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();
        $this->assertNotNull($cart);
        $this->assertEquals(1000.00, (float) $cart->total);
        $this->assertEquals(2, $cart->items->sum('quantity'));

        // TURN 2: Customer provides initial delivery address
        $llmTurn2 = new class implements AiLlmClient
        {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Set_Delivery_Address', [
                                'delivery_address' => 'Gulshan block 5',
                            ], 'call_addr_1'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Aap ka delivery address Gulshan block 5 note kar liya gaya hai.',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-fake-llm';
            }
        };

        $this->app->instance(AiLlmClient::class, $llmTurn2);
        $engine2 = $this->app->make(NativeChatbotEngine::class);

        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Mera delivery address Gulshan block 5 hai',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(24),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg2->id))->handle($engine2);

        $this->assertEquals('Gulshan block 5', $this->conversation->fresh()->metadata['delivery_address_state']['address']);

        // TURN 3: Customer corrects address to Gulshan block 13D
        $llmTurn3 = new class implements AiLlmClient
        {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Set_Delivery_Address', [
                                'delivery_address' => 'Gulshan block 13D',
                            ], 'call_addr_2'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Aap ka address update ho gaya hai: Gulshan block 13D.',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-fake-llm';
            }
        };

        $this->app->instance(AiLlmClient::class, $llmTurn3);
        $engine3 = $this->app->make(NativeChatbotEngine::class);

        $msg3 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Nahi, mera address update kar do Gulshan block 13D',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(18),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg3->id))->handle($engine3);

        $this->assertEquals('Gulshan block 13D', $this->conversation->fresh()->metadata['delivery_address_state']['address']);

        // TURN 4: Customer requests COD checkout summary -> Create_Order naturally returns confirmation_required
        $llmTurn4 = new class implements AiLlmClient
        {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Create_Order', [
                                'fulfillment_type' => 'delivery',
                                'delivery_address' => 'Gulshan block 13D',
                                'payment_method' => 'cod',
                            ], 'call_order_init'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Aap ka order summary: 2 Chicken Biryani (PKR 1,000) + Delivery PKR 0 = Total PKR 1,000 (COD). Delivery address: Gulshan block 13D. Kya main aap ka order confirm kar doon?',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-fake-llm';
            }
        };

        $this->app->instance(AiLlmClient::class, $llmTurn4);
        $engine4 = $this->app->make(NativeChatbotEngine::class);

        $msg4 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'COD pe order summary bhej do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(12),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg4->id))->handle($engine4);

        // Verify awaiting confirmation state was naturally created by CreateOrderTool & ProcessConversationMessage
        $guard = app(OrderConfirmationGuard::class);
        $pending = $guard->getPending($this->conversation);
        $this->assertNotNull($pending);
        $this->assertSame(OrderConfirmationGuard::STATE_AWAITING, $pending['state']);
        $this->assertTrue($pending['prompt_issued']);
        $this->assertEquals('Gulshan block 13D', $pending['delivery_address']);
        $this->assertEquals(1000.00, (float) $pending['total']);
        $metadata = $this->conversation->metadata;
        $metadata['pending_order_confirmation']['notes'] = 'Please call upon arrival.';
        $this->conversation->update(['metadata' => $metadata]);

        // TURN 5: Customer confirms with "han krdo" -> Section 4.1 intercepts and creates exactly 1 order
        $msg5 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'han krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg5->id))->handle($engine4);

        // Verify: Exactly ONE persisted RestaurantOrder in DB
        $this->assertEquals(1, RestaurantOrder::count());
        $order = RestaurantOrder::where('business_id', $this->business->id)->first();
        $this->assertNotNull($order);
        $this->assertNotEmpty($order->order_number);
        $this->assertEquals(1000.00, (float) $order->total);
        $this->assertEquals('Gulshan block 13D', $order->delivery_address);
        $this->assertEquals('cod', strtolower((string) $order->payment_method));
        $this->assertEquals('delivery', $order->fulfillment_type);
        $this->assertEquals(2, $order->items->sum('quantity'));
        $this->assertSame('Please call upon arrival.', $order->notes);

        // Verify authoritative order number returned in outbound confirmation message
        $allOutbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->get();
        // dump($allOutbound->map(fn($m) => ['id' => $m->id, 'created_at' => (string) $m->created_at, 'content' => $m->content, 'meta' => $m->metadata])->toArray());
        $orderMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->intent', 'order_created')
            ->first();
        $this->assertNotNull($orderMsg);
        $this->assertStringContainsString($order->order_number, $orderMsg->content);
        $this->assertNull(
            $guard->getPending($this->conversation->fresh()),
            'A successful confirmation must consume the server-side pending confirmation snapshot.'
        );

        // TURN 6: Repeated confirmation attempt ("han krdo") must NOT create duplicate orders
        $msgRepeat = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'han krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(5),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msgRepeat->id))->handle($engine4);

        // Still exactly ONE order in DB
        $this->assertEquals(1, RestaurantOrder::count());

        // TURN 7: Missing or expired confirmation state does not cause an endless loop
        $staleTool = $this->app->make(CreateOrderTool::class);
        $staleResult = $staleTool->execute([
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Gulshan block 13D',
            'payment_method' => 'cod',
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'han krdo', // customer confirming on stale/missing state
        ]);

        $this->assertFalse(! empty($staleResult['success']));
        $this->assertContains($staleResult['error'] ?? '', ['STALE_CONFIRMATION_STATE', 'CART_IS_EMPTY', 'CART_EMPTY']);
        $this->assertEquals(1, RestaurantOrder::count());
    }

    /**
     * Test 4: Fake LLM confirmation without Create_Order is blocked at outbound boundary
     */
    public function test_fake_llm_confirmation_without_create_order_tool_is_blocked(): void
    {
        $validator = new CatalogFactualValidator;

        // LLM generates text asserting order confirmation, but toolTraces is empty (LLM never called Create_Order)
        $result = $validator->validate(
            'Aap ka order confirm ho gaya hai! Order #OP-9999 receive ho gaya hai.',
            'han bhai krdo',
            [
                'business_id' => (string) $this->business->id,
                'target_language' => CustomerLanguageResolver::LANG_ROMAN_URDU,
            ],
            [] // Empty tool traces
        );

        $this->assertFalse($result['is_valid']);
        $this->assertSame('repaired', $result['status']);
        $this->assertContains('uncommitted_order_claimed_as_placed', $result['violations']);
        // Invented order number must NOT leak
        $this->assertStringNotContainsString('OP-9999', $result['reply']);
        $this->assertStringContainsString('Is waqt order confirm nahi ho saka', $result['reply']);
    }

    /**
     * TASK 1: Positive, negative, questions, and mixed-message order truth claim detection
     */
    public function test_order_truth_claim_detection_positives_negatives_and_mixed_messages(): void
    {
        $validator = new CatalogFactualValidator;

        // 1. Positive assertions in English
        $englishPositives = [
            'Order placed',
            'Order confirmed',
            'Order received',
            'Your order has been placed',
            'Your order has been confirmed',
            'Your order has been received',
            'We have received your order',
            'Order #1042 has been placed',
            'Your order #OP-1234 is confirmed',
        ];
        foreach ($englishPositives as $phrase) {
            $this->assertTrue(
                $validator->claimsOrderCreation($phrase),
                "Expected '{$phrase}' to be detected as an order creation claim."
            );
        }

        // 2. Positive assertions in Roman Urdu, Urdu, and Sindhi
        $romanUrduPositives = [
            'Aap ka order confirm ho gaya hai',
            'Aap ka order place ho gaya hai',
            'Order receive ho gaya hai',
            'Order book ho gaya',
            'Order note kar liya gaya hai',
            'Order darj ho gaya hai',
            'Aap ka order mil gaya hai',
            'Order #OP-5555 confirm kar diya gaya hai',
            'آرڈر کنفرم ہو گیا',
            'آرڈر موصول ہو گیا',
            'آرڊر ڪنفرم ٿي ويو',
        ];
        foreach ($romanUrduPositives as $phrase) {
            $this->assertTrue(
                $validator->claimsOrderCreation($phrase),
                "Expected '{$phrase}' to be detected as an order creation claim."
            );
        }

        // 3. Negations (must NOT be treated as order creation claims)
        $negatives = [
            'Order place nahi hua',
            'Aap ka order confirm nahi ho saka',
            'Payment fail hone ki wajah se order confirm nahi hua',
            'Your order could not be placed',
            'Your order was not placed',
            'Unable to place your order at this time',
            'Failed to confirm your order',
            'Your order has been cancelled',
            'Order cancel ho gaya hai',
        ];
        foreach ($negatives as $phrase) {
            $this->assertFalse(
                $validator->claimsOrderCreation($phrase),
                "Expected negative '{$phrase}' to NOT be treated as an order creation claim."
            );
        }

        // 4. Pure confirmation questions / prompts (must NOT be treated as order creation claims)
        $questions = [
            'Kya main aap ka order confirm kar doon?',
            'Kya aap order confirm karna chahte hain?',
            'Kya main aap ka order place kar doon?',
            'Would you like me to confirm your order?',
            'Would you like to place your order?',
            'Shall I confirm your order?',
            'Shall I place your order?',
            'Do you want to confirm your order?',
            'Can I place your order?',
            'Is your order placed?',
        ];
        foreach ($questions as $phrase) {
            $this->assertFalse(
                $validator->claimsOrderCreation($phrase),
                "Expected question '{$phrase}' to NOT be treated as an order creation claim."
            );
        }

        // 5. Mixed messages (Positive claims mixed with questions, negations, or other clauses MUST be caught!)
        $mixedMessages = [
            'Order confirm ho gaya hai! Kya aap cash dein ge?',
            'Your order has been placed. Do you need extra ketchup?',
            'Order placed! Would you like anything else?',
            'Aap ka order place ho gaya hai, delivery address kya hai?',
            'Kya aap tayar hain? Order confirm ho gaya hai!',
            'Order confirm ho gaya hai, kya main receipt send kar doon?',
            'Your order is confirmed, would you like to add dessert?',
            // Regression for PR #27 review blocker: negation clause followed by success clause
            'Order confirm nahi hua lekin order confirm ho gaya hai',
            'Your order could not be placed, however your order has been placed successfully',
            'Order confirm nahi hua magar order book ho gaya hai',
        ];
        foreach ($mixedMessages as $phrase) {
            $this->assertTrue(
                $validator->claimsOrderCreation($phrase),
                "Expected mixed message '{$phrase}' containing a positive claim to be detected."
            );
        }

        // Outbound fake success with mixed negation/success must be intercepted when no order is committed
        $uncommittedMixedResult = $validator->validate(
            'Order confirm nahi hua lekin order confirm ho gaya hai',
            'mera order kya hua?',
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'target_language' => CustomerLanguageResolver::LANG_ROMAN_URDU,
            ],
            []
        );
        $this->assertFalse($uncommittedMixedResult['is_valid']);
        $this->assertSame('repaired', $uncommittedMixedResult['status']);
        $this->assertContains('uncommitted_order_claimed_as_placed', $uncommittedMixedResult['violations']);
        $this->assertStringContainsString('Is waqt order confirm nahi ho saka', $uncommittedMixedResult['reply']);
    }

    /**
     * TASK 1: Successful Create_Order tool trace alone must not establish order creation without persisted DB record.
     * Fake order numbers must NEVER be exposed.
     */
    public function test_create_order_tool_trace_alone_without_persisted_order_is_blocked_and_never_exposes_fake_number(): void
    {
        $validator = new CatalogFactualValidator;

        // SCENARIO A: Tool trace says success: true with fake order number, but NO RestaurantOrder exists in DB
        $fakeToolTraces = [
            [
                'tool' => 'Create_Order',
                'result' => [
                    'success' => true,
                    'order_number' => 'OP-FAKE-9999',
                    'order_id' => '0192e2b3-7649-7230-9b43-ef8912345678',
                    'total' => 1000,
                ],
            ],
        ];

        $hallucinatedReply = 'Aap ka order confirm ho gaya hai! Order #OP-FAKE-9999 receive ho gaya hai. Total bill PKR 1,000.';
        $result = $validator->validate(
            $hallucinatedReply,
            'han krdo',
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'target_language' => CustomerLanguageResolver::LANG_ROMAN_URDU,
            ],
            $fakeToolTraces
        );

        $this->assertFalse($result['is_valid']);
        $this->assertSame('repaired', $result['status']);
        $this->assertContains('uncommitted_order_claimed_as_placed', $result['violations']);
        // Fake order number must NEVER be exposed
        $this->assertStringNotContainsString('OP-FAKE-9999', $result['reply']);
        $this->assertStringContainsString('Is waqt order confirm nahi ho saka', $result['reply']);

        // SCENARIO B: Cross-conversation / cross-business spoofing rejection
        // Create an order belonging to a DIFFERENT conversation
        $otherConversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'remote_jid' => '923001112233@s.whatsapp.net',
            'channel' => 'whatsapp',
            'status' => 'active',
        ]);

        $otherOrder = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'conversation_id' => $otherConversation->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'OP-OTHER-4321',
            'subtotal' => 1000.00,
            'delivery_fee' => 0.00,
            'total' => 1000.00,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'status' => 'confirmed',
            'placed_at' => now(),
        ]);

        // Attempting to claim other conversation's order in current conversation must fail
        $crossToolTraces = [
            [
                'tool' => 'Create_Order',
                'result' => [
                    'success' => true,
                    'order_number' => 'OP-OTHER-4321',
                    'order_id' => (string) $otherOrder->id,
                    'total' => 1000,
                ],
            ],
        ];

        $crossResult = $validator->validate(
            'Aap ka order confirm ho gaya hai! Order #OP-OTHER-4321 receive ho gaya.',
            'han krdo',
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id, // Current conversation
                'target_language' => CustomerLanguageResolver::LANG_ROMAN_URDU,
            ],
            $crossToolTraces
        );

        $this->assertFalse($crossResult['is_valid']);
        $this->assertContains('uncommitted_order_claimed_as_placed', $crossResult['violations']);
        $this->assertStringNotContainsString('OP-OTHER-4321', $crossResult['reply']);

        // SCENARIO C: Genuine persisted RestaurantOrder backed by database
        $realOrder = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'OP-REAL-7777',
            'subtotal' => 1000.00,
            'delivery_fee' => 0.00,
            'total' => 1000.00,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'status' => 'confirmed',
            'placed_at' => now(),
        ]);

        $validToolTraces = [
            [
                'tool' => 'Create_Order',
                'result' => [
                    'success' => true,
                    'order_number' => 'OP-REAL-7777',
                    'order_id' => (string) $realOrder->id,
                    'total' => 1000,
                    'subtotal' => 1000,
                    'delivery_fee' => 0,
                    'payment_method' => 'cod',
                ],
            ],
        ];

        // If LLM candidate text hallucinated a fake order number '#OP-WRONG-1234',
        // validator replaces it with authoritative order number '#OP-REAL-7777'
        $llmCandidateWithFakeNumber = 'Aap ka order confirm ho gaya hai! Order #OP-WRONG-1234 receive ho gaya. Total: PKR 1,000.';
        $successResult = $validator->validate(
            $llmCandidateWithFakeNumber,
            'han krdo',
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'target_language' => CustomerLanguageResolver::LANG_ROMAN_URDU,
            ],
            $validToolTraces
        );

        $this->assertStringNotContainsString('OP-WRONG-1234', $successResult['reply']);
        $this->assertStringContainsString('OP-REAL-7777', $successResult['reply']);

        // SCENARIO D: Conflicting order_number and order_id must be rejected
        $orderAlpha = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'OP-ALPHA-1001',
            'subtotal' => 1000.00,
            'delivery_fee' => 0.00,
            'total' => 1000.00,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'status' => 'confirmed',
            'placed_at' => now(),
        ]);

        $orderBeta = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
            'order_number' => 'OP-BETA-2002',
            'subtotal' => 2000.00,
            'delivery_fee' => 0.00,
            'total' => 2000.00,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'status' => 'confirmed',
            'placed_at' => now(),
        ]);

        // 1. Conflicting pair: order_number from Alpha, order_id from Beta
        $conflictingTraceResult = [
            'order_number' => (string) $orderAlpha->order_number,
            'order_id' => (string) $orderBeta->id,
        ];
        $this->assertNull(
            $validator->verifyPersistedOrder(
                (string) $this->business->id,
                (string) $this->conversation->id,
                $conflictingTraceResult
            ),
            'Conflicting order_number and order_id must return null.'
        );

        // 2. Outbound validation with conflicting trace must be blocked
        $conflictingToolTraces = [
            [
                'tool' => 'Create_Order',
                'result' => [
                    'success' => true,
                    'order_number' => (string) $orderAlpha->order_number,
                    'order_id' => (string) $orderBeta->id,
                    'total' => 1000,
                ],
            ],
        ];

        $conflictResult = $validator->validate(
            'Aap ka order confirm ho gaya hai! Order #'.$orderAlpha->order_number.' note kar liya.',
            'han krdo',
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'target_language' => CustomerLanguageResolver::LANG_ROMAN_URDU,
            ],
            $conflictingToolTraces
        );

        $this->assertFalse($conflictResult['is_valid']);
        $this->assertContains('uncommitted_order_claimed_as_placed', $conflictResult['violations']);

        // 3. Matching pair succeeds and verifies authoritative record
        $matchingTraceResult = [
            'order_number' => (string) $orderAlpha->order_number,
            'order_id' => (string) $orderAlpha->id,
        ];
        $matched = $validator->verifyPersistedOrder(
            (string) $this->business->id,
            (string) $this->conversation->id,
            $matchingTraceResult
        );
        $this->assertNotNull($matched);
        $this->assertEquals($orderAlpha->id, $matched->id);
    }

    /**
     * Test 5: Rejection is never interpreted as confirmation
     */
    public function test_rejection_is_never_interpreted_as_confirmation(): void
    {
        $guard = app(OrderConfirmationGuard::class);

        $this->assertTrue($guard->isExplicitRejection('no'));
        $this->assertTrue($guard->isExplicitRejection('nahi'));
        $this->assertTrue($guard->isExplicitRejection('nahi bhai'));
        $this->assertTrue($guard->isExplicitRejection('cancel kardo'));
        $this->assertTrue($guard->isExplicitRejection('mat krdo'));

        $this->assertFalse($guard->isExplicitConfirmation('no'));
        $this->assertFalse($guard->isExplicitConfirmation('nahi'));
        $this->assertFalse($guard->isExplicitConfirmation('nahi bhai'));
        $this->assertFalse($guard->isExplicitConfirmation('cancel kardo'));
        $this->assertFalse($guard->isExplicitConfirmation('mat krdo'));
    }

    /**
     * Test 6: Media safety strips raw Base64 payloads from outbound text
     */
    public function test_media_safety_strips_base64_from_outbound_text(): void
    {
        $fakeBase64 = base64_encode(str_repeat('SAMPLE_IMAGE_DATA_12345', 10));
        $dirtyText = "Yeh raha hamara flyer: data:image/png;base64,{$fakeBase64} Aur yeh rahi details.";

        $sanitized = AiResponseSanitizer::sanitize($dirtyText);
        $this->assertStringNotContainsString('data:image', $sanitized);
        $this->assertStringNotContainsString($fakeBase64, $sanitized);
        $this->assertStringContainsString('Aur yeh rahi details', $sanitized);

        // Also verify markdown data images
        $mdText = "Menu flyer: ![Flyer](data:image/jpeg;base64,{$fakeBase64}) Shukriya!";
        $mdSanitized = AiResponseSanitizer::sanitize($mdText);
        $this->assertStringNotContainsString('data:image', $mdSanitized);
        $this->assertStringContainsString('Shukriya!', $mdSanitized);
    }

    /**
     * Test 7: Language continuity preserves Roman Urdu unless explicit switch
     */
    public function test_language_continuity_preserves_roman_urdu(): void
    {
        $resolver = new CustomerLanguageResolver;

        // 1. Initial Roman Urdu greeting
        $lang1 = $resolver->resolve('Aapki sab se achi dish konsi hai?');
        $this->assertEquals(CustomerLanguageResolver::LANG_ROMAN_URDU, $lang1);

        // 2. Ordering with food items preserves Roman Urdu
        $lang2 = $resolver->resolve('2 boti krdo', null, CustomerLanguageResolver::LANG_ROMAN_URDU);
        $this->assertEquals(CustomerLanguageResolver::LANG_ROMAN_URDU, $lang2);

        // 3. Affirmation with honorific preserves Roman Urdu
        $lang3 = $resolver->resolve('han bhai krdo', null, CustomerLanguageResolver::LANG_ROMAN_URDU);
        $this->assertEquals(CustomerLanguageResolver::LANG_ROMAN_URDU, $lang3);

        // 4. Short neutral token ("ok" or "confirm") preserves context language
        $lang4 = $resolver->resolve('ok', null, CustomerLanguageResolver::LANG_ROMAN_URDU);
        $this->assertEquals(CustomerLanguageResolver::LANG_ROMAN_URDU, $lang4);

        // 5. Explicit customer request switches language to English
        $lang5 = $resolver->resolve('Please reply in English', null, CustomerLanguageResolver::LANG_ROMAN_URDU);
        $this->assertEquals(CustomerLanguageResolver::LANG_ENGLISH, $lang5);
    }
}
