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
     * Test 2 & 3: End-to-end failed conversation reproduction
     * 1. Customer adds dish ("2 Chicken Biryani krdo") -> summary issued awaiting confirmation
     * 2. Customer confirms with honorific ("han bhai krdo") -> authorized, exactly 1 order created with real order_number
     * 3. Repeated confirmation ("han bhai krdo") produces 0 duplicate orders.
     */
    public function test_conversation_confirmation_loop_creates_exactly_one_order_and_handles_repetition(): void
    {
        // Turn 1: Add to cart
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
        $engine = $this->app->make(NativeChatbotEngine::class);

        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 Chicken Biryani krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(20),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine);

        // Turn 2: Request order summary / checkout
        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->first();
        $this->assertNotNull($cart);
        $this->assertEquals(1000.00, (float) $cart->total);

        // Issue awaiting confirmation snapshot
        $guard = app(OrderConfirmationGuard::class);
        $prepMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'order place kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(10),
        ]);

        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'pickup',
            'delivery_address' => 'Pickup / Counter',
            'payment_method' => 'cod',
            'notes' => null,
            'subtotal' => $cart->subtotal,
            'delivery_fee' => 0.00,
            'discount' => 0.00,
            'total' => $cart->total,
        ], (string) $prepMsg->id);

        $summaryOutbound = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Aap ka order summary: Subtotal PKR 1,000 + Delivery PKR 0 = Total PKR 1,000 (COD). Kya main aap ka order confirm kar doon?',
            'message_type' => 'text',
            'status' => 'sent',
            'metadata' => [
                'checkout_summary_snapshot_id' => $snapshot['snapshot_id'],
            ],
            'created_at' => now()->subSeconds(8),
        ]);

        $guard->markPromptIssued(
            $this->conversation,
            (string) $summaryOutbound->id,
            $snapshot['snapshot_id'],
            now()->subSeconds(8)
        );

        // Turn 3: Customer confirms with "han bhai krdo"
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
                            new AiToolCallDTO('Create_Order', [
                                'fulfillment_type' => 'pickup',
                                'payment_method' => 'cod',
                            ], 'call_create_1'),
                        ]
                    );
                }

                return new AiLlmResponse(
                    text: 'Aap ka order confirm ho gaya hai! Order #OP-0001 (Total: PKR 1,000 via COD).',
                    toolCalls: []
                );
            }

            public function getModel(): string
            {
                return 'test-fake-llm';
            }
        };

        $this->app->instance(AiLlmClient::class, $llmTurn3);
        $engineTurn3 = $this->app->make(NativeChatbotEngine::class);

        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'han bhai krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $confirmMsg->id))->handle($engineTurn3);

        // Verify: Exactly ONE order was created
        $this->assertEquals(1, RestaurantOrder::count());
        $order = RestaurantOrder::where('business_id', $this->business->id)->first();
        $this->assertNotNull($order);
        $this->assertNotEmpty($order->order_number);
        $this->assertEquals(1000.00, (float) $order->total);

        // Verify outbound response has real order number
        $latestOutbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->get()
            ->last();
        $this->assertNotNull($latestOutbound);
        $this->assertStringContainsString($order->order_number, $latestOutbound->content);

        // Turn 4: Repeated confirmation attempt ("han bhai krdo")
        $confirmMsgRepeat = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'han bhai krdo',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(4),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $confirmMsgRepeat->id))->handle($engineTurn3);

        // Verify: Still exactly ONE order, NO duplicate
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
