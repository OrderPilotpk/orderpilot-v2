<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\CheckoutSummaryFixture;

class BotCartFactualIntegrityP0Test extends TestCase
{
    use RefreshDatabase;

    public function test_unsigned_post_mutation_facts_cannot_replace_normal_bot_context(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        $llm = new class implements AiLlmClient {
            public ?string $instruction = null;
            public int $toolCount = 0;

            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                $this->instruction = $systemInstruction;
                $this->toolCount = count($tools);

                return new AiLlmResponse('Hello! How can I help?', []);
            }

            public function getModel(): string { return 'mock-security'; }
        };
        $this->app->instance(AiLlmClient::class, $llm);

        app(NativeChatbotEngine::class)->respond($this->conversation, $message, [
            'authoritative_post_mutation' => [
                'facts' => ['persisted_items' => [['name' => 'Invented item']], 'cart_total' => 999],
                'tool_traces' => [['tool' => 'Add_To_Cart', 'result' => ['success' => true]]],
            ],
        ]);

        $this->assertNotNull($llm->instruction);
        $this->assertStringNotContainsString('ALREADY been completed', $llm->instruction);
        $this->assertGreaterThan(0, $llm->toolCount);
    }

    public function test_catalog_search_is_read_only_even_when_customer_mentions_ordering(): void
    {
        app(\App\Domain\AI\Tools\SearchCatalogTool::class)->execute(
            ['query' => 'Chicken Fajita Pizza'],
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'incoming_text' => '2 Chicken Fajita Pizza krdo',
            ]
        );

        $this->assertNull(app(CustomerChoiceGrounder::class)->getPendingClarification($this->conversation->fresh()));
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->count());
    }

    private Business $business;

    private Conversation $conversation;

    private Customer $customer;

    private User $owner;

    private MenuItem $itemPizza;

    private MenuItem $itemBurger;

    private MenuItem $itemBiryani;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::create([
            'name' => 'Owner',
            'email' => 'owner_'.Str::random(6).'@orderpilot.test',
            'password' => bcrypt('secret123'),
        ]);
        $this->owner = $user;

        $this->business = Business::create([
            'user_id' => $user->id,
            'name' => "John Cena's",
            'slug' => 'john-cenas-'.Str::random(6),
            'type' => 'restaurant',
            'status' => 'active',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'is_active' => true,
            'phone' => '+923110139271',
            'metadata' => [
                'ai_active' => true,
                'ai_response_length' => 'short',
                'ai_languages' => [
                    'english' => true,
                    'romanUrdu' => true,
                    'urdu' => false,
                ],
                'currency' => 'PKR',
                'delivery_fee' => 100.00,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
                'payment_methods' => [
                    ['code' => 'cod', 'name' => 'Cash on Delivery (COD)', 'is_enabled' => true],
                ],
                'accept_orders_when_closed' => true,
            ],
        ]);

        \App\Models\BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'kebad',
            'phone' => '+923110139271',
            'whatsapp_jid' => '923110139271@s.whatsapp.net',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'remote_jid' => '923110139271@s.whatsapp.net',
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
            'name' => 'Pizzas & Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->itemPizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Fajita Pizza',
            'price' => 1250.00,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->itemPizza->id,
            'name' => 'Small',
            'price_override' => 700.00,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->itemPizza->id,
            'name' => 'Large',
            'price_override' => 1250.00,
            'is_available' => true,
        ]);

        $this->itemBurger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Beef Cheese Burger',
            'price' => 780.00,
            'is_available' => true,
        ]);

        $this->itemBiryani = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Biryani',
            'price' => 420.00,
            'is_available' => true,
        ]);
    }

    private function bindProposalDecisionLlm(string $decision): void
    {
        $this->app->instance(AiLlmClient::class, new class($decision) implements AiLlmClient {
            private int $step = 0;

            public function __construct(private readonly string $decision) {}

            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                $this->step++;
                if ($this->step % 2 === 1) {
                    return new AiLlmResponse(null, [new AiToolCallDTO('Resolve_Item_Proposal', [
                        'decision' => $this->decision,
                    ], 'proposal-decision-'.$this->step)]);
                }

                return new AiLlmResponse($this->decision === 'accept'
                    ? '2 Large Chicken Fajita Pizza added to your cart.'
                    : 'Okay, I will leave that item out of your cart.', []);
            }

            public function getModel(): string { return 'proposal-decision-test'; }
        });
    }

    public function test_proposal_cannot_be_accepted_from_the_same_customer_turn_that_created_it(): void
    {
        $variant = $this->itemPizza->variants->firstWhere('name', 'Large');
        $request = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Please add two large pizzas',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $grounder->storePendingItemProposal($this->conversation, $this->itemPizza, 2, $variant->id, (string) $request->id);
        $tool = $this->app->make(\App\Domain\AI\Tools\ResolveItemProposalTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_message_id' => (string) $request->id,
        ];

        $sameTurn = $tool->execute(['decision' => 'accept'], $context);
        $this->assertSame('CUSTOMER_RESPONSE_REQUIRED', $sameTurn['error']);
        $this->assertNull(Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->first());

        $response = Message::create(array_merge($request->only([
            'business_id', 'conversation_id', 'direction', 'sender_type', 'message_type', 'status',
        ]), ['content' => 'Sounds good to me']));
        $accepted = $tool->execute(['decision' => 'accept'], array_merge($context, [
            'incoming_message_id' => (string) $response->id,
        ]));
        $this->assertTrue($accepted['success']);
        $line = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->firstOrFail()->items()->firstOrFail();
        $this->assertSame(2, $line->quantity);
        $this->assertSame((string) $variant->id, (string) $line->variant_id);
    }

    /**
     * Requirement 2 & 4A: Exact forensic reproduction.
     * Customer asks for "Large" after size prompt, model claims 2 Large pizzas added without calling Add_To_Cart tool.
     * Assert customer must NOT receive false success message, and cart remains empty.
     */
    public function test_phantom_cart_addition_claim_without_tool_call_is_blocked_and_repaired(): void
    {
        // Mock LLM to return a false success claim WITHOUT calling Add_To_Cart tool
        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                return new AiLlmResponse(
                    text: 'Ji bilkul, 2 Large Chicken Fajita Pizza note kar liye hain! 🍕🔥 Abhi tak aap ke order ka total bill 2,500 PKR hai.',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Large',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        // Get outbound reply
        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);

        // Assert customer did NOT receive false success claim
        $this->assertStringNotContainsString('note kar liye', $outbound->content);
        $this->assertStringNotContainsString('2,500 PKR', $outbound->content);

        // Assert no pizza was silently added without a real grounded mutation
        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertTrue($cart === null || $cart->items()->count() === 0);
    }

    /**
     * Requirement 4B: Model claims incorrect total after adding only burger/biryani -> corrected to canonical cart total.
     */
    public function test_model_claims_incorrect_total_after_adding_items_is_corrected_to_canonical_total(): void
    {
        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Add_To_Cart', [
                                'item_name' => 'Beef Cheese Burger',
                                'quantity' => 2,
                            ], 'call_add_burger'),
                        ]
                    );
                }

                // Model adds 2 burgers (total 1,560) but claims total bill is 4,580 PKR (hallucinating extra 3,020 PKR)
                return new AiLlmResponse(
                    text: '2 Beef Cheese Burger aap ke cart mein add kar diye hain. Ab aap ke order ka total bill 4,580 PKR hai.',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 Beef Cheese Burger add kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);
        // Canonical total for 2 burgers is 1,560 subtotal + 100 delivery = 1,660 total - definitely NOT 4,580
        $this->assertStringNotContainsString('4,580', $outbound->content);
        $this->assertStringContainsString('1,660', $outbound->content);
    }

    /**
     * Requirement 4C: Successful real Add_To_Cart receipt -> allowed accurate success reply.
     */
    public function test_successful_real_add_to_cart_receipt_allows_accurate_success_reply(): void
    {
        $fakeLlm = new class implements AiLlmClient {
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
                                'quantity' => 1,
                            ], 'call_add_biryani'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: '1 Chicken Biryani aap ke cart mein add kar diya gaya hai. Cart total: PKR 520.',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 Chicken Biryani add kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);
        $this->assertStringContainsString('Chicken Biryani', $outbound->content);
        $this->assertStringContainsString('520', $outbound->content);
    }

    /**
     * Requirement 4D: Existing cart inquiry without mutation tool -> accurate cart summary allowed.
     */
    public function test_existing_cart_inquiry_without_mutation_tool_allows_accurate_cart_summary(): void
    {
        // First create cart in DB
        $cart = Cart::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
            'cart_type' => 'restaurant',
            'status' => 'active',
            'subtotal' => 420.00,
            'delivery_fee' => 0.00,
            'discount' => 0.00,
            'total' => 420.00,
            'version' => 1,
        ]);
        $cart->items()->create([
            'business_id' => $this->business->id,
            'cart_id' => $cart->id,
            'menu_item_id' => $this->itemBiryani->id,
            'item_name_snapshot' => 'Chicken Biryani',
            'quantity' => 1,
            'unit_price' => 420.00,
            'line_total' => 420.00,
        ]);

        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                return new AiLlmResponse(
                    text: 'Aap ke cart mein 1 Chicken Biryani shamil hai. Cart total: PKR 420.',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Cart dikhao',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);
        $this->assertStringContainsString('Chicken Biryani', $outbound->content);
        $this->assertStringContainsString('420', $outbound->content);
    }

    /**
     * Requirement 4E: Pending variant selection without persisted addition -> must not falsely claim addition.
     */
    public function test_pending_variant_selection_without_persisted_addition_cannot_claim_addition(): void
    {
        // Store pending variant clarification in conversation metadata
        $this->conversation->update([
            'metadata' => [
                'is_test' => true,
                'pending_clarification' => [
                    'type' => 'variant',
                    'item_id' => (string) $this->itemPizza->id,
                    'item_name' => 'Chicken Fajita Pizza',
                    'quantity' => 2,
                    'message' => "'Chicken Fajita Pizza' has multiple sizes (Small, Large). Please ask customer which variant they prefer.",
                ],
            ],
        ]);

        // Model falsely claims addition without calling tool
        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                return new AiLlmResponse(
                    text: '2 Chicken Fajita Pizza cart mein add kar diye gaye hain!',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 Chicken fajita pizza',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);
        $this->assertStringNotContainsString('add kar diye gaye', $outbound->content);
    }

    /**
     * Requirement 4F: Failed Add_To_Cart result -> no success claim.
     */
    public function test_failed_add_to_cart_result_blocks_false_success_claim(): void
    {
        // Model attempts to add an ungroundable item and tool returns error, but model falsely says "add ho gaya"
        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Add_To_Cart', [
                                'item_name' => 'RandomNonExistentItem999',
                                'quantity' => 1,
                            ], 'call_fail'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'RandomNonExistentItem999 aap ke cart mein add kar diya gaya hai!',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'RandomNonExistentItem999 add karo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);
        $this->assertStringNotContainsString('add kar diya gaya', $outbound->content);
    }

    /**
     * Regression A: Unseeded Organic Variant Clarification Flow:
     * Turn 1: bot searches then calls Add_To_Cart; that mutation tool asks for size.
     *         Assert pending clarification was organically persisted.
     * Turn 2: Customer sends "Large".
     *         Assert Add_To_Cart executes and persists exactly 2 Large Chicken Fajita Pizzas.
     *         Assert customer-visible response matches persisted cart.
     */
    public function test_regression_a_unseeded_organic_variant_clarification_flow(): void
    {
        $fakeLlm = new class($this->itemPizza->id) implements AiLlmClient {
            public function __construct(private readonly string $itemId) {}
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Search_Catalog', [
                                'query' => 'Chicken fajita',
                            ], 'call_search_1'),
                            new AiToolCallDTO('Add_To_Cart', [
                                'item_id' => $this->itemId,
                                'quantity' => 2,
                            ], 'call_add_1'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Chicken Fajita Pizza ke mukhtalif sizes hain: Small, Medium, Large. Kaunsa size chahiye?',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        // Turn 1: Customer explicitly requests adding 2 pizzas: "Chicken fajita 2 krdo"
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Chicken fajita 2 krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine);

        // Assert pending clarification was organically persisted without any manual pre-seeding
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $pending = $grounder->getPendingClarification($this->conversation->fresh());
        $this->assertNotNull($pending);
        $this->assertEquals('variant_selection', $pending['type']);
        $this->assertEquals((string) $this->itemPizza->id, (string) $pending['menu_item_id']);
        $this->assertEquals(2, $pending['quantity']);

        // Turn 2: Customer specifies variant "Large"
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Large',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSecond(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg2->id))->handle($engine);

        // Assert cart persisted with exactly 2 Large pizzas
        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertNotNull($cart);
        $this->assertCount(1, $cart->items);
        $cartItem = $cart->items->first();
        $this->assertEquals((string) $this->itemPizza->id, (string) $cartItem->menu_item_id);
        $this->assertEquals(2, $cartItem->quantity);
        $this->assertEquals('Large', $cartItem->variant?->name);
        $this->assertEquals(2500.00, (float) $cart->subtotal);

        // Assert customer-visible response matches persisted cart
        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $msg2->id)
            ->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('Large', $outbound->content);
        $this->assertStringContainsString('2,600', $outbound->content);

        // Assert pending clarification is cleared
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));
    }

    /**
     * Negative Test A: "Fajita pizza ki price kya hai?" -> never creates pending cart-add intent.
     */
    public function test_negative_a_informational_price_search_never_creates_pending_cart_add_intent(): void
    {
        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Search_Catalog', [
                                'query' => 'Fajita pizza',
                            ], 'call_search_info'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Chicken Fajita Pizza ki prices: Small Rs 500, Medium Rs 900, Large Rs 1250.',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Fajita pizza ki price kya hai?',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();
        $this->assertTrue($cart === null || $cart->items()->count() === 0);
    }

    /**
     * Negative Test B: Ambiguous catalog match -> no invented selection or cart mutation.
     */
    public function test_negative_b_ambiguous_catalog_match_does_not_create_pending_variant_selection(): void
    {
        // Add a second pizza to cause ambiguous match on "Pizza 2 krdo"
        $category = MenuCategory::firstOrCreate(
            ['business_id' => $this->business->id, 'name' => 'Pizza'],
            ['sort_order' => 1]
        );
        $pepperoni = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Pepperoni Pizza',
            'price' => 1100.00,
            'is_available' => true,
        ]);
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pepperoni->id,
            'name' => 'Small',
            'price_override' => 550.00,
            'is_available' => true,
        ]);
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $pepperoni->id,
            'name' => 'Large',
            'price_override' => 1350.00,
            'is_available' => true,
        ]);

        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Search_Catalog', [
                                'query' => 'Pizza',
                            ], 'call_search_ambig'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Aap ko kaunsa pizza chahiye? Chicken Fajita Pizza ya Pepperoni Pizza?',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Pizza 2 krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $pending = $grounder->getPendingClarification($this->conversation->fresh());
        // Must NOT be variant_selection with an invented item
        $this->assertTrue($pending === null || ($pending['type'] ?? '') !== 'variant_selection');

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();
        $this->assertTrue($cart === null || $cart->items()->count() === 0);
    }

    /**
     * Negative Test C: Replay of "Large" -> no duplicate cart addition.
     */
    public function test_negative_c_replay_of_large_does_not_duplicate_cart_addition(): void
    {
        $fakeLlm = new class($this->itemPizza->id) implements AiLlmClient {
            public function __construct(private readonly string $itemId) {}
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Search_Catalog', [
                                'query' => 'Chicken fajita',
                            ], 'call_search_replay'),
                            new AiToolCallDTO('Add_To_Cart', [
                                'item_id' => $this->itemId,
                                'quantity' => 2,
                            ], 'call_add_replay'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Kaunsa size chahiye?',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        // Turn 1
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Chicken fajita 2 krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine);

        // Turn 2
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Large',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSecond(),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg2->id))->handle($engine);

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();
        $this->assertNotNull($cart);
        $this->assertEquals(2, $cart->items->sum('quantity'));

        // Turn 3: Customer replays "Large"
        $msg3 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Large',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg3->id))->handle($engine);

        // Total quantity must remain exactly 2, not 4
        $this->assertEquals(2, $cart->fresh()->items->sum('quantity'));
    }

    /**
     * Negative Test D: Existing unrelated cart items remain intact.
     */
    public function test_negative_d_existing_unrelated_cart_items_remain_intact(): void
    {
        // Pre-existing cart with 1 Chicken Biryani
        $cart = Cart::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
            'cart_type' => 'restaurant',
            'status' => 'active',
            'subtotal' => 420.00,
            'delivery_fee' => 100.00,
            'discount' => 0.00,
            'total' => 520.00,
            'version' => 1,
        ]);
        $cart->items()->create([
            'business_id' => $this->business->id,
            'cart_id' => $cart->id,
            'menu_item_id' => $this->itemBiryani->id,
            'item_name_snapshot' => 'Chicken Biryani',
            'quantity' => 1,
            'unit_price' => 420.00,
            'line_total' => 420.00,
        ]);

        $fakeLlm = new class($this->itemPizza->id) implements AiLlmClient {
            public function __construct(private readonly string $itemId) {}
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Search_Catalog', [
                                'query' => 'Chicken fajita',
                            ], 'call_search_unrelated'),
                            new AiToolCallDTO('Add_To_Cart', [
                                'item_id' => $this->itemId,
                                'quantity' => 2,
                            ], 'call_add_unrelated'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Kaunsa size chahiye?',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        // Turn 1
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Chicken fajita 2 krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine);

        // Turn 2
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Large',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSecond(),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg2->id))->handle($engine);

        $freshCart = $cart->fresh(['items']);
        $this->assertCount(2, $freshCart->items);

        $biryaniLine = $freshCart->items->firstWhere('menu_item_id', $this->itemBiryani->id);
        $this->assertNotNull($biryaniLine);
        $this->assertEquals(1, $biryaniLine->quantity);

        $pizzaLine = $freshCart->items->firstWhere('menu_item_id', $this->itemPizza->id);
        $this->assertNotNull($pizzaLine);
        $this->assertEquals(2, $pizzaLine->quantity);
        $this->assertEquals('Large', $pizzaLine->variant?->name);

        // Subtotal: 420 + 2500 = 2920, Total: 2920 + 100 = 3020
        $this->assertEquals(2920.00, (float) $freshCart->subtotal);
        $this->assertEquals(3020.00, (float) $freshCart->total);
    }

    /**
     * Flow B: Unseeded Organic Item Proposal Flow:
     * Turn 1: Customer asks about missing pizza -> Mock AI calls Propose_Item with 2 Large Chicken Fajita Pizzas.
     *         Assert item_proposal was organically persisted with exact item, variant, and quantity.
     *         Assert outbound proposal question matches the stored proposal.
     * Turn 2: Customer sends "Han kro".
     *         Assert Add_To_Cart executes and persists exactly 2 Large Chicken Fajita Pizzas once.
     *         Assert customer-visible response matches persisted cart.
     *         Assert pending clarification is cleared.
     */
    public function test_regression_b_unseeded_organic_item_proposal_flow(): void
    {
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');

        // Customer previously explicitly requested 2 Large Chicken Fajita Pizzas
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Chicken fajita 2 krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(20),
        ]);

        // Customer message anchoring the missing items
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Abu Bhai 2 large pizza bhi the wo kahan gae?',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(5),
        ]);

        $fakeLlm = new class($this->itemPizza->id, $largeVariant->id) implements AiLlmClient {
            public function __construct(private string $itemId, private string $variantId) {}

            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Propose_Item', [
                                'item_id' => $this->itemId,
                                'variant_id' => $this->variantId,
                                'quantity' => 2,
                            ], 'call_propose_1'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Maazrat chahta hoon, woh pizza cart mein add nahi ho paye thay! Kya main 2x Chicken Fajita Pizza (Large) aap ke order mein shamil kar doon?',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        // Turn 1: Bot runs and calls Propose_Item tool organically
        $msg1 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'inbound')
            ->latest('created_at')
            ->first();

        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine);

        // Assert pending clarification was organically persisted without manual pre-seeding
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $pending = $grounder->getPendingClarification($this->conversation->fresh());
        $this->assertNotNull($pending);
        $this->assertEquals('item_proposal', $pending['type']);
        $this->assertEquals((string) $this->itemPizza->id, (string) $pending['menu_item_id']);
        $this->assertEquals((string) $largeVariant->id, (string) $pending['variant_id']);
        $this->assertEquals(2, $pending['quantity']);

        // Assert customer visible outbound proposal question matches the stored proposal
        $outbound1 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $msg1->id)
            ->first();
        $this->assertNotNull($outbound1);
        $this->assertStringContainsString('Chicken Fajita Pizza', $outbound1->content);
        $this->assertStringContainsString('Large', $outbound1->content);
        $this->assertStringContainsString('shamil kar doon', $outbound1->content);

        // Turn 2: Customer sends "Han kro"
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Han kro',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $this->bindProposalDecisionLlm('accept');
        $engine = $this->app->make(NativeChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation->id, $msg2->id))->handle($engine);

        // Assert Add_To_Cart executed and persisted exactly 2 Large pizzas
        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertNotNull($cart);
        $this->assertCount(1, $cart->items);
        $cartItem = $cart->items->first();
        $this->assertEquals((string) $this->itemPizza->id, (string) $cartItem->menu_item_id);
        $this->assertEquals(2, $cartItem->quantity);
        $this->assertEquals('Large', $cartItem->variant?->name);

        // Assert customer-visible response matches persisted cart
        $outbound2 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $msg2->id)
            ->first();
        $this->assertNotNull($outbound2);
        $this->assertStringContainsString('2 Large Chicken Fajita Pizza', $outbound2->content);

        // Assert pending clarification is cleared
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));
    }

    /**
     * A bot-selected recommendation remains a proposal and cannot mutate the cart.
     */
    public function test_flow_b_price_inquiry_proposal_requires_later_customer_consent(): void
    {
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');

        // Customer message is purely informational: "Fajita pizza ki price kya hai?"
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Fajita pizza ki price kya hai?',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $proposeTool = $this->app->make(\App\Domain\AI\Tools\ProposeItemTool::class);
        $result = $proposeTool->execute([
            'item_id' => (string) $this->itemPizza->id,
            'variant_id' => (string) $largeVariant->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'Fajita pizza ki price kya hai?',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['quantity']);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $this->assertSame('item_proposal', $grounder->getPendingClarification($this->conversation->fresh())['type']);
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->count());
    }

    public function test_active_proposal_cannot_be_bypassed_with_direct_add_to_cart(): void
    {
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');
        $this->app->make(CustomerChoiceGrounder::class)->storePendingItemProposal(
            $this->conversation,
            $this->itemPizza,
            2,
            (string) $largeVariant->id
        );

        $result = $this->app->make(\App\Domain\AI\Tools\AddToCartTool::class)->execute([
            'item_id' => (string) $this->itemPizza->id,
            'variant_id' => (string) $largeVariant->id,
            'quantity' => 2,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'Han kro',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('ACTIVE_ITEM_PROPOSAL_REQUIRES_RESOLUTION', $result['error']);
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->count());
    }

    /**
     * Flow B Negative B: Ambiguous or unavailable item choice cannot produce an executable proposal.
     */
    public function test_flow_b_negative_b_unavailable_item_cannot_produce_executable_proposal(): void
    {
        $proposeTool = $this->app->make(\App\Domain\AI\Tools\ProposeItemTool::class);
        $result = $proposeTool->execute([
            'item_id' => (string) Str::uuid(),
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'Non existent item mangwa do',
        ]);

        $this->assertFalse($result['success']);
        $this->assertEquals('ITEM_UNAVAILABLE', $result['error']);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));
    }

    /**
     * Flow B Negative D: Changing item/quantity cannot execute a stale proposal.
     */
    public function test_flow_b_negative_d_changing_item_clears_stale_proposal(): void
    {
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');
        $grounder->storePendingItemProposal($this->conversation, $this->itemPizza, 2, $largeVariant->id);

        // Customer says "Burger 1 kar do" instead of affirming
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Burger 1 kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $this->bindProposalDecisionLlm('decline');
        $engine = $this->app->make(NativeChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        // Stale pizza proposal must be cleared
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));
    }

    /**
     * Flow B Negative F: Expired proposal cannot execute (TTL bounded).
     */
    public function test_flow_b_negative_f_expired_proposal_cannot_execute(): void
    {
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');

        // Store proposal created 20 minutes ago (TTL is 15 minutes)
        $metadata = $this->conversation->metadata ?? [];
        $metadata['pending_clarification'] = [
            'type' => 'item_proposal',
            'menu_item_id' => (string) $this->itemPizza->id,
            'item_name' => (string) $this->itemPizza->name,
            'variant_id' => (string) $largeVariant->id,
            'quantity' => 2,
            'created_at' => now()->subMinutes(20)->toIso8601String(),
        ];
        $this->conversation->update(['metadata' => $metadata]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Han kro',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $this->bindProposalDecisionLlm('accept');
        $engine = $this->app->make(NativeChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertTrue($cart === null || $cart->items()->count() === 0);
    }

    /**
     * Flow B Negative G: No automation in human takeover mode.
     */
    public function test_flow_b_negative_g_no_automation_in_human_takeover_mode(): void
    {
        $this->conversation->update(['handling_mode' => 'human']);

        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');
        $proposeTool = $this->app->make(\App\Domain\AI\Tools\ProposeItemTool::class);
        $result = $proposeTool->execute([
            'item_id' => (string) $this->itemPizza->id,
            'variant_id' => (string) $largeVariant->id,
            'quantity' => 2,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '2 Large Pizza chahiye',
        ]);

        $this->assertFalse($result['success']);
        $this->assertEquals('HUMAN_TAKEOVER_ACTIVE', $result['error']);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));
    }

    /**
     * Regression C: "Nahi" -> nothing added.
     */
    public function test_regression_c_explicit_pending_proposal_nahi_rejects_and_nothing_added(): void
    {
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');
        $grounder->storePendingItemProposal($this->conversation, $this->itemPizza, 2, $largeVariant->id);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Nahi',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $this->bindProposalDecisionLlm('decline');
        $engine = $this->app->make(NativeChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertTrue($cart === null || $cart->items()->count() === 0);
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $msg->id)
            ->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('leave that item out', $outbound->content);
    }

    /**
     * Regression D: Ambiguous "Han" without pending proposal -> no item invented.
     */
    public function test_regression_d_ambiguous_han_without_pending_proposal_invents_no_item(): void
    {
        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                return new AiLlmResponse(
                    text: 'Ji, batayein main aap ki kya madad kar sakta hoon?',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Han',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertTrue($cart === null || $cart->items()->count() === 0);
    }

    /**
     * Regression E: Replay -> no duplicate addition.
     */
    public function test_regression_e_replay_causes_no_duplicate_addition(): void
    {
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');
        $grounder->storePendingItemProposal($this->conversation, $this->itemPizza, 2, $largeVariant->id);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Han kro',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $this->bindProposalDecisionLlm('accept');
        $engine = $this->app->make(NativeChatbotEngine::class);
        // First execution adds item
        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        // Re-store pending proposal to simulate identical payload retry
        $grounder->storePendingItemProposal($this->conversation->fresh(), $this->itemPizza, 2, $largeVariant->id);

        // Second execution (replay with same message)
        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertNotNull($cart);
        $this->assertCount(1, $cart->items);
        $this->assertEquals(2, $cart->items->first()->quantity);
    }

    /**
     * Regression F: Existing cart and sibling items remain unchanged except for authorized addition.
     */
    public function test_regression_f_existing_cart_and_sibling_items_remain_unchanged_except_authorized_addition(): void
    {
        $cart = Cart::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
            'cart_type' => 'restaurant',
            'status' => 'active',
            'subtotal' => 780.00,
            'delivery_fee' => 100.00,
            'discount' => 0.00,
            'total' => 880.00,
            'version' => 1,
        ]);
        $cart->items()->create([
            'business_id' => $this->business->id,
            'cart_id' => $cart->id,
            'menu_item_id' => $this->itemBurger->id,
            'item_name_snapshot' => 'Beef Cheese Burger',
            'quantity' => 1,
            'unit_price' => 780.00,
            'line_total' => 780.00,
        ]);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');
        $grounder->storePendingItemProposal($this->conversation, $this->itemPizza, 2, $largeVariant->id);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Han kro',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $this->bindProposalDecisionLlm('accept');
        $engine = $this->app->make(NativeChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $freshCart = $cart->fresh(['items']);
        $this->assertCount(2, $freshCart->items);

        $burger = $freshCart->items->firstWhere('menu_item_id', $this->itemBurger->id);
        $this->assertNotNull($burger);
        $this->assertEquals(1, $burger->quantity);
        $this->assertEquals(780.00, (float) $burger->line_total);

        $pizza = $freshCart->items->firstWhere('menu_item_id', $this->itemPizza->id);
        $this->assertNotNull($pizza);
        $this->assertEquals(2, $pizza->quantity);
        $this->assertEquals(2500.00, (float) $pizza->line_total);

        $this->assertEquals(3280.00, (float) $freshCart->subtotal);
    }

    /**
     * Regression G: Failed tool -> short, useful customer-facing clarification, never raw error text.
     */
    public function test_regression_g_failed_tool_produces_clean_customer_clarification_never_raw_error_text(): void
    {
        $fakeLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Add_To_Cart', [
                                'item_id' => 'Han kro',
                            ], 'call_fail_grounding'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: '2 Large Chicken Fajita Pizza note kar liye hain!',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Han kro',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);
        // Must NEVER leak raw technical tool error text to customer!
        $this->assertStringNotContainsString('grounded', $outbound->content);
        $this->assertStringNotContainsString('Please ask customer', $outbound->content);
        $this->assertStringNotContainsString('Exception', $outbound->content);
        $this->assertStringNotContainsString('SQLSTATE', $outbound->content);
        // Must provide polite localized clarification
        $this->assertStringContainsString('item add nahi ho saka', $outbound->content);
    }

    /**
     * Regression H: Pending checkout snapshot becomes stale after a genuine cart mutation; no old order can be confirmed.
     */
    public function test_regression_h_pending_checkout_snapshot_becomes_stale_after_genuine_cart_mutation(): void
    {
        // 1. Initial cart with 1 Biryani
        $cart = Cart::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $this->customer->id,
            'cart_type' => 'restaurant',
            'status' => 'active',
            'subtotal' => 420.00,
            'delivery_fee' => 100.00,
            'discount' => 0.00,
            'total' => 520.00,
            'version' => 1,
        ]);
        $cart->items()->create([
            'business_id' => $this->business->id,
            'cart_id' => $cart->id,
            'menu_item_id' => $this->itemBiryani->id,
            'item_name_snapshot' => 'Chicken Biryani',
            'quantity' => 1,
            'unit_price' => 420.00,
            'line_total' => 420.00,
        ]);

        $guard = $this->app->make(OrderConfirmationGuard::class);
        $guard->prepare($this->conversation, $cart, [
            'subtotal' => 420.00,
            'delivery_fee' => 100.00,
            'discount' => 0.00,
            'total' => 520.00,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 1 Latifabad Unit 7',
            'delivery_address_source' => 'explicit_customer_stated',
            'payment_method' => 'cod',
            'notes' => null,
        ]);

        // Verify pending confirmation is awaiting
        $pending = $guard->getPending($this->conversation->fresh());
        $this->assertEquals(OrderConfirmationGuard::STATE_AWAITING, $pending['state']);

        // 2. Proposal for Pizza is accepted (genuine cart mutation)
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');
        $grounder->storePendingItemProposal($this->conversation->fresh(), $this->itemPizza, 2, $largeVariant->id);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Han kro',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $this->bindProposalDecisionLlm('accept');
        $engine = $this->app->make(NativeChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        // 3. Pending checkout snapshot must now be stale
        $convFresh = $this->conversation->fresh();
        $stalePending = $convFresh->metadata['pending_order_confirmation'] ?? null;
        $this->assertNotNull($stalePending);
        $this->assertEquals('stale', $stalePending['state']);

        // 4. Old checkout cannot be confirmed
        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $authorized = $guard->authorize($convFresh, (string) $confirmMsg->id, $cart->fresh(), [
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 1 Latifabad Unit 7',
            'delivery_address_source' => 'explicit_customer_stated',
            'payment_method' => 'cod',
            'notes' => null,
        ]);

        $this->assertFalse($authorized);
    }

    /**
     * A model proposal on a cancellation turn cannot mutate cart; bot decline clears it.
     */
    public function test_propose_item_cancellation_turn_needs_bot_decline_before_any_cart_change(): void
    {
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');

        // Earlier message: positive request
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 Large Chicken Fajita Pizza krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subMinutes(2),
        ]);

        // Later message: cancellation
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Nahi, pizza cancel kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $proposeTool = $this->app->make(\App\Domain\AI\Tools\ProposeItemTool::class);
        $result = $proposeTool->execute([
            'item_id' => (string) $this->itemPizza->id,
            'variant_id' => (string) $largeVariant->id,
            'quantity' => 2,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'Nahi, pizza cancel kar do',
        ]);

        $this->assertTrue($result['success']);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $this->assertSame('item_proposal', $grounder->getPendingClarification($this->conversation->fresh())['type']);

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();
        $this->assertTrue($cart === null || $cart->items()->count() === 0);

        $decline = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'No thanks',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSecond(),
        ]);
        $decision = app(\App\Domain\AI\Tools\ResolveItemProposalTool::class)->execute(['decision' => 'decline'], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_message_id' => (string) $decline->id,
        ]);
        $this->assertTrue($decision['success']);
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));
    }

    /**
     * Regression B: Cancellation followed by fresh explicit positive request -> proposal allowed.
     */
    public function test_propose_item_fresh_positive_request_supersedes_older_cancellation(): void
    {
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');

        // Earlier message: cancellation
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Nahi, pizza cancel kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subMinutes(3),
        ]);

        // Later message: fresh explicit positive request
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 Large Chicken Fajita Pizza krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $proposeTool = $this->app->make(\App\Domain\AI\Tools\ProposeItemTool::class);
        $result = $proposeTool->execute([
            'item_id' => (string) $this->itemPizza->id,
            'variant_id' => (string) $largeVariant->id,
            'quantity' => 2,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => '2 Large Chicken Fajita Pizza krdo',
        ]);

        $this->assertTrue($result['success']);
        $this->assertEquals('item_proposal_stored', $result['status']);
        $this->assertEquals(2, $result['quantity']);
        $this->assertTrue($result['action_receipt']['persisted'] ?? false);
        $this->assertSame('proposal_stored', $result['action_receipt']['result'] ?? null);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $pending = $grounder->getPendingClarification($this->conversation->fresh());
        $this->assertNotNull($pending);
        $this->assertEquals('item_proposal', $pending['type']);
        $this->assertEquals((string) $this->itemPizza->id, $pending['menu_item_id']);
        $this->assertEquals(2, $pending['quantity']);
    }

    /**
     * Regression C: Cancellation for pizza does not block independently requested burger.
     */
    public function test_propose_item_pizza_cancellation_does_not_block_requested_burger(): void
    {
        // Earlier message 1: Burger request
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 Zinger Burger krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subMinutes(5),
        ]);

        // Earlier message 2: Pizza request
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 Large Chicken Fajita Pizza krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subMinutes(2),
        ]);

        // Later message: Pizza cancellation
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Nahi, pizza cancel kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $proposeTool = $this->app->make(\App\Domain\AI\Tools\ProposeItemTool::class);
        $result = $proposeTool->execute([
            'item_id' => (string) $this->itemBurger->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'Nahi, pizza cancel kar do',
        ]);

        $this->assertTrue($result['success']);
        $this->assertEquals('item_proposal_stored', $result['status']);
        $this->assertEquals((string) $this->itemBurger->id, $result['item_id']);
        $this->assertEquals(1, $result['quantity']);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $pending = $grounder->getPendingClarification($this->conversation->fresh());
        $this->assertNotNull($pending);
        $this->assertEquals((string) $this->itemBurger->id, $pending['menu_item_id']);
    }

    /**
     * An informational turn can yield a bot-selected recommendation, not a cart mutation.
     */
    public function test_propose_item_informational_pizza_mention_remains_uncommitted(): void
    {
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');

        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Pizza ka rate kya hai?',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $proposeTool = $this->app->make(\App\Domain\AI\Tools\ProposeItemTool::class);
        $result = $proposeTool->execute([
            'item_id' => (string) $this->itemPizza->id,
            'variant_id' => (string) $largeVariant->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'Pizza ka rate kya hai?',
        ]);

        $this->assertTrue($result['success']);

        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $this->assertSame('item_proposal', $grounder->getPendingClarification($this->conversation->fresh())['type']);
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->count());
    }

    /**
     * Isolation Test: Unrelated rejected proposal preserves valid variant clarification, allowing customer to complete order.
     */
    public function test_unrelated_rejected_proposal_preserves_valid_variant_clarification(): void
    {
        $grounder = $this->app->make(CustomerChoiceGrounder::class);

        // 1. Initial State: Customer asked for 2 pizzas; pending_clarification = variant_selection
        $grounder->storePendingVariantClarification($this->conversation, $this->itemPizza, 2);

        $pendingBefore = $grounder->getPendingClarification($this->conversation->fresh());
        $this->assertNotNull($pendingBefore);
        $this->assertEquals('variant_selection', $pendingBefore['type']);
        $this->assertEquals((string) $this->itemPizza->id, $pendingBefore['menu_item_id']);

        // 2. Simulate an invalid Propose_Item call for an unrelated Burger
        $proposeTool = $this->app->make(\App\Domain\AI\Tools\ProposeItemTool::class);
        $result = $proposeTool->execute([
            'item_id' => (string) $this->itemBurger->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => 'Non existent burger',
        ]);

        // Proposal must be rejected
        $this->assertFalse($result['success']);
        $this->assertEquals('CUSTOMER_TURN_REQUIRED', $result['error']);

        // 3. Pending state after rejected proposal: variant_selection MUST remain intact!
        $pendingAfter = $grounder->getPendingClarification($this->conversation->fresh());
        $this->assertNotNull($pendingAfter);
        $this->assertEquals('variant_selection', $pendingAfter['type']);
        $this->assertEquals((string) $this->itemPizza->id, $pendingAfter['menu_item_id']);
        $this->assertEquals(2, $pendingAfter['quantity']);

        // 4. Customer answers "Large" -> executes through authorized pending variant flow
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Large',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        $engine = $this->app->make(NativeChatbotEngine::class);
        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        // 5. Exactly 2 Large Chicken Fajita Pizzas added
        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertNotNull($cart);
        $this->assertCount(1, $cart->items);
        $cartItem = $cart->items->first();
        $this->assertEquals((string) $this->itemPizza->id, $cartItem->menu_item_id);
        $this->assertEquals(2, $cartItem->quantity);
        $this->assertEquals('Large', $cartItem->variant?->name);

        // Pending clarification is now cleanly cleared after genuine mutation
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));
    }

    /**
     * Requirement A & D: Conflicting model reply is replaced with authoritative proposal question, and "Han kro" persists exactly what was displayed.
     */
    public function test_flow_b_conflicting_model_reply_is_replaced_with_authoritative_proposal_question_and_han_kro_persists(): void
    {
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');

        // Customer message anchoring the missing items
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Abu Bhai 2 large pizza bhi the wo kahan gae?',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(5),
        ]);

        // Model calls Propose_Item for 2 Large Chicken Fajita Pizzas, BUT returns conflicting prose ("3 Medium Fajita Pizzas add kar doon?")
        $fakeLlm = new class($this->itemPizza->id, $largeVariant->id) implements AiLlmClient {
            public function __construct(private string $itemId, private string $variantId) {}

            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Propose_Item', [
                                'item_id' => $this->itemId,
                                'variant_id' => $this->variantId,
                                'quantity' => 2,
                            ], 'call_propose_conflict'),
                        ]
                    );
                }

                if ($step === 2) {
                    // The first wording contradicts the tool facts and must never reach the customer.
                    return new AiLlmResponse('3 Medium Fajita Pizzas add kar doon?', []);
                }
                if ($step === 3) {
                    return new AiLlmResponse('Kya aap 2 Chicken Fajita Pizza Large cart mein add karwana chahenge?', []);
                }
                if ($step === 4) {
                    return new AiLlmResponse(null, [new AiToolCallDTO('Resolve_Item_Proposal', ['decision' => 'accept'], 'accept-proposal')]);
                }

                return new AiLlmResponse('2 Large Chicken Fajita Pizza cart mein add ho gaye.', []);
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        // Turn 1: Process inbound customer query
        $msg1 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'inbound')
            ->latest('created_at')
            ->first();

        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine);

        // The bot repairs its own contradictory wording using server proposal facts.
        $outbound1 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $msg1->id)
            ->first();

        $this->assertNotNull($outbound1);
        $this->assertEquals('proposal_facts_verified', $outbound1->metadata['factual_validation_status'] ?? null);
        $this->assertStringContainsString('2 Chicken Fajita Pizza Large', $outbound1->content);
        $this->assertStringNotContainsString('3 Medium', $outbound1->content);

        // Assert pending proposal remains active and intact in DB
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $pending = $grounder->getPendingClarification($this->conversation->fresh());
        $this->assertNotNull($pending);
        $this->assertEquals('item_proposal', $pending['type']);
        $this->assertEquals((string) $this->itemPizza->id, $pending['menu_item_id']);
        $this->assertEquals((string) $largeVariant->id, $pending['variant_id']);
        $this->assertEquals(2, $pending['quantity']);

        // Turn 2: Customer replies "Han kro"
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Han kro',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg2->id))->handle($engine);

        // Assert exactly what was displayed (2 Large Chicken Fajita Pizzas) was added once
        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();

        $this->assertNotNull($cart);
        $this->assertCount(1, $cart->items);
        $cartItem = $cart->items->first();
        $this->assertEquals((string) $this->itemPizza->id, $cartItem->menu_item_id);
        $this->assertEquals(2, $cartItem->quantity);
        $this->assertEquals('Large', $cartItem->variant?->name);

        // Assert outbound confirmation
        $outbound2 = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $msg2->id)
            ->first();
        $this->assertNotNull($outbound2);
        $this->assertStringContainsString('2 Large Chicken Fajita Pizza', $outbound2->content);
        $this->assertStringNotContainsString('3 Medium', $outbound2->content);
    }

    /**
     * Requirement C: Failed proposal does not display proposal as authorized and leaves no executable proposal.
     */
    public function test_flow_b_failed_proposal_does_not_display_proposal_as_authorized(): void
    {
        $largeVariant = $this->itemPizza->variants->firstWhere('name', 'Large');

        // Customer message is informational only
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Pizza ka rate kya hai?',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        // Model calls Propose_Item for a nonexistent catalog item, then falsely offers it.
        $fakeLlm = new class('00000000-0000-0000-0000-000000000000', $largeVariant->id) implements AiLlmClient {
            public function __construct(private string $itemId, private string $variantId) {}

            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                static $step = 0;
                $step++;
                if ($step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO('Propose_Item', [
                                'item_id' => $this->itemId,
                                'variant_id' => $this->variantId,
                                'quantity' => 1,
                            ], 'call_propose_fail'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Kya main Chicken Fajita Pizza add kar doon?',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlm);
        $engine = $this->app->make(NativeChatbotEngine::class);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle($engine);

        // Outbound reply must not offer to add the ungrounded item
        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $msg->id)
            ->first();

        $this->assertNotNull($outbound);
        $this->assertStringNotContainsString('add kar doon', $outbound->content);
        $this->assertStringContainsString('shamil nahi kiya ja sakta', $outbound->content);

        // No executable pending proposal exists
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));
    }

    /**
     * Test Gemini Tool Instruction in RestaurantAiProfile.
     */
    public function test_gemini_tool_instruction_contains_propose_item_authoritative_rule(): void
    {
        $profile = new \App\Domain\AI\Profiles\RestaurantAiProfile;
        $instructions = $profile->getSystemInstructions($this->business);

        $this->assertStringContainsString('When asking permission to add a customer-requested, catalog-grounded item, call Propose_Item first.', $instructions);
        $this->assertStringContainsString('Call Resolve_Item_Proposal with accept or decline only for a clear decision', $instructions);
        $this->assertStringContainsString('Do not call it for ordinary recommendations or price inquiries.', $instructions);
    }

    public function test_validator_handles_pending_chicken_tikka_clarification_without_class_resolution_error(): void
    {
        $this->conversation->update(['metadata' => array_merge($this->conversation->metadata ?? [], [
            'pending_clarification' => [
                'type' => 'item_selection',
                'message' => 'Chicken Tikka ke liye option select kar dein.',
                'created_at' => now()->toIso8601String(),
                'candidate_item_ids' => [(string) $this->itemBiryani->id],
            ],
        ])]);

        $result = app(\App\Domain\AI\Services\CatalogFactualValidator::class)->validate(
            'Chicken Tikka aap ke order mein add kar diya hai.',
            'Bbq wala chicken tikka',
            ['business_id' => (string) $this->business->id, 'conversation_id' => (string) $this->conversation->id],
            [[
                'tool' => 'Add_To_Cart',
                'result' => ['success' => false, 'clarification_required' => true, 'message' => 'Chicken Tikka selection required'],
            ]]
        );

        $this->assertFalse($result['is_valid']);
        $this->assertSame('repaired', $result['status']);
        $this->assertStringContainsString('Chicken Tikka', $result['reply']);
        $this->assertContains('uncommitted_cart_mutation_claimed_as_success', $result['violations']);
    }

    /**
     * Test COD contradiction fix: Cash on Delivery correctly maps to canonical cod and never claims enabled method is disabled.
     */
    public function test_cod_alias_maps_to_canonical_cod_and_never_claims_enabled_method_is_disabled(): void
    {
        $validator = app(\App\Domain\AI\Services\CatalogFactualValidator::class);

        // Case 1: Restaurant has COD enabled in payment_settings (default business in test)
        // Customer asks if Cash on Delivery is available; bot says yes
        $res = $validator->validate(
            'Ji bilkul, aap Cash on Delivery ke zariye payment kar sakte hain.',
            'Cash on Delivery available hai?',
            ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu']
        );

        $this->assertTrue($res['is_valid']);
        $this->assertEmpty($res['violations']);
        $this->assertStringNotContainsString('disabled', $res['reply']);

        // Case 2: Bot falsely claims Cash on Delivery is disabled when it is actually enabled
        $resFalselyDisabled = $validator->validate(
            'Cash on Delivery available nahi hai.',
            'COD chalega?',
            ['business_id' => (string) $this->business->id, 'target_language' => 'romanUrdu']
        );

        $this->assertFalse($resFalselyDisabled['is_valid']);
        $this->assertContains('falsely_claimed_disabled_payment_method:Cash on Delivery (COD)', $resFalselyDisabled['violations']);
        $this->assertStringContainsString('Ji haan, Cash on Delivery (COD) available hai', $resFalselyDisabled['reply']);
    }

    /**
     * UNSEEDED REGRESSION:
     * Customer sends 5-item order:
     * "3 Fajita pizza 3 gourme beef burger 2 chicken Tikka or 1 chicken biryani or 5 logon k mint margarita"
     * Then "Large".
     *
     * Verify:
     * - Requested quantities are preserved (3 pizzas, 3 burgers, 1 biryani, 5 margaritas).
     * - Unrelated items are not lost.
     * - Ambiguous items (Chicken Tikka: BBQ vs Pizza) require clarification and are not invented or committed.
     * - Cart and pending plan are consistent.
     * - Outbound item list and total reflect ONLY persisted items.
     * - No unintended order is created.
     */
    public function test_unseeded_multi_item_order_batch_preservation_and_clarification(): void
    {
        // 1. Create the matching menu items
        $category = MenuCategory::firstOrCreate([
            'business_id' => $this->business->id,
            'name' => 'General',
        ]);

        $this->itemPizza->update(['aliases' => ['fajita pizza', 'fajita']]);

        $burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Gourmet Beef Burger',
            'aliases' => ['gourme beef burger', 'beef burger'],
            'price' => 600.00,
            'is_available' => true,
        ]);

        $tikkaBbq = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'BBQ Chicken Tikka',
            'aliases' => ['chicken tikka bbq', 'tikka'],
            'price' => 450.00,
            'is_available' => true,
        ]);

        $tikkaPizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Tikka Pizza',
            'aliases' => ['tikka pizza'],
            'price' => 1100.00,
            'is_available' => true,
        ]);

        $margarita = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Mint Margarita',
            'aliases' => ['margarita'],
            'price' => 200.00,
            'is_available' => true,
        ]);

        $loadedFries = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Loaded Fries',
            'aliases' => ['loaded fries', 'fries'],
            'price' => 300.00,
            'is_available' => true,
        ]);

        // Turn 0: greeting is handled through the same production message path.
        $greetingLlm = new class implements AiLlmClient {
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                return new AiLlmResponse('Walaikum Assalam! Kya order karna chahenge?', []);
            }
            public function getModel(): string { return 'mock-greeting'; }
        };
        $this->app->instance(AiLlmClient::class, $greetingLlm);
        $greetingEngine = $this->app->make(NativeChatbotEngine::class);
        $greeting = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'Salam',
            'message_type' => 'text', 'status' => 'received', 'created_at' => now()->subSecond(),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $greeting->id))->handle($greetingEngine);
        $greetingReply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')->where('metadata->reply_to_message_id', (string) $greeting->id)->first();
        $this->assertNotNull($greetingReply);
        $this->assertStringContainsString('Walaikum Assalam', $greetingReply->content);

        // Turn 1: Customer sends multi-item request
        // Bot searches and invokes the cart tool; the cart tool asks for pizza size.
        $fakeLlmTurn1 = new class($this->itemPizza->id) implements AiLlmClient {
            private int $step = 0;
            public function __construct(private readonly string $itemId) {}

            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                $this->step++;
                if ($this->step === 1) {
                    return new AiLlmResponse(
                        text: null,
                        toolCalls: [
                            new AiToolCallDTO(
                                name: 'Search_Catalog',
                                args: ['query' => 'Fajita pizza'],
                                id: 'call_search'
                            ),
                            new AiToolCallDTO(
                                name: 'Add_To_Cart',
                                args: ['item_id' => $this->itemId, 'quantity' => 3],
                                id: 'call_add'
                            ),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Fajita Pizza ke liye aap Small, Medium ya Large mein se kaun sa size lenge? 😊',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-mock-gemini';
            }
        };

        $this->app->instance(AiLlmClient::class, $fakeLlmTurn1);
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '3 Fajita pizza 3 gourme beef burger 2 chicken Tikka or 1 chicken biryani 3 loaded fries or 5 logon k mint margarita ye krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine);

        $convFresh = $this->conversation->fresh();
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $pending = $grounder->getPendingClarification($convFresh);

        // Turn 1 assertions:
        $this->assertNotNull($pending, 'Pending clarification must be stored after multi-item intent');
        $this->assertSame('variant_selection', $pending['type']);
        $this->assertSame((string) $this->itemPizza->id, (string) $pending['menu_item_id']);
        $this->assertSame(3, (int) $pending['quantity'], 'Customer requested quantity 3 must be preserved');

        $plan = $convFresh->metadata['pending_order_plan'] ?? null;
        $this->assertNotNull($plan, 'Pending order plan must exist');
        $intents = $plan['intents'] ?? [];
        $this->assertCount(6, $intents, 'All 6 item types must be tracked in pending_order_plan');

        // Turn 2: Customer specifies "Large"
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Large',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(5),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg2->id))->handle($engine);

        // Turn 2 assertions:
        $cart = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->first();
        $this->assertNotNull($cart, 'Active cart must exist');
        $cartItems = $cart->items()->with('menuItem')->get();

        // 1. Pizza requested quantity remains 3
        $pizzaCartItem = $cartItems->firstWhere('menu_item_id', $this->itemPizza->id);
        $this->assertNotNull($pizzaCartItem, 'Chicken Fajita Pizza must be in cart');
        $this->assertSame(3, (int) $pizzaCartItem->quantity, 'Fajita Pizza quantity must be 3');

        // 2. No resolved sibling is silently lost
        $burgerCartItem = $cartItems->firstWhere('menu_item_id', $burger->id);
        $this->assertNotNull($burgerCartItem, 'Gourmet Beef Burger must be in cart');
        $this->assertSame(3, (int) $burgerCartItem->quantity, 'Burger quantity must be 3');

        $biryaniCartItem = $cartItems->firstWhere('menu_item_id', $this->itemBiryani->id);
        $this->assertNotNull($biryaniCartItem, 'Chicken Biryani must be in cart');
        $this->assertSame(1, (int) $biryaniCartItem->quantity, 'Biryani quantity must be 1');

        $margaritaCartItem = $cartItems->firstWhere('menu_item_id', $margarita->id);
        $this->assertNotNull($margaritaCartItem, 'Mint Margarita must be in cart');
        $this->assertSame(5, (int) $margaritaCartItem->quantity, 'Margarita quantity must be 5');

        $loadedFriesCartItem = $cartItems->firstWhere('menu_item_id', $loadedFries->id);
        $this->assertNotNull($loadedFriesCartItem, 'Loaded Fries must be in cart');
        $this->assertSame(3, (int) $loadedFriesCartItem->quantity, 'Loaded Fries quantity must be 3');

        // Total 5 resolved cart items, 15 units persisted before Chicken Tikka is clarified.
        $this->assertCount(5, $cartItems, 'Exactly 5 resolved item lines must be in cart');
        $this->assertSame(15, (int) $cartItems->sum('quantity'));

        // 3. Ambiguous Chicken Tikka is NOT in cart and remains pending clarification
        $this->assertNull($cartItems->firstWhere('menu_item_id', $tikkaBbq->id));
        $this->assertNull($cartItems->firstWhere('menu_item_id', $tikkaPizza->id));

        $convAfterTurn2 = $this->conversation->fresh();
        $pendingAfterTurn2 = $grounder->getPendingClarification($convAfterTurn2);
        $this->assertNotNull($pendingAfterTurn2, 'Ambiguous item must be queued as pending clarification');
        $this->assertSame('item_selection', $pendingAfterTurn2['type']);
        $this->assertContains((string) $tikkaBbq->id, $pendingAfterTurn2['candidate_item_ids']);
        $this->assertContains((string) $tikkaPizza->id, $pendingAfterTurn2['candidate_item_ids']);

        // 4. Outbound item list and total reflect ONLY persisted items
        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $msg2->id)
            ->first();

        $this->assertNotNull($outbound);
        $this->assertStringContainsString('3x Chicken Fajita Pizza (Large)', $outbound->content);
        $this->assertStringContainsString('Chicken Biryani', $outbound->content);
        $this->assertStringContainsString('5x Mint Margarita', $outbound->content);

        // Expected subtotal & total
        $expectedSubtotal = (3 * 1250.00) + (3 * 600.00) + (1 * 420.00) + (3 * 300.00) + (5 * 200.00);
        $this->assertSame((float) $expectedSubtotal, (float) $cart->fresh()->subtotal);
        $this->assertStringContainsString('Rs '.number_format((float) $cart->fresh()->total, 0), $outbound->content);

        // Ambiguous clarification prompt included in reply
        $this->assertStringContainsString('Chicken Tikka', $outbound->content);

        // 5. No premature order created
        $this->assertDatabaseMissing('restaurant_orders', ['conversation_id' => $this->conversation->id]);

        // Turn 3: Resolve the remaining two Chicken Tikka units as the BBQ item.
        $msg3 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'BBQ wala Chicken Tikka',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(10),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg3->id))->handle($engine);

        $resolvedCart = $cart->fresh(['items']);
        $bbqCartItem = $resolvedCart->items->firstWhere('menu_item_id', $tikkaBbq->id);
        $this->assertNotNull($bbqCartItem, 'BBQ Chicken Tikka must resolve the pending Chicken Tikka request');
        $this->assertSame(2, (int) $bbqCartItem->quantity);
        $this->assertSame(17, (int) $resolvedCart->items->sum('quantity'));
        $this->assertNull($grounder->getPendingClarification($this->conversation->fresh()));

        // Turn 4: cart facts remain available to the bot through Get_Cart.
        $msg4 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'Cart dikhao',
            'message_type' => 'text', 'status' => 'received', 'created_at' => now()->addSeconds(15),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg4->id))->handle($engine);
        $cartReply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')->where('metadata->reply_to_message_id', (string) $msg4->id)->first();
        $this->assertNotNull($cartReply);
        $cartFacts = app(\App\Domain\AI\Tools\GetCartTool::class)->execute([], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
        ]);
        $this->assertStringContainsString('Loaded Fries', json_encode($cartFacts));

        // Turn 5: fresh delivery address plus COD prepare a server-authorized summary.
        $checkoutLlm = new class implements AiLlmClient {
            private int $step = 0;
            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                if (str_contains((string) $systemInstruction, 'complete customer-facing order summary')) {
                    $payload = json_decode((string) ($messages[0]->parts[0]->text ?? ''), true);
                    return new AiLlmResponse(CheckoutSummaryFixture::fromFacts($payload['checkout_facts'] ?? []), []);
                }
                $this->step++;
                if ($this->step === 1) {
                    return new AiLlmResponse(null, [
                        new AiToolCallDTO('Set_Delivery_Address', ['delivery_address' => 'House 12, Street 4, Latifabad'], 'delivery-address'),
                        new AiToolCallDTO('Create_Order', ['fulfillment_type' => 'delivery', 'delivery_address' => 'House 12, Street 4, Latifabad', 'payment_method' => 'cod'], 'prepare-order'),
                    ]);
                }
                if ($this->step === 3) {
                    return new AiLlmResponse(null, [
                        new AiToolCallDTO('Create_Order', ['checkout_action' => 'confirm'], 'confirm-order'),
                    ]);
                }
                return new AiLlmResponse('Order confirm kar doon?', []);
            }
            public function getModel(): string { return 'mock-checkout'; }
        };
        $this->app->instance(AiLlmClient::class, $checkoutLlm);
        $checkoutEngine = $this->app->make(NativeChatbotEngine::class);
        $msg5 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound', 'sender_type' => 'customer',
            'content' => 'Mera naam Ali hai, delivery House 12 Street 4 Latifabad par chahiye aur COD kar dein',
            'message_type' => 'text', 'status' => 'received', 'created_at' => now()->addSeconds(20),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg5->id))->handle($checkoutEngine);
        $pendingConfirmation = app(\App\Domain\AI\Services\OrderConfirmationGuard::class)->getPending($this->conversation->fresh());
        $this->assertNotNull($pendingConfirmation, 'Canonical checkout summary must create a pending confirmation snapshot');
        $this->assertSame(\App\Domain\AI\Services\OrderConfirmationGuard::STATE_AWAITING, $pendingConfirmation['state']);
        $this->assertSame('Ali', $this->customer->fresh()->name, 'The customer name supplied in the current checkout flow must be persisted');

        // Turn 6: the valid final confirmation must create exactly one persisted order.
        $msg6 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'Han',
            'message_type' => 'text', 'status' => 'received', 'created_at' => now()->addSeconds(25),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg6->id))->handle($checkoutEngine);
        $orders = \App\Models\RestaurantOrder::where('conversation_id', $this->conversation->id)->with('items')->get();
        $this->assertCount(1, $orders);
        $this->assertSame(17, (int) $orders->first()->items->sum('quantity'));

        // Replaying the same inbound confirmation cannot produce a second order.
        (new ProcessConversationMessage($this->conversation->id, $msg6->id))->handle($checkoutEngine);
        $this->assertSame(1, \App\Models\RestaurantOrder::where('conversation_id', $this->conversation->id)->count());

        // The authenticated owner dashboard endpoint must expose the persisted order.
        $dashboard = $this->actingAs($this->owner)
            ->withHeader('X-Business-Id', (string) $this->business->id)
            ->getJson('/api/v1/restaurant/orders?limit=20');
        $dashboard->assertOk();
        $this->assertContains((string) $orders->first()->id, collect($dashboard->json('data'))->pluck('id')->map(fn ($id) => (string) $id)->all());
    }
}
