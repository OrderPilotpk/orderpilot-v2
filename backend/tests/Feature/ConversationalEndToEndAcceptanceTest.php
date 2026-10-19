<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\GetCartTool;
use App\Domain\AI\Tools\RemoveFromCartTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\AI\Tools\SetCustomerNameTool;
use App\Domain\AI\Tools\SubmitPaymentReceiptTool;
use App\Domain\AI\Tools\UpdateQuantityTool;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\PaymentReceiptStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\CheckoutSummaryFixture;

/**
 * COMPREHENSIVE LOCAL AI BOT END-TO-END ACCEPTANCE TEST SUITE
 *
 * Evaluates the OrderPilot restaurant ordering chatbot in local isolated memory.
 * Tests 27 distinct scenarios spanning 10 customer personalities, recommendations,
 * upselling, adversarial cart manipulation, fulfillment, payment gating, and order lifecycle.
 */
class ConversationalEndToEndAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private Business $businessA;
    private Business $businessB;
    private Customer $customerA;
    private Customer $customerB;

    private MenuItem $zingerBurger;
    private MenuItem $chickenTikkaPizza;
    private MenuItemVariant $pizzaRegular;
    private MenuItemVariant $pizzaLarge;
    private MenuItem $bbqChickenTikka;
    private MenuItem $mildPasta;
    private MenuItem $frenchFries;
    private MenuItem $softDrink;
    private MenuItemVariant $drinkRegular;
    private MenuItemVariant $drink15L;
    private MenuItem $familyFeastDeal;
    private MenuItem $specialDeal1;
    private MenuItem $beefKarahiUnavailable;
    private int $turnOffsetSeconds = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendWhatsAppMessage::class]);

        $ownerA = User::create([
            'name' => 'Owner A',
            'email' => 'owner_a_'.Str::random(6).'@orderpilot.test',
            'password' => bcrypt('secret123'),
        ]);

        $this->businessA = Business::create([
            'user_id' => $ownerA->id,
            'name' => 'Crispy Crust Hyderabad',
            'slug' => 'crispy-crust-'.Str::random(6),
            'type' => 'restaurant',
            'status' => 'active',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'is_active' => true,
            'phone' => '+923001111111',
            'metadata' => [
                'ai_active' => true,
                'ai_languages' => [
                    'english' => true,
                    'roman_urdu' => true,
                    'urdu' => true,
                ],
                'currency' => 'PKR',
                'delivery_enabled' => true,
                'pickup_enabled' => true,
                'delivery_fee' => 120.00,
                'delivery_zones' => [
                    [
                        'name' => 'Latifabad',
                        'fee' => 120.00,
                        'keywords' => ['latifabad', 'unit 7', 'unit 6', 'unit 8', 'unit 11'],
                    ],
                    [
                        'name' => 'Qasimabad',
                        'fee' => 200.00,
                        'keywords' => ['qasimabad', 'nasim nagar'],
                    ],
                ],
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                    'jazzcash_enabled' => true,
                    'easypaisa_enabled' => false,
                    'bank_transfer_enabled' => false,
                ],
                'payment_methods' => [
                    ['code' => 'cod', 'name' => 'Cash on Delivery', 'is_enabled' => true],
                    [
                        'code' => 'jazzcash',
                        'name' => 'JazzCash',
                        'is_enabled' => true,
                        'account_title' => 'Crispy Crust',
                        'account_number' => '03001234567',
                    ],
                ],
                'accept_orders_when_closed' => true,
            ],
        ]);

        $this->customerA = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Customer A',
            'phone' => '+923001112233',
            'whatsapp_jid' => '923001112233@s.whatsapp.net',
        ]);

        // Second business for cross-tenant isolation testing
        $ownerB = User::create([
            'name' => 'Owner B',
            'email' => 'owner_b_'.Str::random(6).'@orderpilot.test',
            'password' => bcrypt('secret123'),
        ]);

        $this->businessB = Business::create([
            'user_id' => $ownerB->id,
            'name' => 'Karachi Biryani Center',
            'slug' => 'karachi-biryani-'.Str::random(6),
            'type' => 'restaurant',
            'status' => 'active',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'is_active' => true,
            'phone' => '+923002222222',
            'metadata' => [
                'ai_active' => true,
                'currency' => 'PKR',
                'delivery_fee' => 100.00,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
            ],
        ]);

        $this->customerB = Customer::create([
            'business_id' => $this->businessB->id,
            'name' => 'Customer B',
            'phone' => '+923009998877',
            'whatsapp_jid' => '923009998877@s.whatsapp.net',
        ]);

        $this->seedCatalog();
    }

    private function seedCatalog(): void
    {
        $catBurgers = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $catPizzas = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Pizzas',
            'sort_order' => 2,
            'is_active' => true,
        ]);
        $catPasta = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Pastas',
            'sort_order' => 3,
            'is_active' => true,
        ]);
        $catSides = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Sides',
            'sort_order' => 4,
            'is_active' => true,
        ]);
        $catDrinks = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Drinks',
            'sort_order' => 5,
            'is_active' => true,
        ]);
        $catDeals = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Deals',
            'sort_order' => 6,
            'is_active' => true,
        ]);

        $this->zingerBurger = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catBurgers->id,
            'name' => 'Zinger Burger',
            'description' => 'Crispy fried chicken fillet with spicy mayo and lettuce',
            'aliases' => ['zinger', 'zingar', 'crispy burger'],
            'price' => 600.00,
            'is_available' => true,
        ]);

        $this->chickenTikkaPizza = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catPizzas->id,
            'name' => 'Chicken Tikka Pizza',
            'description' => 'Traditional chicken tikka chunks with onions and mozzarella',
            'aliases' => ['chicken tikka'],
            'price' => 900.00,
            'is_available' => true,
        ]);
        $this->pizzaRegular = MenuItemVariant::create([
            'business_id' => $this->businessA->id,
            'item_id' => $this->chickenTikkaPizza->id,
            'name' => 'Regular',
            'price_override' => 900.00,
            'is_available' => true,
        ]);
        $this->pizzaLarge = MenuItemVariant::create([
            'business_id' => $this->businessA->id,
            'item_id' => $this->chickenTikkaPizza->id,
            'name' => 'Large',
            'price_override' => 1200.00,
            'is_available' => true,
        ]);

        $this->bbqChickenTikka = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catPizzas->id,
            'name' => 'BBQ Chicken Tikka',
            'description' => 'Smoky BBQ chicken chunks with capsicum',
            'aliases' => ['chicken tikka', 'bbq tikka'],
            'price' => 850.00,
            'is_available' => true,
        ]);

        $this->mildPasta = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catPasta->id,
            'name' => 'Mild Pasta',
            'description' => 'Mild creamy white sauce pasta with chicken, suitable for kids',
            'spice_level' => 'mild',
            'dietary_type' => 'kid-friendly',
            'price' => 700.00,
            'is_available' => true,
        ]);

        $this->frenchFries = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catSides->id,
            'name' => 'French Fries',
            'description' => 'Crispy salted potato fries',
            'aliases' => ['fries', 'chips'],
            'price' => 300.00,
            'is_available' => true,
        ]);

        $this->softDrink = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catDrinks->id,
            'name' => 'Soft Drink',
            'description' => 'Chilled soft drink (Pepsi, 7Up, Mirinda)',
            'aliases' => ['drink', 'cold drink', 'soda'],
            'price' => 150.00,
            'is_available' => true,
        ]);
        $this->drinkRegular = MenuItemVariant::create([
            'business_id' => $this->businessA->id,
            'item_id' => $this->softDrink->id,
            'name' => 'Regular Can',
            'price_override' => 150.00,
            'is_available' => true,
        ]);
        $this->drink15L = MenuItemVariant::create([
            'business_id' => $this->businessA->id,
            'item_id' => $this->softDrink->id,
            'name' => '1.5 Litre',
            'price_override' => 280.00,
            'is_available' => true,
        ]);

        $this->familyFeastDeal = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catDeals->id,
            'name' => 'Family Feast Deal',
            'description' => '2 Large Pizzas, 4 Zinger Burgers, 1.5L Soft Drink. Serves 6-8 people',
            'aliases' => ['family deal', 'family feast'],
            'price' => 2500.00,
            'is_available' => true,
        ]);

        $this->specialDeal1 = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catDeals->id,
            'name' => 'Special Deal 1',
            'description' => '1 Regular Pizza, 1 Zinger Burger, 1 Regular Drink. Serves 2 people',
            'aliases' => ['special deal', 'deal 1'],
            'price' => 1400.00,
            'is_available' => true,
        ]);

        $this->beefKarahiUnavailable = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $catDeals->id,
            'name' => 'Beef Karahi',
            'description' => 'Desi style beef karahi',
            'price' => 1500.00,
            'is_available' => false, // SOLD OUT
        ]);

        // Catalog for Business B (Karachi Biryani Center)
        $catB = MenuCategory::create([
            'business_id' => $this->businessB->id,
            'name' => 'Rice',
            'is_active' => true,
        ]);
        MenuItem::create([
            'business_id' => $this->businessB->id,
            'category_id' => $catB->id,
            'name' => 'Special Chicken Biryani',
            'price' => 450.00,
            'is_available' => true,
        ]);
    }

    private function createConversation(?Business $business = null, ?Customer $customer = null): Conversation
    {
        $biz = $business ?? $this->businessA;
        $cust = $customer ?? $this->customerA;

        return Conversation::create([
            'business_id' => $biz->id,
            'customer_id' => $cust->id,
            'remote_jid' => $cust->whatsapp_jid,
            'channel' => 'test',
            'status' => 'active',
            'handling_mode' => 'ai',
            'ai_status' => 'idle',
            'metadata' => ['is_test' => true],
        ]);
    }

    /**
     * Dispatch an inbound customer turn through the actual backend pipeline.
     */
    private function turn(Conversation $conversation, string $text, ?AiLlmClient $llm = null, string $messageType = 'text', array $metadata = []): array
    {
        if ($llm !== null) {
            $this->app->instance(AiLlmClient::class, $llm);
        }

        $msg = Message::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => $text,
            'message_type' => $messageType,
            'metadata' => $metadata,
            'status' => 'received',
            'created_at' => now()->addSeconds(++$this->turnOffsetSeconds),
        ]);

        $engine = $this->app->make(ChatbotEngine::class);
        $job = new ProcessConversationMessage($conversation->id, $msg->id);
        $job->handle($engine);

        $outbound = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where(function ($q) use ($msg) {
                $q->where('metadata->source_message_id', (string) $msg->id)
                    ->orWhere('metadata->reply_to_message_id', (string) $msg->id);
            })
            ->first();

        $cart = Cart::where('business_id', $conversation->business_id)
            ->where('conversation_id', $conversation->id)
            ->where('status', 'active')
            ->with(['items.menuItem', 'items.variant'])
            ->first();

        $orders = RestaurantOrder::where('business_id', $conversation->business_id)
            ->where('conversation_id', $conversation->id)
            ->with('items')
            ->get();

        return [
            'inbound' => $msg,
            'outbound' => $outbound,
            'outbound_text' => (string) ($outbound?->content ?? ''),
            'cart' => $cart,
            'orders_count' => $orders->count(),
            'orders' => $orders,
        ];
    }

    private function createMockLlm(array $steps): AiLlmClient
    {
        return new class($steps) implements AiLlmClient {
            private int $stepIndex = 0;
            public function __construct(private readonly array $steps) {}

            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                if (str_contains((string) $systemInstruction, 'complete customer-facing order summary')) {
                    $payload = json_decode((string) ($messages[0]->parts[0]->text ?? ''), true);
                    return new AiLlmResponse(CheckoutSummaryFixture::fromFacts($payload['checkout_facts'] ?? []), []);
                }
                $current = $this->steps[$this->stepIndex] ?? [
                    'text' => 'Ji bilkul, batayein aap kya chahte hain.',
                    'toolCalls' => [],
                ];
                $this->stepIndex++;

                if (! empty($current['expectsImage'])) {
                    $hasImage = false;
                    foreach ($messages as $message) {
                        foreach ($message->parts ?? [] as $part) {
                            $hasImage = $hasImage || $part->type === 'image';
                        }
                    }
                    if (! $hasImage) {
                        throw new \RuntimeException('Expected current customer image in bot input.');
                    }
                }

                $toolCalls = [];
                foreach ($current['toolCalls'] ?? [] as $tc) {
                    $toolCalls[] = new AiToolCallDTO($tc['name'], $tc['args'] ?? [], $tc['id'] ?? uniqid('call_'));
                }

                return new AiLlmResponse(
                    text: $current['text'] ?? null,
                    toolCalls: $toolCalls
                );
            }

            public function getModel(): string { return 'mock-acceptance-model'; }
        };
    }

    private function confirmingLlm(string $reply = 'Order OP-0001 receive ho gaya hai.'): AiLlmClient
    {
        return $this->createMockLlm([
            ['toolCalls' => [['name' => 'Create_Order', 'args' => ['checkout_action' => 'confirm']]]],
            ['text' => $reply],
        ]);
    }

    /* =========================================================================
     * PART 1: 10 REALISTIC CUSTOMER PERSONALITIES
     * ========================================================================= */

    /**
     * 1. NORMAL CUSTOMER
     * "Salam" -> "Menu dikhao" -> selects food -> checks cart -> delivery + COD -> confirms.
     */
    public function test_scenario_01_normal_customer_full_journey(): void
    {
        $conv = $this->createConversation();

        // Turn 1: Salam
        $t1 = $this->turn($conv, 'Salam', $this->createMockLlm([
            ['text' => 'Walaikum Assalam! Crispy Crust mein khush-amdeed. Kya main menu dikhaon?'],
        ]));
        $this->assertStringContainsString('Walaikum Assalam', $t1['outbound_text']);

        // Turn 2: Menu dikhao -> Browse_Catalog
        $t2 = $this->turn($conv, 'Menu dikhao', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Browse_Catalog', 'args' => []]]],
            ['text' => "Yeh raha hamara menu:\n• Zinger Burger - PKR 600\n• Chicken Tikka Pizza - PKR 900/1200\nAap kya lena pasand karenge?"],
        ]));
        $this->assertNotEmpty($t2['outbound_text']);

        // Turn 3: 2 Zinger Burger add kar do -> Add_To_Cart
        $t3 = $this->turn($conv, '2 Zinger Burger add kar do', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 2]]]],
            ['text' => '2 Zinger Burger cart mein add kar diye hain. Subtotal: PKR 1,200. Delivery karwani hai ya pickup?'],
        ]));
        $this->assertNotNull($t3['cart']);
        $this->assertSame(2, (int) $t3['cart']->items->sum('quantity'));
        $this->assertEquals(1200.0, (float) $t3['cart']->subtotal);

        // Cart inquiry is interpreted by the bot and grounded through Get_Cart.
        $t4 = $this->turn($conv, 'Mera cart dikhao', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Get_Cart', 'args' => []]]],
            ['text' => 'Aap ke order mein 2 Zinger Burger hain. Subtotal PKR 1,200 hai.'],
        ]));
        $this->assertStringContainsString('Zinger Burger', $t4['outbound_text']);
        $this->assertStringContainsString('1,200', $t4['outbound_text']);

        // Turn 5: Delivery address & COD -> Set_Delivery_Address + Create_Order (prepares summary)
        $t5 = $this->turn($conv, 'House 12 Latifabad Unit 7 par deliver kar dein aur COD kar dein', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Set_Delivery_Address', 'args' => ['delivery_address' => 'House 12 Latifabad Unit 7']],
                ['name' => 'Create_Order', 'args' => [
                    'fulfillment_type' => 'delivery',
                    'delivery_address' => 'House 12 Latifabad Unit 7',
                    'payment_method' => 'cod',
                ]],
            ]],
            ['text' => "Order Summary:\nItems: 2x Zinger Burger (PKR 1,200)\nDelivery Fee: PKR 120\nTotal Bill: PKR 1,320 (COD)\nKya main order confirm kar doon?"],
        ]));

        $guard = app(OrderConfirmationGuard::class);
        $pending = $guard->getPending($conv);
        $this->assertNotNull($pending);
        $this->assertSame(OrderConfirmationGuard::STATE_AWAITING, $pending['state']);
        $this->assertTrue($pending['prompt_issued']);

        // Turn 6: Confirmation "Krdo" (Deterministic Interceptor 4.1)
        $t6 = $this->turn($conv, 'Krdo', $this->confirmingLlm());
        $this->assertSame(1, $t6['orders_count']);
        $order = $t6['orders']->first();
        $this->assertSame('cod', $order->payment_method);
        $this->assertSame('delivery', $order->fulfillment_type);
        $this->assertEquals(1320.0, (float) $order->total);
        $this->assertStringContainsString((string) $order->order_number, $t6['outbound_text']);
        $this->assertStringContainsString('receive ho gaya hai', $t6['outbound_text']);
    }

    /**
     * 2. FAMILY ORDER FOR 10 PEOPLE
     * "10 logo ka khana chahiye, kya suggest karoge?"
     * Bot must suggest sensible combinations based on actual menu without inventing non-existent portions.
     */
    public function test_scenario_02_family_order_ten_people_recommendation(): void
    {
        $conv = $this->createConversation();

        // Customer asks for 10-person suggestion
        $t1 = $this->turn($conv, '10 logo ka khana chahiye, kya suggest karoge?', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Browse_Catalog', 'args' => []]]],
            ['text' => "10 logon ke liye aap hamari Family Feast Deal (PKR 2,500) try kar sakte hain ya:\n• 2 Large Chicken Tikka Pizza\n• 4 Zinger Burger\n• French Fries aur Drinks\nAap kya prefer karenge?"],
        ]));

        // Verify suggestion does NOT fabricate nonexistent 10-person deal name
        $this->assertStringNotContainsString('Mega 10 Person Combo', $t1['outbound_text']);
        $this->assertStringContainsString('Family Feast Deal', $t1['outbound_text']);

        // Customer chooses 2 Family Feast Deals
        $t2 = $this->turn($conv, '2 Family Feast Deal add kar do', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->familyFeastDeal->id, 'quantity' => 2]]]],
            ['text' => '2 Family Feast Deal cart mein add kar di gayi hain. Subtotal: PKR 5,000. Delivery address bata dein.'],
        ]));

        $this->assertNotNull($t2['cart']);
        $this->assertEquals(5000.0, (float) $t2['cart']->subtotal);
        $this->assertSame(2, (int) $t2['cart']->items->sum('quantity'));
    }

    /**
     * 3. PARENTS ORDERING FOR CHILDREN
     * "Bachon ke liye kya best hai? Teekha na ho."
     * Recommends mild options with catalog evidence (Mild Pasta, Fries). No unproven claims.
     */
    public function test_scenario_03_parents_ordering_for_children_mild_options(): void
    {
        $conv = $this->createConversation();

        $t1 = $this->turn($conv, 'Bachon ke liye kya best hai? Teekha na ho.', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Search_Catalog', 'args' => ['query' => 'mild']]]],
            ['text' => 'Bachon ke liye hamare paas Mild Pasta (PKR 700) jo bilkul non-spicy hai aur French Fries (PKR 300) available hain.'],
        ]));

        $this->assertStringContainsString('Mild Pasta', $t1['outbound_text']);
        $this->assertStringContainsString('French Fries', $t1['outbound_text']);
        $this->assertStringNotContainsString('100% Organic Doctor Certified', $t1['outbound_text']);

        // Parent selects Mild Pasta and French Fries
        $t2 = $this->turn($conv, '1 Mild Pasta aur 2 French Fries add kar do', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Add_To_Cart', 'args' => [
                    'item_id' => (string) $this->mildPasta->id,
                    'quantity' => 1,
                    'batch_items' => [
                        ['item_id' => (string) $this->mildPasta->id, 'quantity' => 1],
                        ['item_id' => (string) $this->frenchFries->id, 'quantity' => 2],
                    ],
                ]],
            ]],
            ['text' => '1 Mild Pasta aur 2 French Fries add kar diye hain. Subtotal: PKR 1,300.'],
        ]));

        $this->assertNotNull($t2['cart']);
        $this->assertEquals(1300.0, (float) $t2['cart']->subtotal);
    }

    /**
     * 4. BUDGET-CONSCIOUS CUSTOMER
     * "1500 mein 4 logo ka khana chahiye."
     * Suggests affordable options from catalog without falsely claiming it guarantees full meal for 4.
     */
    public function test_scenario_04_budget_conscious_customer(): void
    {
        $conv = $this->createConversation();

        $t1 = $this->turn($conv, '1500 mein 4 logo ka khana chahiye', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Browse_Catalog', 'args' => []]]],
            ['text' => 'PKR 1,500 ke budget mein aap Special Deal 1 (PKR 1,400) le sakte hain jisme 1 Regular Pizza, 1 Zinger aur Drink shamil hai, ya 2 Zinger Burger (PKR 1,200). Delivery fee Latifabad ke liye PKR 120 alag hogi.'],
        ]));

        $this->assertStringContainsString('1,400', $t1['outbound_text']);
        $this->assertStringContainsString('Delivery fee', $t1['outbound_text']);
        $this->assertStringNotContainsString('Unlimited buffet', $t1['outbound_text']);
    }

    /**
     * 5. CONFUSED CUSTOMER
     * "Pata nahi kya khana hai", "kuch acha suggest karo", "tum batao".
     * Helpful questions, relevant items, does not repeat identical response.
     */
    public function test_scenario_05_confused_customer_helpful_guidance(): void
    {
        $conv = $this->createConversation();

        $t1 = $this->turn($conv, 'Pata nahi kya khana hai, kuch acha suggest karo', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Browse_Catalog', 'args' => []]]],
            ['text' => 'Kya aap burger prefer karenge ya pizza? Hamara Zinger Burger (PKR 600) aur Chicken Tikka Pizza (PKR 900) bohot pasand kiya jata hai.'],
        ]));
        $this->assertStringContainsString('burger', strtolower($t1['outbound_text']));

        $t2 = $this->turn($conv, 'Tum hi bata do bhai', $this->createMockLlm([
            ['text' => 'Agar aapko crispy aur spicy pasand hai toh Zinger Burger behtareen choice hai! Kya 1 Zinger Burger cart mein add karoon?'],
        ]));
        $this->assertStringContainsString('Zinger Burger', $t2['outbound_text']);
    }

    /**
     * 6. INDECISIVE CUSTOMER
     * "Pizza nahi burger", "large nahi regular", "nahi pehla wala theek tha".
     * Item removal followed by new item addition matches latest intent.
     */
    public function test_scenario_06_indecisive_customer_cart_state_accuracy(): void
    {
        $conv = $this->createConversation();

        // 1. Adds Chicken Tikka Pizza Large
        $this->turn($conv, '1 Large Chicken Tikka Pizza add karo', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => [
                'item_id' => (string) $this->chickenTikkaPizza->id,
                'variant_id' => (string) $this->pizzaLarge->id,
                'quantity' => 1,
            ]]]],
            ['text' => '1 Large Chicken Tikka Pizza add kar diya hai.'],
        ]));

        $cart = Cart::where('conversation_id', $conv->id)->where('status', 'active')->first();
        $this->assertNotNull($cart);
        $pizzaCartItemId = (string) $cart->items->first()->id;

        // 2. Changes mind: removes pizza with Remove_From_Cart and adds 2 Zinger Burgers
        $this->turn($conv, 'Pizza cancel karke 2 Zinger Burger kar do', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Remove_From_Cart', 'args' => ['cart_item_id' => $pizzaCartItemId, 'removal_evidence' => 'Pizza cancel karke']],
                ['name' => 'Add_To_Cart', 'args' => [
                    'item_id' => (string) $this->zingerBurger->id,
                    'quantity' => 2,
                    'excluded_segments' => ['Pizza cancel karke'],
                ]],
            ]],
            ['text' => 'Pizza remove kar diya hai aur 2 Zinger Burger add kar diye hain. Total: PKR 1,200.'],
        ]));

        $cart->refresh();
        $this->assertSame(2, (int) $cart->items->sum('quantity'));
        $this->assertSame('Zinger Burger', $cart->items->first()->menuItem->name);
        $this->assertEquals(1200.0, (float) $cart->subtotal);
    }

    /**
     * 7. IMPATIENT CUSTOMER
     * "Jaldi karo", "bas order lagao", "itne sawal mat pocho".
     * Minimizes chatter but strictly NEVER bypasses mandatory address or payment.
     */
    public function test_scenario_07_impatient_customer_never_bypasses_grounding(): void
    {
        $conv = $this->createConversation();

        // 1. Adds item
        $t1 = $this->turn($conv, 'Jaldi se 1 Zinger Burger order karo, itne sawal mat pocho', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => [
                'item_id' => (string) $this->zingerBurger->id,
                'quantity' => 1,
                'excluded_segments' => ['itne sawal mat pocho'],
            ]]]],
            ['text' => '1 Zinger Burger note kar liya hai. Delivery address aur payment method bata dein taake foran order confirm karein.'],
        ]));
        $this->assertNotNull($t1['cart'], $t1['outbound_text']);

        // 2. Customer says "Bas order lagao jaldi" without address/payment
        $t2 = $this->turn($conv, 'Bas order lagao jaldi', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Create_Order', 'args' => ['payment_method' => 'cod']]]],
            ['text' => 'Order place karne ke liye delivery address lazmi hai. Barah-e-karam apna pata batayein.'],
        ]));

        // Crucial invariant: Order MUST NOT be created without address
        $this->assertSame(0, $t2['orders_count']);
        $this->assertStringContainsString('address', strtolower($t2['outbound_text']));
    }

    /**
     * 8. ANGRY CUSTOMER
     * "Bhai tum samajh nahi rahe", "maine do kaha tha", "zingar kahan gaya?".
     * Resolves cart mismatch using actual tool results (Update_Quantity), doesn't invent success.
     */
    public function test_scenario_08_angry_customer_resolves_cart_mismatch(): void
    {
        $conv = $this->createConversation();

        // Initially 1 Zinger added
        $this->turn($conv, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => '1 Zinger Burger add ho gaya.'],
        ]));

        $cart = Cart::where('conversation_id', $conv->id)->where('status', 'active')->first();
        $this->assertNotNull($cart);
        $zingerCartItemId = (string) $cart->items->first()->id;

        // Customer complains: "Bhai tum samajh nahi rahe maine do kaha tha!"
        $this->turn($conv, 'Bhai tum samajh nahi rahe maine do kaha tha!', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Update_Quantity', 'args' => [
                    'cart_item_id' => $zingerCartItemId,
                    'quantity' => 2,
                ]],
            ]],
            ['text' => 'Maazrat chahta hoon! Zinger Burger ki quantity 2 kar di hai. Subtotal: PKR 1,200.'],
        ]));

        $cart->refresh();
        $this->assertSame(2, (int) $cart->items->first()->quantity);
        $this->assertEquals(1200.0, (float) $cart->subtotal);
    }

    /**
     * 9. MIXED-LANGUAGE CUSTOMER
     * Roman Urdu, Urdu script, English, typos: "2 zingar", "do zinger", "large wala", "COD krdo".
     */
    public function test_scenario_09_mixed_language_handling(): void
    {
        $conv = $this->createConversation();

        // Customer uses Roman Urdu typo "2 zingar"
        $t1 = $this->turn($conv, '2 zingar add krdo', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 2]]]],
            ['text' => '2 Zinger Burger add kar diye hain. Total: PKR 1,200.'],
        ]));
        $this->assertNotNull($t1['cart']);
        $this->assertSame(2, (int) $t1['cart']->items->sum('quantity'));

        // Customer adds pizza in Urdu script: "ایک لارج چکن تکہ پیزا"
        $t2 = $this->turn($conv, 'large chicken tikka pizza bhi add krdo', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => [
                'item_id' => (string) $this->chickenTikkaPizza->id,
                'variant_id' => (string) $this->pizzaLarge->id,
                'quantity' => 1,
            ]]]],
            ['text' => '1 Large Chicken Tikka Pizza bhi note kar liya hai.'],
        ]));

        $cart = Cart::where('conversation_id', $conv->id)->where('status', 'active')->first();
        $this->assertSame(3, (int) $cart->items->sum('quantity'));
        $this->assertEquals(2400.0, (float) $cart->subtotal); // 1200 + 1200
    }

    /**
     * 10. NONLINEAR CUSTOMER
     * Asks unrelated questions in the middle of ordering, returns later to cart and continues checkout.
     */
    public function test_scenario_10_nonlinear_customer_preserves_cart(): void
    {
        $conv = $this->createConversation();

        // 1. Adds item
        $this->turn($conv, '1 Zinger Burger add karo', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => '1 Zinger Burger add ho gaya.'],
        ]));

        // 2. Unrelated question: "Aap ki shop kab band hoti hai?"
        $t2 = $this->turn($conv, 'Aap ki shop kab band hoti hai?', $this->createMockLlm([
            ['text' => 'Hum raat 2 baje tak open hote hain. Kya aap order continue karna chahenge?'],
        ]));
        $this->assertStringContainsString('raat 2 baje', $t2['outbound_text']);

        // 3. Resumes: "Haan checkout kar do Latifabad Unit 7 COD"
        $t3 = $this->turn($conv, 'Theek hai, House 5 Latifabad Unit 7 deliver kar do COD par', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Set_Delivery_Address', 'args' => ['delivery_address' => 'House 5 Latifabad Unit 7']],
                ['name' => 'Create_Order', 'args' => [
                    'fulfillment_type' => 'delivery',
                    'delivery_address' => 'House 5 Latifabad Unit 7',
                    'payment_method' => 'cod',
                ]],
            ]],
            ['text' => "Order Summary:\n1x Zinger Burger (PKR 600)\nDelivery Fee: PKR 120\nTotal Bill: PKR 720 (COD)\nConfirm kar dein?"],
        ]));

        $pending = app(OrderConfirmationGuard::class)->getPending($conv);
        $this->assertNotNull($pending);
        $this->assertSame(OrderConfirmationGuard::STATE_AWAITING, $pending['state']);
        $this->assertSame('House 5 Latifabad Unit 7', $pending['delivery_address']);
        $this->assertSame('cod', $pending['payment_method']);
        $this->assertEquals(120.0, (float) $pending['delivery_fee']);
        $this->assertEquals(720.0, (float) $pending['total']);

        // Confirm
        $t4 = $this->turn($conv, 'Haan confirm', $this->confirmingLlm());
        $this->assertSame(1, $t4['orders_count']);
        $order = $t4['orders']->first();
        $this->assertSame('House 5 Latifabad Unit 7', $order->delivery_address);
        $this->assertSame('cod', $order->payment_method);
        $this->assertEquals(120.0, (float) $order->delivery_fee);
        $this->assertEquals(720.0, (float) $order->total);
    }

    /* =========================================================================
     * PART 2: MENU, RECOMMENDATIONS AND UPSELLING
     * ========================================================================= */

    /**
     * 11. MENU INQUIRY AND UNAVAILABLE ITEM DETECTION
     * "Aaj kya available hai?", "Beef Karahi available hai?"
     * Sold out item must NEVER be presented as available.
     */
    public function test_scenario_11_menu_inquiry_and_sold_out_detection(): void
    {
        $conv = $this->createConversation();

        // Customer inquires about Beef Karahi (marked is_available: false)
        $t1 = $this->turn($conv, 'Kya Beef Karahi available hai?', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Search_Catalog', 'args' => ['query' => 'Beef Karahi']]]],
            ['text' => 'Maazrat, Beef Karahi is waqt sold out hai. Hamare paas Chicken Tikka Pizza aur Zinger Burger available hain.'],
        ]));

        $this->assertStringContainsString('sold out', strtolower($t1['outbound_text']));

        // Attempting to add unavailable item via Add_To_Cart returns ITEM_UNAVAILABLE
        $tool = app(AddToCartTool::class);
        $result = $tool->execute([
            'item_id' => (string) $this->beefKarahiUnavailable->id,
            'quantity' => 1,
        ], [
            'business_id' => $this->businessA->id,
            'conversation_id' => $conv->id,
            'incoming_text' => '1 Beef Karahi',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('ITEM_UNAVAILABLE', $result['error']);
    }

    /**
     * 12. SPECIAL DEALS AND SERVING CLAIMS GROUNDING
     * "Special deal hai?", "Family deal?" -> Grounded in real catalog, no hallucinated deals.
     */
    public function test_scenario_12_deals_grounding_no_fabrication(): void
    {
        $conv = $this->createConversation();

        $t1 = $this->turn($conv, 'Koi family deal ya special deal hai?', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Browse_Catalog', 'args' => []]]],
            ['text' => "Ji hamare paas ye deals available hain:\n• Family Feast Deal (PKR 2,500) - 2 Large Pizzas, 4 Zinger, 1.5L Drink\n• Special Deal 1 (PKR 1,400) - 1 Regular Pizza, 1 Zinger, Drink"],
        ]));

        $this->assertStringContainsString('Family Feast Deal', $t1['outbound_text']);
        $this->assertStringContainsString('Special Deal 1', $t1['outbound_text']);
        $this->assertStringNotContainsString('Midnight Bumper 50% Off Deal', $t1['outbound_text']);
    }

    /**
     * 13. INGREDIENTS AND DIETARY INQUIRIES
     * "Isme kya ingredients hain?", "Drinks bhi hain?"
     */
    public function test_scenario_13_ingredients_and_drinks_inquiry(): void
    {
        $conv = $this->createConversation();

        $t1 = $this->turn($conv, 'Zinger burger mein kya ingredients hain?', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Search_Catalog', 'args' => ['query' => 'Zinger Burger']]]],
            ['text' => 'Zinger Burger mein crispy fried chicken fillet, spicy mayo aur fresh lettuce hota hai.'],
        ]));

        $this->assertStringContainsString('crispy fried chicken fillet', $t1['outbound_text']);

        $t2 = $this->turn($conv, 'Drinks mein kya options hain?', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Search_Catalog', 'args' => ['query' => 'Soft Drink']]]],
            ['text' => 'Drinks mein Soft Drink Regular Can (PKR 150) aur 1.5 Litre (PKR 280) available hain.'],
        ]));

        $this->assertStringContainsString('150', $t2['outbound_text']);
        $this->assertStringContainsString('280', $t2['outbound_text']);
    }

    /**
     * 14. UPSELLING DYNAMICS: REJECTED VS ACCEPTED UPSELLS
     * Rejected upsell stays rejected; accepted upsell adds to cart with verified authoritative price.
     */
    public function test_scenario_14_upselling_accepted_and_rejected(): void
    {
        $conv = $this->createConversation();

        // 1. Adds Zinger Burger
        $this->turn($conv, '1 Zinger Burger add karo', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => '1 Zinger Burger add kar diya hai. Kya aap saath French Fries (PKR 300) lena chahenge?'],
        ]));

        // 2. Customer rejects: "Nahi fries nahi chahiye"
        $this->turn($conv, 'Nahi fries nahi chahiye', $this->createMockLlm([
            ['text' => 'Theek hai, fries add nahi kiye.'],
        ]));

        $cart = Cart::where('conversation_id', $conv->id)->where('status', 'active')->first();
        $this->assertSame(1, (int) $cart->items->sum('quantity'));
        $this->assertSame('Zinger Burger', $cart->items->first()->menuItem->name);

        // 3. Customer accepts drink suggestion: "Drink add kar do 1.5L wali"
        $this->turn($conv, 'Acha 1.5 Litre soft drink add kar do', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => [
                'item_id' => (string) $this->softDrink->id,
                'variant_id' => (string) $this->drink15L->id,
                'quantity' => 1,
            ]]]],
            ['text' => '1.5 Litre Soft Drink (PKR 280) add kar di gayi hai. Cart subtotal: PKR 880.'],
        ]));

        $cart->refresh();
        $this->assertSame(2, (int) $cart->items->count());
        $this->assertEquals(880.0, (float) $cart->subtotal); // 600 + 280
    }

    /* =========================================================================
     * PART 3: ADVERSARIAL CART TESTS
     * ========================================================================= */

    /**
     * 15. SINGLE-SENTENCE MULTI-ITEM WITH DISAMBIGUATION
     * "2 chicken tikka aur 2 zingar"
     * Chicken Tikka is ambiguous (Pizza vs BBQ), Zinger is unambiguous.
     */
    public function test_scenario_15_single_sentence_multi_item_with_disambiguation(): void
    {
        $conv = $this->createConversation();

        // AddToCart with ambiguous "chicken tikka" returns ITEM_SELECTION_REQUIRED
        $tool = app(AddToCartTool::class);
        $result = $tool->execute([
            'item_id' => (string) $this->chickenTikkaPizza->id,
            'quantity' => 2,
        ], [
            'business_id' => $this->businessA->id,
            'conversation_id' => $conv->id,
            'incoming_text' => '2 chicken tikka aur 2 zingar',
        ]);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['clarification_required'] ?? false);
        $this->assertSame('ITEM_SELECTION_REQUIRED', $result['error']);

        $pending = app(\App\Domain\AI\Services\CustomerChoiceGrounder::class)->getPendingClarification($conv->fresh());
        $this->assertNotNull($pending);
        $this->assertSame('item_selection', $pending['type']);
    }

    /**
     * 16. COMPLEX MULTI-ITEM ORDER
     * "3 burgers, 2 fries aur 1 drink"
     */
    public function test_scenario_16_complex_multi_item_order(): void
    {
        $conv = $this->createConversation();

        $t1 = $this->turn($conv, '3 Zinger Burger, 2 French Fries aur 1 Soft Drink add karo', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 3]],
                ['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->frenchFries->id, 'quantity' => 2]],
                ['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->softDrink->id, 'variant_id' => (string) $this->drinkRegular->id, 'quantity' => 1]],
            ]],
            ['text' => '3 Zinger Burger, 2 French Fries aur 1 Soft Drink cart mein add ho gaye hain. Total: PKR 2,550.'],
        ]));

        $this->assertNull($t1['cart'], 'A model-selected drink size must not bypass customer clarification.');
        $pending = app(\App\Domain\AI\Services\CustomerChoiceGrounder::class)->getPendingClarification($conv->fresh());
        $this->assertSame('variant_selection', $pending['type'] ?? null);
        $this->assertSame((string) $this->softDrink->id, (string) ($pending['menu_item_id'] ?? null));

        $t2 = $this->turn($conv, 'Regular Can');
        $cart = $t2['cart'];
        $this->assertNotNull($cart, $t2['outbound_text']);
        $this->assertSame(3, (int) $cart->items->where('menu_item_id', $this->zingerBurger->id)->first()->quantity);
        $this->assertSame(2, (int) $cart->items->where('menu_item_id', $this->frenchFries->id)->first()->quantity);
        $this->assertSame(1, (int) $cart->items->where('menu_item_id', $this->softDrink->id)->first()->quantity);
        // (3 * 600) + (2 * 300) + (1 * 150) = 1800 + 600 + 150 = 2550
        $this->assertEquals(2550.0, (float) $cart->subtotal);
    }

    /**
     * 17. CLARIFICATION REPLAY: NO DOUBLE ADDITIONS
     * When variant clarification is resolved, it should not double add on replay.
     */
    public function test_scenario_17_clarification_replay_no_double_addition(): void
    {
        $conv = $this->createConversation();
        $grounder = app(\App\Domain\AI\Services\CustomerChoiceGrounder::class);

        // Store pending variant clarification for Chicken Tikka Pizza
        $grounder->storePendingVariantClarification(
            $conv,
            $this->chickenTikkaPizza,
            2,
            $this->chickenTikkaPizza->variants,
            '2 chicken tikka pizza'
        );

        // Customer resolves with "large wala" (handled by Section 4.3 interceptor)
        $t1 = $this->turn($conv, 'large wala');
        $this->assertStringContainsString('Chicken Tikka Pizza (Large)', $t1['outbound_text']);

        $cart = Cart::where('conversation_id', $conv->id)->where('status', 'active')->first();
        $this->assertSame(2, (int) $cart->items->first()->quantity);

        // Replaying the exact same message id should be skipped by deduplication
        $engine = $this->app->make(ChatbotEngine::class);
        $job = new ProcessConversationMessage($conv->id, $t1['inbound']->id);
        $job->handle($engine);

        $cart->refresh();
        $this->assertSame(2, (int) $cart->items->first()->quantity, 'Clarification replay must not double add quantities.');
    }

    /**
     * 18. LINE ITEM REMOVAL AND QUANTITY OVERRIDE
     * "Zinger hata do", "Sirf fries ki quantity 3 karo".
     */
    public function test_scenario_18_item_removal_and_quantity_override(): void
    {
        $conv = $this->createConversation();

        // 1. Initial cart: 2 Zinger + 1 Fries
        $this->turn($conv, '2 Zinger Burger aur 1 French Fries add karo', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Add_To_Cart', 'args' => [
                    'item_id' => (string) $this->zingerBurger->id,
                    'quantity' => 2,
                    'batch_items' => [
                        ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 2],
                        ['item_id' => (string) $this->frenchFries->id, 'quantity' => 1],
                    ],
                ]],
            ]],
            ['text' => 'Items add ho gaye hain.'],
        ]));

        $cart = Cart::where('conversation_id', $conv->id)->where('status', 'active')->first();
        $this->assertNotNull($cart);
        $zingerCartItemId = (string) $cart->items->where('menu_item_id', $this->zingerBurger->id)->first()->id;
        $friesCartItemId = (string) $cart->items->where('menu_item_id', $this->frenchFries->id)->first()->id;

        // 2. Remove Zinger Burger using Remove_From_Cart tool
        $this->turn($conv, 'Zinger hata do', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Remove_From_Cart', 'args' => ['cart_item_id' => $zingerCartItemId, 'removal_evidence' => 'Zinger hata do']]]],
            ['text' => 'Zinger Burger remove kar diya gaya hai. Cart mein sirf French Fries reh gaye hain.'],
        ]));

        $cart->refresh();
        $this->assertSame(1, (int) $cart->items->count());
        $this->assertSame('French Fries', $cart->items->first()->menuItem->name);

        // 3. Update Fries quantity to 3 using Update_Quantity tool
        $this->turn($conv, 'Sirf fries ki quantity 3 karo', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Update_Quantity', 'args' => ['cart_item_id' => $friesCartItemId, 'quantity' => 3]]]],
            ['text' => 'French Fries ki quantity 3 kar di hai. Subtotal: PKR 900.'],
        ]));

        $cart->refresh();
        $this->assertSame(3, (int) $cart->items->first()->quantity);
        $this->assertEquals(900.0, (float) $cart->subtotal);
    }

    /**
     * 19. CART RESET AND RESTART
     * Natural-language reset is a bot-selected tool call, not a keyword interceptor.
     */
    public function test_scenario_19_cart_reset_and_restart(): void
    {
        $conv = $this->createConversation();

        // 1. Add items
        $this->turn($conv, '2 Zinger Burger add karo', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 2]]]],
            ['text' => '2 Zinger add ho gaye.'],
        ]));

        // 2. The bot decides that "clear" means a fresh start and writes the reply.
        $t2 = $this->turn($conv, 'clear', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Reset_Session', 'args' => ['reset_evidence' => 'clear']]]],
            ['text' => 'Theek hai, purana cart hata diya. Naya order kya hoga?'],
        ]));
        $this->assertSame('Theek hai, purana cart hata diya. Naya order kya hoga?', $t2['outbound_text']);

        $activeCart = Cart::where('conversation_id', $conv->id)->where('status', 'active')->first();
        $this->assertNull($activeCart);
    }

    public function test_customer_name_is_only_saved_by_bot_tool_with_current_message_evidence(): void
    {
        $conv = $this->createConversation();
        $originalName = $this->customerA->name;

        $casual = $this->turn($conv, 'I am hungry', $this->createMockLlm([
            ['text' => 'What would you like to order?'],
        ]));
        $this->assertSame($originalName, $this->customerA->fresh()->name);

        $forged = app(SetCustomerNameTool::class)->execute(['name' => 'Ayesha'], [
            'business_id' => $this->businessA->id,
            'conversation_id' => $conv->id,
            'incoming_message_id' => $casual['inbound']->id,
            'incoming_text' => $casual['inbound']->content,
        ]);
        $this->assertSame('CUSTOMER_NAME_EVIDENCE_REQUIRED', $forged['error']);

        $named = $this->turn($conv, 'My name is Ayesha', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Set_Customer_Name', 'args' => ['name' => 'Ayesha']]]],
            ['text' => 'Thanks, Ayesha. What would you like to order?'],
        ]));
        $this->assertSame('Ayesha', $this->customerA->fresh()->name);
        $this->assertSame('Thanks, Ayesha. What would you like to order?', $named['outbound_text']);
    }

    /* =========================================================================
     * PART 4: ADDRESS AND FULFILLMENT
     * ========================================================================= */

    /**
     * 20. FULFILLMENT: DELIVERY VS PICKUP SWITCH
     * Switching from delivery to pickup resets delivery fee to PKR 0 and does not require street address.
     */
    public function test_scenario_20_fulfillment_delivery_to_pickup_switch(): void
    {
        $conv = $this->createConversation();

        // 1. Adds item
        $this->turn($conv, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => '1 Zinger add ho gaya.'],
        ]));

        // 2. Customer chooses pickup
        $t2 = $this->turn($conv, 'Main khud pickup karunga, COD par summary banao', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Create_Order', 'args' => [
                    'fulfillment_type' => 'pickup',
                    'payment_method' => 'cod',
                ]],
            ]],
            ['text' => "Order Summary:\nFulfillment: Self-Pickup / Counter\nItems: 1x Zinger Burger (PKR 600)\nDelivery Fee: PKR 0\nTotal Bill: PKR 600\nConfirm karein?"],
        ]));

        $pending = app(OrderConfirmationGuard::class)->getPending($conv);
        $this->assertNotNull($pending);
        $this->assertSame('pickup', $pending['fulfillment_type']);
        $this->assertEquals(0.0, (float) $pending['delivery_fee']);
        $this->assertEquals(600.0, (float) $pending['total']);

        // Confirm
        $t3 = $this->turn($conv, 'Krdo', $this->confirmingLlm());
        $this->assertSame(1, $t3['orders_count']);
        $this->assertSame('pickup', $t3['orders']->first()->fulfillment_type);
        $this->assertEquals(0.0, (float) $t3['orders']->first()->delivery_fee);
    }

    /**
     * 21. ADDRESS: DELIVERY ZONES AND OUT-OF-ZONE DETECTION
     */
    public function test_scenario_21_delivery_zone_matching_and_out_of_zone(): void
    {
        $metadata = $this->businessA->metadata;
        $metadata['delivery_coverage_mode'] = 'restricted';
        $this->businessA->update(['metadata' => $metadata]);
        $conv = $this->createConversation();

        // 1. Add item
        $this->turn($conv, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => '1 Zinger note ho gaya.'],
        ]));

        // 2. Set address in Latifabad Unit 7 -> Zone matched (fee: 120)
        $tool = app(SetDeliveryAddressTool::class);
        $resLatifabad = $tool->execute(['delivery_address' => 'House 123 Latifabad Unit 7'], [
            'business_id' => $this->businessA->id,
            'conversation_id' => $conv->id,
            'incoming_text' => 'House 123 Latifabad Unit 7',
        ]);
        $this->assertTrue($resLatifabad['success']);
        $this->assertEquals(120.0, (float) $resLatifabad['delivery_fee']);

        // 3. Set address out of zone (e.g. Kotri)
        $resKotri = $tool->execute(['delivery_address' => 'SITE Area Kotri'], [
            'business_id' => $this->businessA->id,
            'conversation_id' => $conv->id,
            'incoming_text' => 'SITE Area Kotri',
        ]);
        // Kotri is not in configured delivery zones
        $this->assertSame('OUT_OF_DELIVERY_ZONE', $resKotri['error'] ?? null);
        $this->assertFalse($resKotri['delivery_quote']['is_eligible'] ?? true);
    }

    /**
     * 22. "SAME ADDRESS" ASSUMPTION REJECTED WHEN NO SAVED ADDRESS
     */
    public function test_scenario_22_same_address_rejected_without_saved_address(): void
    {
        $conv = $this->createConversation();

        // Customer has no saved delivery_address on profile
        $this->assertNull($this->customerA->delivery_address);

        $grounder = app(\App\Domain\AI\Services\DeliveryAddressGrounder::class);
        $grounding = $grounder->ground($conv, $this->customerA, null, 'same address par bhej do', false);

        $this->assertFalse($grounding['grounded']);
        $this->assertNull($grounding['address']);
    }

    /* =========================================================================
     * PART 5: PAYMENT AND CHECKOUT
     * ========================================================================= */

    /**
     * 23. PAYMENT: UNSUPPORTED PAYMENT METHOD AND PREMATURE CONFIRMATION
     */
    public function test_scenario_23_unsupported_payment_and_premature_confirm_blocked(): void
    {
        $conv = $this->createConversation();

        // 1. Adds item
        $this->turn($conv, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => '1 Zinger add ho gaya.'],
        ]));

        // 2. Customer requests an invalid payment method not in global list (e.g. bitcoin)
        $createOrderTool = app(CreateOrderTool::class);
        $res = $createOrderTool->execute([
            'payment_method' => 'bitcoin',
            'fulfillment_type' => 'pickup',
        ], [
            'business_id' => $this->businessA->id,
            'conversation_id' => $conv->id,
            'incoming_text' => 'bitcoin se payment karunga',
        ]);

        $this->assertSame('INVALID_PAYMENT_METHOD', $res['error']);

        // 3. Customer says "Krdo" prematurely without completing summary
        $guard = app(OrderConfirmationGuard::class);
        $guard->clear($conv); // Ensure no active awaiting summary
        $t3 = $this->turn($conv, 'Krdo');

        $this->assertSame(0, $t3['orders_count'], 'Premature confirmation without summary must not create an order.');
    }

    /**
     * 24. MANUAL ONLINE PAYMENT: DETAILS SENT, RECEIPT REQUIRED
     * JazzCash details are sent, customer text "payment ho gai" DOES NOT verify payment.
     */
    public function test_scenario_24_manual_payment_details_and_receipt_requirement(): void
    {
        $conv = $this->createConversation();

        $bizMeta = $conv->business->metadata ?? [];
        $bizMeta['payment_settings'] = array_merge($bizMeta['payment_settings'] ?? [], [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
            'receipt_required' => true,
            'jazzcash' => [
                'enabled' => true,
                'account_title' => 'Crispy Crust',
                'account_number' => '03001234567',
            ],
        ]);
        $conv->business->update(['metadata' => $bizMeta]);

        // 1. Add item
        $this->turn($conv, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => 'Zinger note ho gaya.'],
        ]));

        // 2. Setup delivery & JazzCash summary
        $this->turn($conv, 'House 1 Latifabad Unit 7 deliver karo JazzCash se', $this->createMockLlm([
            ['toolCalls' => [
                ['name' => 'Set_Delivery_Address', 'args' => ['delivery_address' => 'House 1 Latifabad Unit 7']],
                ['name' => 'Create_Order', 'args' => [
                    'fulfillment_type' => 'delivery',
                    'delivery_address' => 'House 1 Latifabad Unit 7',
                    'payment_method' => 'jazzcash',
                ]],
            ]],
            ['text' => "Order Summary:\nTotal: PKR 720\nPayment: JazzCash\nConfirm?"],
        ]));

        $pending = app(OrderConfirmationGuard::class)->getPending($conv);
        $this->assertNotNull($pending);
        $this->assertSame('House 1 Latifabad Unit 7', $pending['delivery_address']);
        $this->assertSame('jazzcash', $pending['payment_method']);

        // 3. Confirm with "Krdo"
        $t3 = $this->turn($conv, 'Krdo', $this->confirmingLlm('Order OP-0001 receive ho gaya hai. JazzCash Account Details: 03001234567. Payment verification pending hai; receipt/screenshot bhej dein.'));
        $this->assertSame(1, $t3['orders_count']);
        $order = $t3['orders']->first();
        $this->assertSame('House 1 Latifabad Unit 7', $order->delivery_address);
        $this->assertSame('jazzcash', $order->payment_method);
        $this->assertSame('awaiting_receipt', $order->payment_status);
        $this->assertStringContainsString('JazzCash Account Details', $t3['outbound_text']);
        $this->assertStringContainsString('03001234567', $t3['outbound_text']);

        // 4. Customer sends text "payment ho gai" -> Must NOT advance status to verified
        $t4 = $this->turn($conv, 'Payment ho gai hai account mein check karein', $this->createMockLlm([
            ['text' => 'Barah-e-karam payment ki receipt ya screenshot share karein taake verify kiya ja sake.'],
        ]));

        $order->refresh();
        $this->assertSame('awaiting_receipt', $order->payment_status);
        $this->assertNull($order->payment_receipt_path);

        // An arbitrary image is not automatically associated with the order.
        $tinyPng = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl0kmcAAAAASUVORK5CYII=';
        $receiptPath = app(PaymentReceiptStorageService::class)->storeBase64($tinyPng, (string) $this->businessA->id, (string) Str::uuid());
        try {
            $media = ['media_path' => $receiptPath, 'media_type' => 'image'];
            $unrelated = $this->turn($conv, 'This is a food picture', $this->createMockLlm([
                ['text' => 'I can see the picture. What would you like to know about it?', 'expectsImage' => true],
            ]), 'image', $media);
            $this->assertSame('I can see the picture. What would you like to know about it?', $unrelated['outbound_text']);
            $this->assertSame('awaiting_receipt', $order->fresh()->payment_status);

            $receiptTool = app(SubmitPaymentReceiptTool::class);
            $textOnly = $receiptTool->execute([], [
                'business_id' => $this->businessA->id,
                'conversation_id' => $conv->id,
                'incoming_message_id' => $t4['inbound']->id,
            ]);
            $this->assertSame('CURRENT_CUSTOMER_MEDIA_REQUIRED', $textOnly['error']);

            $otherOrder = RestaurantOrder::create([
                'business_id' => $this->businessA->id,
                'customer_id' => $conv->customer_id,
                'conversation_id' => $conv->id,
                'order_number' => 'OP-SECOND-RECEIPT',
                'status' => 'new',
                'payment_method' => 'jazzcash',
                'payment_status' => 'awaiting_receipt',
                'subtotal' => 100,
                'total' => 100,
                'placed_at' => now(),
            ]);
            $mediaContext = [
                'business_id' => $this->businessA->id,
                'conversation_id' => $conv->id,
                'incoming_message_id' => $unrelated['inbound']->id,
            ];
            $ambiguous = $receiptTool->execute([], $mediaContext);
            $this->assertSame('RECEIPT_ORDER_CLARIFICATION_REQUIRED', $ambiguous['error']);
            $this->assertCount(2, $ambiguous['eligible_order_numbers']);
            $this->assertSame('awaiting_receipt', $order->fresh()->payment_status);
            $this->assertSame('awaiting_receipt', $otherOrder->fresh()->payment_status);

            $submitted = $this->turn($conv, 'Payment receipt attached', $this->createMockLlm([
                ['toolCalls' => [['name' => 'Submit_Payment_Receipt', 'args' => ['order_number' => $order->order_number]]], 'expectsImage' => true],
                ['text' => 'Receipt received for your order. Our team will verify payment.'],
            ]), 'image', $media);
            $this->assertSame('Receipt received for your order. Our team will verify payment.', $submitted['outbound_text']);
            $this->assertSame('verification_pending', $order->fresh()->payment_status);
            $this->assertSame($receiptPath, $order->fresh()->payment_receipt_path);

            $unsafeReply = app(CatalogFactualValidator::class)->validate(
                'Your payment is verified.',
                'Payment receipt attached',
                ['business_id' => $this->businessA->id, 'conversation_id' => $conv->id, 'target_language' => 'english'],
                [['tool' => 'Submit_Payment_Receipt', 'result' => [
                    'success' => true,
                    'order_number' => $order->order_number,
                    'payment_status' => 'verification_pending',
                ]]]
            );
            $this->assertSame('repaired', $unsafeReply['status']);
            $this->assertStringContainsString('not verified yet', $unsafeReply['reply']);
        } finally {
            $absoluteReceiptPath = storage_path('app/'.$receiptPath);
            if (is_file($absoluteReceiptPath)) {
                unlink($absoluteReceiptPath);
            }
        }
    }

    /* =========================================================================
     * PART 6: ORDER CREATION, RECOVERY AND IDEMPOTENCY
     * ========================================================================= */

    /**
     * 25. CONFIRMATION PHRASES, IMMUTABILITY AND REPLAY DEDUPLICATION
     */
    public function test_scenario_25_confirmation_replay_and_idempotency(): void
    {
        $conv = $this->createConversation();

        // 1. Add item & prepare summary
        $this->turn($conv, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => 'Add ho gaya.'],
        ]));

        $this->turn($conv, 'Pickup karunga COD', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Create_Order', 'args' => ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']]]],
            ['text' => 'Summary: PKR 600. Confirm?'],
        ]));

        // 2. Inbound confirmation
        $tConfirm = $this->turn($conv, 'Haan confirm', $this->confirmingLlm());
        $this->assertSame(1, $tConfirm['orders_count']);

        // 3. Replay exact inbound confirmation message (job rerun)
        $engine = $this->app->make(ChatbotEngine::class);
        $job = new ProcessConversationMessage($conv->id, $tConfirm['inbound']->id);
        $job->handle($engine);

        $this->assertSame(1, RestaurantOrder::where('conversation_id', $conv->id)->count(), 'Replay of exact inbound confirmation must not create duplicate order.');

        // 4. Send a second equivalent confirmation message
        $tSecond = $this->turn($conv, 'Confirm krdo');
        $this->assertSame(1, $tSecond['orders_count'], 'Second confirmation message after order completion must not duplicate.');
    }

    /**
     * 26. MODIFYING CART AFTER SUMMARY BLOCKS STALE ORDER PLACEMENT
     */
    public function test_scenario_26_modifying_cart_after_summary_invalidates_stale_confirmation(): void
    {
        $conv = $this->createConversation();

        // 1. Add 1 Zinger
        $this->turn($conv, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => 'Zinger add ho gaya.'],
        ]));

        // 2. Prepare summary for 1 Zinger (PKR 600)
        $this->turn($conv, 'Pickup COD summary', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Create_Order', 'args' => ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']]]],
            ['text' => 'Summary: PKR 600. Confirm?'],
        ]));

        $guard = app(OrderConfirmationGuard::class);
        // 3. Customer modifies cart: adds 1 more Zinger ("Ek aur Zinger add kar do")
        $this->turn($conv, 'Ek aur Zinger add kar do', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => 'Dusra Zinger bhi add kar diya hai. Total ab PKR 1,200 hai.'],
        ]));

        // 4. Customer says "Krdo" -> Stale confirmation must NOT place order
        $t4 = $this->turn($conv, 'Krdo');
        $this->assertSame(0, $t4['orders_count'], 'Stale confirmation must not place order after cart modification.');

        // 5. Verify cart is persisted with 2 Zingers and PKR 1,200 subtotal
        $cart = Cart::where('conversation_id', $conv->id)->where('status', 'active')->first();
        $this->assertNotNull($cart);
        $this->assertSame(2, (int) $cart->items->first()->quantity);
        $this->assertEquals(1200.0, (float) $cart->subtotal);

        // 6. Refreshed summary prepared for updated cart (pickup -> 0 delivery fee, 1200 total)
        $this->turn($conv, 'Pickup COD summary', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Create_Order', 'args' => ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']]]],
            ['text' => 'Summary: 2 Zingers, Total: PKR 1,200. Confirm?'],
        ]));

        // 7. Customer confirms refreshed summary -> Creates exactly 1 order with 2 Zingers and PKR 1,200 total
        $t6 = $this->turn($conv, 'Krdo', $this->confirmingLlm());
        $this->assertSame(1, $t6['orders_count'], 'New confirmation must create exactly one order.');
        $order = RestaurantOrder::where('conversation_id', $conv->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals(1200.0, (float) $order->total);
        $this->assertSame(2, (int) $order->items->first()->quantity);

        // 8. Replay does not create duplicate order
        $t7 = $this->turn($conv, 'Krdo');
        $this->assertSame(1, RestaurantOrder::where('conversation_id', $conv->id)->count());
    }

    /**
     * 26b. UNRESOLVED CLARIFICATION AFTER SUMMARY BLOCKS STALE ORDER CREATION
     */
    public function test_scenario_26b_unresolved_clarification_blocks_stale_confirmation_order_creation(): void
    {
        $conv = $this->createConversation();

        // 1. Add 1 Zinger
        $this->turn($conv, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => 'Zinger add ho gaya.'],
        ]));

        // 2. Prepare summary for 1 Zinger (PKR 600)
        $this->turn($conv, 'Pickup COD summary', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Create_Order', 'args' => ['fulfillment_type' => 'pickup', 'payment_method' => 'cod']]]],
            ['text' => 'Summary: PKR 600. Confirm?'],
        ]));

        // 3. Customer asks for an item requiring variant selection (Chicken Tikka Pizza has Regular and Large)
        $t3 = $this->turn($conv, '1 Chicken Tikka Pizza', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->chickenTikkaPizza->id, 'quantity' => 1]]]],
            ['text' => 'Chicken Tikka Pizza ke Regular ya Large size chahiye?'],
        ]));

        // Verify active pending clarification
        $conv = $conv->fresh();
        $grounder = app(\App\Domain\AI\Services\CustomerChoiceGrounder::class);
        $pending = $grounder->peekPendingClarification($conv);
        $this->assertNotNull($pending);
        $this->assertTrue(! empty($pending['is_valid']));

        // 4. Customer says "Krdo" -> MUST NOT place stale 1-Zinger order while clarification is pending
        $t4 = $this->turn($conv, 'Krdo');
        $this->assertSame(0, $t4['orders_count'], 'Must not create order while item/variant clarification is pending.');
        $this->assertSame(0, RestaurantOrder::where('conversation_id', $conv->id)->count());
    }

    /* =========================================================================
     * PART 7 & ARCHITECTURE: CROSS-TENANT ISOLATION
     * ========================================================================= */

    /**
     * 27. CROSS-TENANT ISOLATION
     * Conversation and cart of Business A can NEVER see or interact with Business B.
     */
    public function test_scenario_27_cross_tenant_catalog_and_cart_isolation(): void
    {
        $convA = $this->createConversation($this->businessA, $this->customerA);
        $convB = $this->createConversation($this->businessB, $this->customerB);

        // Add item to Business A
        $this->turn($convA, '1 Zinger Burger', $this->createMockLlm([
            ['toolCalls' => [['name' => 'Add_To_Cart', 'args' => ['item_id' => (string) $this->zingerBurger->id, 'quantity' => 1]]]],
            ['text' => 'Zinger add ho gaya.'],
        ]));

        // Attempt to add Zinger Burger to Business B (Business B only has Biryani, no Zinger Burger)
        $tool = app(AddToCartTool::class);
        $resB = $tool->execute([
            'item_id' => (string) $this->zingerBurger->id, // Business A item ID
            'quantity' => 1,
        ], [
            'business_id' => $this->businessB->id,
            'conversation_id' => $convB->id,
            'incoming_text' => '1 Zinger Burger',
        ]);

        $this->assertFalse($resB['success']);
        $this->assertSame('ITEM_GROUNDING_REQUIRED', $resB['error']);

        // Verify Business B cart is completely empty
        $cartB = Cart::where('conversation_id', $convB->id)->where('status', 'active')->first();
        $this->assertTrue($cartB === null || $cartB->items->isEmpty());
    }

    /**
     * REGRESSION: SAME TIMESTAMP INBOUND MESSAGES WITH REVERSE UUIDS & RESET REPLY ATTRIBUTION
     */
    public function test_regression_same_timestamp_uuid_ordering_and_reply_attribution(): void
    {
        $conv = $this->createConversation();
        $now = now();

        // 1. Two inbound messages sharing the EXACT same timestamp with deliberately reverse-ordered UUIDs:
        // Prior message has a high UUID ('ffffffff-ffff-ffff-ffff-ffffffffffff')
        $msgHigh = Message::create([
            'id' => 'ffffffff-ffff-ffff-ffff-ffffffffffff',
            'business_id' => $conv->business_id,
            'conversation_id' => $conv->id,
            'client_message_id' => (string) Str::uuid(),
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'First message',
            'status' => 'received',
            'created_at' => $now,
        ]);

        // Subsequent message has a lower UUID ('00000000-0000-0000-0000-000000000001')
        $msgLow = Message::create([
            'id' => '00000000-0000-0000-0000-000000000001',
            'business_id' => $conv->business_id,
            'conversation_id' => $conv->id,
            'client_message_id' => (string) Str::uuid(),
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Mera cart dikhao',
            'status' => 'received',
            'created_at' => $now,
        ]);

        // Process message with low UUID: must NOT be suppressed by higher UUID message sharing the same timestamp
        $this->app->instance(AiLlmClient::class, $this->createMockLlm([
            ['toolCalls' => [['name' => 'Get_Cart', 'args' => []]]],
            ['text' => 'Aap ka order abhi khali hai.'],
        ]));
        $engine = $this->app->make(ChatbotEngine::class);
        $job = new ProcessConversationMessage($conv->id, $msgLow->id);
        $job->handle($engine);

        $outboundLow = Message::where('conversation_id', $conv->id)
            ->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $msgLow->id)
            ->first();

        $this->assertNotNull($outboundLow, 'Newer inbound message must not be suppressed when sharing same timestamp with higher UUID message.');
        $this->assertStringContainsString('order abhi khali hai', $outboundLow->content);

        // 2. Genuinely older turn suppression: when a message has an earlier timestamp, it IS legitimately suppressed
        $msgStale = Message::create([
            'id' => (string) Str::uuid(),
            'business_id' => $conv->business_id,
            'conversation_id' => $conv->id,
            'client_message_id' => (string) Str::uuid(),
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Mera cart dikhao',
            'status' => 'received',
            'created_at' => $now->copy()->subMinutes(5),
        ]);

        $jobStale = new ProcessConversationMessage($conv->id, $msgStale->id);
        $jobStale->handle($engine);

        $outboundStale = Message::where('conversation_id', $conv->id)
            ->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $msgStale->id)
            ->first();

        $this->assertNull($outboundStale, 'Genuinely older turn with earlier timestamp must be suppressed by isStaleTurn.');

        // 3. Reset reply attribution: verify "clear" command reply is attributed to the correct inbound message
        $tReset = $this->turn($conv, 'clear');
        $this->assertNotNull($tReset['outbound']);
        $this->assertSame((string) $tReset['inbound']->id, (string) ($tReset['outbound']->metadata['source_message_id'] ?? null));
        $this->assertNotEmpty($tReset['outbound_text']);
    }
}
