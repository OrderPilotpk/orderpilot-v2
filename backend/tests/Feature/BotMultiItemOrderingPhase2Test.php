<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\AddToCartTool;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\BrowseCatalogTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use Tests\Support\CheckoutSummaryFixture;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\KnowledgeFaq;
use App\Models\RestaurantOrder;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BotMultiItemOrderingPhase2Test extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private MenuItem $biryani;
    private MenuItem $tikkaPizza;
    private MenuItem $zingerFillet;
    private MenuItem $bbqTikka;
    private MenuItem $fajitaPizza;
    private MenuItem $doubleZinger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'BarBQ Tonight Fixture',
            'slug' => 'barbq-tonight-fixture',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'metadata' => [
                'ai_enabled' => true,
                'features' => [
                    'order_placement' => true,
                    'catalog_sync' => true,
                    'ai_bot' => true,
                ],
                'accept_orders_when_closed' => true,
                'delivery_fee' => 150,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'easypaisa' => ['enabled' => true, 'account_title' => 'BarBQ Store', 'account_number' => '03001112233'],
                ],
            ],
        ]);

        BusinessAiBillingSetting::create([
            'business_id' => $this->business->id,
            'billing_type' => BusinessAiBillingSetting::BILLING_TYPE_POSTPAID,
            'currency' => 'PKR',
            'managed_fee_mode' => BusinessAiBillingSetting::FEE_MODE_GLOBAL,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Fahad Ahmed',
            'phone' => '+923001112233',
            'delivery_address' => 'House 12, Street 4, Gulshan-e-Iqbal',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'metadata' => [],
        ]);

        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => (string) $this->business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);

        // Seed Canonical Fixture Menu Items
        $catRice = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Rice & Biryani']);
        $catPizza = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Pizzas']);
        $catBurgers = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Burgers & Sandwiches']);
        $catBbq = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'BBQ Specialties']);

        // 1. Chicken Biryani - PKR 380
        $this->biryani = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $catRice->id,
            'name' => 'Chicken Biryani',
            'price' => 380,
            'is_available' => true,
            'aliases' => ['biryani', 'chicken biryani rice'],
        ]);

        // 2. Chicken Tikka Pizza - PKR 1,250
        $this->tikkaPizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $catPizza->id,
            'name' => 'Chicken Tikka Pizza',
            'price' => 1250,
            'is_available' => true,
            'aliases' => ['tikka pizza', 'chicken pizza'],
        ]);

        // 3. Crispy Zinger Fillet - PKR 690
        $this->zingerFillet = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $catBurgers->id,
            'name' => 'Crispy Zinger Fillet',
            'price' => 690,
            'is_available' => true,
            'aliases' => ['zinger fillet', 'crispy fillet burger'],
        ]);

        // Decoy / Distractor Items to test discrimination
        // 4. BBQ Chicken Tikka (Tikka plate, not pizza) - PKR 550
        $this->bbqTikka = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $catBbq->id,
            'name' => 'BBQ Chicken Tikka',
            'price' => 550,
            'is_available' => true,
            'aliases' => ['chicken tikka boti', 'bbq tikka piece'],
        ]);

        // 5. Fajita Pizza - PKR 1,300
        $this->fajitaPizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $catPizza->id,
            'name' => 'Fajita Pizza',
            'price' => 1300,
            'is_available' => true,
        ]);

        // 6. Double Zinger Burger - PKR 890
        $this->doubleZinger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $catBurgers->id,
            'name' => 'Double Zinger Burger',
            'price' => 890,
            'is_available' => true,
        ]);
    }

    /**
     * PRIMARY ACCEPTANCE TEST (M07):
     * Customer sends: "2 biryni krdo or 2 tikka pizza or 1 zinger filet krdo"
     * Expected:
     * - Exactly 3 cart lines
     * - 2x Chicken Biryani @ PKR 380 = PKR 760
     * - 2x Chicken Tikka Pizza @ PKR 1,250 = PKR 2,500
     * - 1x Crispy Zinger Fillet @ PKR 690 = PKR 690
     * - Total Quantity = 5
     * - Subtotal = PKR 3,950
     * - ZERO distractor items added.
     */
    public function test_primary_acceptance_exact_3_item_multi_order_resolves_to_pkr_3950(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 biryni krdo or 2 tikka pizza or 1 zinger filet krdo',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $mockClient = $this->createMock(AiLlmClient::class);
        $mockClient->method('getModel')->willReturn('fake-managed-model');

        // The bot explicitly selects every line; Laravel validates and commits the batch atomically.
        $mockClient->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(
                null,
                [new AiToolCallDTO('Add_To_Cart', [
                    'item_id' => (string) $this->biryani->id,
                    'quantity' => 2,
                    'batch_items' => [
                        ['item_id' => (string) $this->biryani->id, 'quantity' => 2],
                        ['item_id' => (string) $this->tikkaPizza->id, 'quantity' => 2],
                        ['item_id' => (string) $this->zingerFillet->id, 'quantity' => 1],
                    ],
                ], 'call_add_1')],
                null,
                200,
                'gemini'
            ),
            new AiLlmResponse(
                '2 Chicken Biryani, 2 Chicken Tikka Pizza aur 1 Crispy Zinger Fillet aap ke cart mein add kar diye gaye hain. Total bill: PKR 3,950.',
                [],
                null,
                200,
                'gemini'
            )
        );

        $this->app->instance(AiLlmClient::class, $mockClient);

        $job = new ProcessConversationMessage($this->conversation->id, $incomingMessage->id);
        $job->handle(
            $this->app->make(NativeChatbotEngine::class)
        );

        // Verify Cart State in Database
        $cart = Cart::where('conversation_id', $this->conversation->id)
            ->where('business_id', $this->business->id)
            ->where('status', 'active')
            ->with(['items.menuItem'])
            ->first();

        $this->assertNotNull($cart, 'Active cart must exist in database.');
        $this->assertCount(3, $cart->items, 'Cart must contain exactly 3 distinct item lines.');
        $this->assertEquals(5, $cart->items->sum('quantity'), 'Overall quantity must equal exactly 5.');
        $this->assertEquals(3950.00, (float) $cart->subtotal, 'Cart subtotal must equal exactly PKR 3,950.');

        // Verify line items and quantities
        $biryaniLine = $cart->items->firstWhere('menu_item_id', $this->biryani->id);
        $this->assertNotNull($biryaniLine, 'Chicken Biryani must be present in cart.');
        $this->assertEquals(2, $biryaniLine->quantity);
        $this->assertEquals(380.00, (float) $biryaniLine->unit_price);
        $this->assertEquals(760.00, (float) $biryaniLine->line_total);

        $pizzaLine = $cart->items->firstWhere('menu_item_id', $this->tikkaPizza->id);
        $this->assertNotNull($pizzaLine, 'Chicken Tikka Pizza must be present in cart.');
        $this->assertEquals(2, $pizzaLine->quantity);
        $this->assertEquals(1250.00, (float) $pizzaLine->unit_price);
        $this->assertEquals(2500.00, (float) $pizzaLine->line_total);

        $zingerLine = $cart->items->firstWhere('menu_item_id', $this->zingerFillet->id);
        $this->assertNotNull($zingerLine, 'Crispy Zinger Fillet must be present in cart.');
        $this->assertEquals(1, $zingerLine->quantity);
        $this->assertEquals(690.00, (float) $zingerLine->unit_price);
        $this->assertEquals(690.00, (float) $zingerLine->line_total);

        // Verify that NO distractor items were added
        $this->assertNull($cart->items->firstWhere('menu_item_id', $this->bbqTikka->id));
        $this->assertNull($cart->items->firstWhere('menu_item_id', $this->fajitaPizza->id));
        $this->assertNull($cart->items->firstWhere('menu_item_id', $this->doubleZinger->id));
    }

    /**
     * M08: Retry of same webhook / incoming message produces ZERO duplicate additions.
     */
    public function test_retry_same_message_or_webhook_produces_zero_duplicate_writes(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 biryni krdo or 2 tikka pizza or 1 zinger filet krdo',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $tool = $this->app->make(AddToCartTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $incomingMessage->content,
            'incoming_message_id' => (string) $incomingMessage->id,
        ];

        // First execution
        $batchArgs = [
            'item_id' => (string) $this->biryani->id,
            'quantity' => 2,
            'batch_items' => [
                ['item_id' => (string) $this->biryani->id, 'quantity' => 2],
                ['item_id' => (string) $this->tikkaPizza->id, 'quantity' => 2],
                ['item_id' => (string) $this->zingerFillet->id, 'quantity' => 1],
            ],
        ];
        $res1 = $tool->execute($batchArgs, $context);
        $this->assertTrue($res1['success']);
        $this->assertSame('CART_UPDATED', $res1['message']);
        $this->assertEquals(3950.00, (float) $res1['subtotal']);

        // Check DB state after 1st run
        $cart1 = Cart::where('conversation_id', $this->conversation->id)->with('items')->first();
        $this->assertCount(3, $cart1->items);
        $this->assertEquals(5, $cart1->items->sum('quantity'));

        // Retry same execution with same incoming_message_id
        $res2 = $tool->execute($batchArgs, $context);
        $this->assertTrue($res2['success']);

        // Check DB state after retry: must remain strictly 3 items and 5 total quantity!
        $cart2 = Cart::where('conversation_id', $this->conversation->id)->with('items')->first();
        $this->assertCount(3, $cart2->items);
        $this->assertEquals(5, $cart2->items->sum('quantity'));
        $this->assertEquals(3950.00, (float) $cart2->subtotal);
    }

    /** Unknown item text after an address must not disappear from the atomic batch check. */
    public function test_unknown_item_after_address_is_not_silently_treated_as_address_continuation(): void
    {
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $this->assertFalse($grounder->isAddressContinuationSegment('sushi chahiye', true, $this->conversation));
        $this->assertTrue($grounder->isAddressContinuationSegment('Gulshan-e-Iqbal', true, $this->conversation));

        $plan = $grounder->parseMultiItemOrder(
            (string) $this->business->id,
            '2 Chicken Biryani, House 1 Street 2, sushi chahiye',
            $this->conversation
        );

        $this->assertSame('has_unmatched', $plan['status']);
        $this->assertNotEmpty($plan['unmatched_segments']);
    }

    public function test_bot_multi_item_batch_requires_complete_canonical_manifest_before_atomic_commit(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 biryni krdo or 2 tikka pizza or 1 zinger filet krdo',
            'status' => 'received',
            'message_type' => 'text',
        ]);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $message->content,
            'incoming_message_id' => (string) $message->id,
        ];
        $tool = $this->app->make(AddToCartTool::class);

        $missing = $tool->execute(['item_id' => (string) $this->biryani->id], $context);
        $this->assertSame('BATCH_SELECTION_REQUIRED', $missing['error']);
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->count());

        $incomplete = $tool->execute([
            'item_id' => (string) $this->biryani->id,
            'batch_items' => [
                ['item_id' => (string) $this->biryani->id, 'quantity' => 2],
                ['item_id' => (string) $this->tikkaPizza->id, 'quantity' => 2],
            ],
        ], $context);
        $this->assertSame('BATCH_SELECTION_REQUIRED', $incomplete['error']);
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->count());

        $wrongQuantity = $tool->execute([
            'item_id' => (string) $this->biryani->id,
            'batch_items' => [
                ['item_id' => (string) $this->biryani->id, 'quantity' => 3],
                ['item_id' => (string) $this->tikkaPizza->id, 'quantity' => 2],
                ['item_id' => (string) $this->zingerFillet->id, 'quantity' => 1],
            ],
        ], $context);
        $this->assertSame('BATCH_SELECTION_REQUIRED', $wrongQuantity['error']);
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->count());

        $complete = $tool->execute([
            'item_id' => (string) $this->biryani->id,
            'batch_items' => [
                ['item_id' => (string) $this->biryani->id, 'quantity' => 2],
                ['item_id' => (string) $this->tikkaPizza->id, 'quantity' => 2],
                ['item_id' => (string) $this->zingerFillet->id, 'quantity' => 1],
            ],
        ], $context);
        $this->assertTrue($complete['success']);
        $this->assertSame(3, $complete['items_count']);
        $this->assertEquals(3950, $complete['subtotal']);
    }

    public function test_one_item_with_address_context_does_not_require_multi_item_manifest(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '1 Chicken Biryani, House 12 Street 4',
            'status' => 'received',
            'message_type' => 'text',
        ]);
        $result = $this->app->make(AddToCartTool::class)->execute([
            'item_id' => (string) $this->biryani->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $message->content,
            'incoming_message_id' => (string) $message->id,
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['items_count']);
    }

    /**
     * M10: Single unavailable item in batch halts mutation with zero partial writes.
     */
    public function test_single_unavailable_item_in_batch_aborts_entire_mutation_with_no_partial_writes(): void
    {
        // Mark Biryani as unavailable
        $this->biryani->update(['is_available' => false]);

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 biryni krdo or 2 tikka pizza or 1 zinger filet krdo',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $tool = $this->app->make(AddToCartTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $incomingMessage->content,
            'incoming_message_id' => (string) $incomingMessage->id,
        ];

        $res = $tool->execute(['item_id' => 'Chicken Biryani'], $context);

        $this->assertFalse($res['success']);
        $this->assertEquals('ITEM_UNAVAILABLE', $res['error']);
        $this->assertStringContainsString('Chicken Biryani', $res['message']);
        $this->assertSame('rejected', $res['action_receipt']['result'] ?? null);
        $this->assertSame('item_unavailable', $res['action_receipt']['reason'] ?? null);

        // Verify that NO items were written to the active cart
        $cart = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->with('items')->first();
        $this->assertTrue($cart === null || $cart->items->isEmpty(), 'Cart must remain completely empty on unavailable batch item.');
    }

    /**
     * M11: Ambiguous product mention triggers targeted clarification without silent selection.
     */
    public function test_ambiguous_generic_item_mention_triggers_targeted_clarification(): void
    {
        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 pizza or 1 zinger filet krdo',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $tool = $this->app->make(AddToCartTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $incomingMessage->content,
            'incoming_message_id' => (string) $incomingMessage->id,
        ];

        $res = $tool->execute(['item_id' => 'pizza'], $context);

        $this->assertFalse($res['success']);
        $this->assertTrue($res['clarification_required']);
        $this->assertEquals('ITEM_SELECTION_REQUIRED', $res['error']);

        // Check candidates contain both Chicken Tikka Pizza and Fajita Pizza
        $candidateNames = array_column($res['candidate_items'], 'name');
        $this->assertContains('Chicken Tikka Pizza', $candidateNames);
        $this->assertContains('Fajita Pizza', $candidateNames);

        // Verify zero items added to cart
        $cart = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->with('items')->first();
        $this->assertTrue($cart === null || $cart->items->isEmpty());
    }

    /**
     * M25: Item negation/correction in message prevents negated item from being added.
     */
    public function test_item_negation_in_customer_message_prevents_unwanted_item_addition(): void
    {
        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'biryani nahi chahiye, 2 tikka pizza aur 1 zinger filet krdo',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $tool = $this->app->make(AddToCartTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $incomingMessage->content,
            'incoming_message_id' => (string) $incomingMessage->id,
        ];

        $selectedItems = [
            ['item_id' => (string) $this->tikkaPizza->id, 'quantity' => 2],
            ['item_id' => (string) $this->zingerFillet->id, 'quantity' => 1],
        ];
        $missingExclusion = $tool->execute([
            'item_id' => (string) $this->tikkaPizza->id,
            'batch_items' => $selectedItems,
        ], $context);
        $this->assertSame('UNMATCHED_ITEMS_IN_BATCH', $missingExclusion['error']);
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->count());

        $invalidExclusion = $tool->execute([
            'item_id' => (string) $this->tikkaPizza->id,
            'excluded_segments' => ['biryani nahi'],
            'batch_items' => $selectedItems,
        ], $context);
        $this->assertSame('INVALID_EXCLUDED_SEGMENTS', $invalidExclusion['error']);
        $this->assertSame(0, Cart::where('conversation_id', $this->conversation->id)->count());

        $res = $tool->execute([
            'item_id' => (string) $this->tikkaPizza->id,
            'excluded_segments' => ['biryani nahi chahiye'],
            'batch_items' => $selectedItems,
        ], $context);

        $this->assertTrue($res['success']);

        $cart = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->with('items')->first();
        $this->assertNotNull($cart);

        // Biryani must NOT be in cart
        $this->assertNull($cart->items->firstWhere('menu_item_id', $this->biryani->id));

        // 2 Tikka Pizza + 1 Zinger Fillet must be in cart
        $this->assertCount(2, $cart->items);
        $this->assertEquals(3, $cart->items->sum('quantity'));
        $this->assertEquals(3190.00, (float) $cart->subtotal); // (2*1250) + 690 = 3190
    }

    /**
     * M12: Out-of-tenant item ID / alias rejection.
     */
    public function test_cross_tenant_item_id_and_alias_are_rejected(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Tenant',
            'slug' => 'other-tenant-'.\Illuminate\Support\Str::random(5),
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
        ]);
        $otherCategory = MenuCategory::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Foreign Category',
        ]);
        $otherItem = MenuItem::create([
            'business_id' => $otherBusiness->id,
            'category_id' => $otherCategory->id,
            'name' => 'Foreign Special Dish',
            'price' => 500,
            'is_available' => true,
        ]);

        $tool = $this->app->make(AddToCartTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'trusted_programmatic_context' => true,
        ];

        $res = $tool->execute(['item_id' => (string) $otherItem->id], $context);
        $this->assertArrayHasKey('error', $res);
    }

    /**
     * Grounder typo tests: individual phrase matching
     */
    public function test_customer_choice_grounder_resolves_common_typos(): void
    {
        $grounder = $this->app->make(CustomerChoiceGrounder::class);
        $items = MenuItem::where('business_id', $this->business->id)->where('is_available', true)->get();

        // 1. "biryni" -> Chicken Biryani
        $match1 = $grounder->matchPhraseToMenuItems($items, 'biryni');
        $this->assertEquals('resolved', $match1['status']);
        $this->assertEquals('Chicken Biryani', $match1['item']->name);

        // 2. "tikka pizza" -> Chicken Tikka Pizza (not BBQ Chicken Tikka or Fajita Pizza)
        $match2 = $grounder->matchPhraseToMenuItems($items, 'tikka pizza');
        $this->assertEquals('resolved', $match2['status']);
        $this->assertEquals('Chicken Tikka Pizza', $match2['item']->name);

        // 3. "zinger filet" -> Crispy Zinger Fillet (not Double Zinger Burger)
        $match3 = $grounder->matchPhraseToMenuItems($items, 'zinger filet');
        $this->assertEquals('resolved', $match3['status']);
        $this->assertEquals('Crispy Zinger Fillet', $match3['item']->name);

        // Normal Roman-Urdu spelling slips must be handled by the general
        // token matcher, not by restaurant-specific keyword patches.
        $match4 = $grounder->matchPhraseToMenuItems($items, 'tikka piza');
        $this->assertEquals('resolved', $match4['status']);
        $this->assertEquals('Chicken Tikka Pizza', $match4['item']->name);
    }

    /**
     * Factual Validator lock: "Added Mutton BBQ Plate to your cart" must not bypass validation.
     */
    public function test_factual_validator_rejects_fictional_dish_in_cart_reply(): void
    {
        $validator = $this->app->make(CatalogFactualValidator::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'target_language' => 'roman_urdu',
        ];

        $toolTraces = [
            [
                'tool' => 'Add_To_Cart',
                'args' => ['item_id' => (string) $this->biryani->id, 'quantity' => 1],
                'result' => [
                    'success' => true,
                    'added_item' => [
                        'name' => 'Chicken Biryani',
                        'unit_price' => 380,
                        'quantity' => 1,
                    ],
                    'total' => 380,
                ],
            ],
        ];

        $reply = 'Added Mutton BBQ Plate to your cart. Cart total: PKR 380.';
        $validated = $validator->validate($reply, '1 biryani krdo', $context, $toolTraces);

        $this->assertContains($validated['status'], ['repaired', 'rejected']);
        $this->assertStringNotContainsString('Mutton BBQ Plate', $validated['reply']);
    }

    public function test_factual_validator_rejects_cart_success_claim_when_mutation_failed(): void
    {
        $validator = $this->app->make(CatalogFactualValidator::class);

        $validated = $validator->validate(
            'Chicken Biryani cart mein add kar diya hai. Total: Rs 380.',
            '1 biryani krdo',
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'target_language' => 'roman_urdu',
            ],
            [[
                'tool' => 'Add_To_Cart',
                'result' => [
                    'success' => false,
                    'error' => 'VARIANT_SELECTION_REQUIRED',
                    'message' => 'Please select a variant before adding this item.',
                    'clarification_required' => true,
                ],
            ]]
        );

        $this->assertFalse($validated['is_valid']);
        $this->assertContains('uncommitted_cart_mutation_claimed_as_success', $validated['violations']);
        $this->assertStringNotContainsString('cart mein add kar diya hai', $validated['reply']);
    }

    public function test_factual_validator_uses_successful_cart_receipt_total(): void
    {
        $validator = $this->app->make(CatalogFactualValidator::class);

        $validated = $validator->validate(
            'Chicken Biryani cart mein add kar diya hai. Total: Rs 999.',
            '1 biryani krdo',
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'target_language' => 'roman_urdu',
            ],
            [[
                'tool' => 'Add_To_Cart',
                'result' => [
                    'success' => true,
                    'added_item' => [
                        'name' => 'Chicken Biryani',
                        'unit_price' => 380,
                        'quantity' => 1,
                    ],
                    'total' => 380,
                    'subtotal' => 380,
                ],
            ]]
        );

        $this->assertStringContainsString('380', $validated['reply']);
        $this->assertStringNotContainsString('999', $validated['reply']);
    }

    public function test_factual_validator_uses_final_receipt_for_multiple_successful_additions(): void
    {
        $validator = $this->app->make(CatalogFactualValidator::class);

        $validated = $validator->validate(
            'Chicken Biryani cart mein add kar diya hai. Chicken Tikka Pizza bhi note kar liya hai. Total: Rs 1,630.',
            'biryani aur tikka pizza',
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'target_language' => 'roman_urdu',
            ],
            [
                [
                    'tool' => 'Add_To_Cart',
                    'result' => [
                        'success' => true,
                        'added_item' => [
                            'name' => 'Chicken Tikka Pizza',
                            'unit_price' => 1250,
                            'quantity' => 1,
                        ],
                        'total' => 1630,
                        'subtotal' => 1630,
                    ],
                ],
                [
                    'tool' => 'Add_To_Cart',
                    'result' => [
                        'success' => true,
                        'added_item' => [
                            'name' => 'Chicken Biryani',
                            'unit_price' => 380,
                            'quantity' => 1,
                        ],
                        'total' => 380,
                        'subtotal' => 380,
                    ],
                ],
            ]
        );

        $this->assertStringContainsString('Chicken Biryani', $validated['reply']);
        $this->assertStringContainsString('Chicken Tikka Pizza', $validated['reply']);
        $this->assertStringContainsString('1,630', $validated['reply']);
        $this->assertStringNotContainsString('Total: Rs 380', $validated['reply']);
    }

    public function test_variant_resolution_uses_sibling_mutation_receipt_name_in_reply(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $variant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->biryani->id,
            'name' => 'Large',
            'price_override' => 380,
        ]);
        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'variant_selection',
                    'menu_item_id' => (string) $this->biryani->id,
                    'quantity' => 1,
                    'created_at' => now()->toIso8601String(),
                ],
                'pending_order_plan' => [
                    'created_at' => now()->toIso8601String(),
                    'intents' => [
                        [
                            'state' => 'awaiting_variant',
                            'requires_variant' => true,
                            'menu_item_id' => (string) $this->biryani->id,
                            'quantity' => 1,
                        ],
                        [
                            'state' => 'pending',
                            'requires_variant' => false,
                            'menu_item_id' => (string) $this->tikkaPizza->id,
                            'quantity' => 1,
                            'item_name' => 'Planned but incorrect name',
                        ],
                    ],
                ],
            ],
        ]);
        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'large',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        (new ProcessConversationMessage($this->conversation->id, $incomingMessage->id))
            ->handle($this->app->make(NativeChatbotEngine::class));

        $reply = Message::where('conversation_id', $this->conversation->id)
            ->where('metadata->intent', 'variant_clarification_resolved')
            ->latest('id')
            ->firstOrFail();

        $this->assertStringContainsString('Chicken Tikka Pizza', $reply->content);
        $this->assertStringNotContainsString('Planned but incorrect name', $reply->content);
        $this->assertStringContainsString('1,780', $reply->content);
        $this->assertNotNull($variant);
    }

    /**
     * A fuzzy-grounded sibling must survive when the first requested item needs
     * a variant clarification. The pending plan is later replayed from this
     * server-created state after the customer chooses that variant.
     */
    public function test_variant_clarification_preserves_fuzzy_grounded_sibling_and_quantity(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $variantItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->tikkaPizza->category_id,
            'name' => 'Variant Candidate',
            'price' => 100,
            'is_available' => true,
        ]);
        $siblingItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->tikkaPizza->category_id,
            'name' => 'Fuzzy Sibling',
            'price' => 200,
            'is_available' => true,
        ]);
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $variantItem->id,
            'name' => 'Regular',
            'price_override' => 100,
        ]);
        $selectedVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $variantItem->id,
            'name' => 'Large',
            'price_override' => 150,
        ]);

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 variant candidate krdo aur do fuzzy siblin',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        $result = $this->app->make(AddToCartTool::class)->execute(
            ['item_id' => (string) $variantItem->id, 'quantity' => 2],
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'incoming_text' => $incomingMessage->content,
                'incoming_message_id' => (string) $incomingMessage->id,
            ]
        );

        $this->assertFalse($result['success']);
        $this->assertSame('VARIANT_SELECTION_REQUIRED', $result['error']);

        $plan = $this->conversation->fresh()->metadata['pending_order_plan'] ?? [];
        $sibling = collect($plan['intents'] ?? [])->firstWhere('menu_item_id', (string) $siblingItem->id);

        $this->assertNotNull($sibling);
        $this->assertSame(2, $sibling['quantity']);
        $this->assertFalse($sibling['requires_variant']);

        $variantMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'large',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        (new ProcessConversationMessage($this->conversation->id, $variantMessage->id))
            ->handle($this->app->make(NativeChatbotEngine::class));

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->with('items')
            ->firstOrFail();
        $this->assertSame(2, $cart->items->firstWhere('menu_item_id', $variantItem->id)->quantity);
        $this->assertSame(2, $cart->items->firstWhere('menu_item_id', $siblingItem->id)->quantity);
        $expectedSubtotal = (2 * (float) $selectedVariant->price_override) + (2 * (float) $siblingItem->price);
        $this->assertSame($expectedSubtotal, (float) $cart->subtotal);
        $expectedTotal = $expectedSubtotal + (float) data_get($this->business->fresh()->metadata, 'delivery_fee', 0);
        $this->assertSame($expectedTotal, (float) $cart->total);

        $reply = Message::where('conversation_id', $this->conversation->id)
            ->where('metadata->intent', 'variant_clarification_resolved')
            ->latest('id')
            ->firstOrFail();
        $this->assertStringContainsString('Fuzzy Sibling', $reply->content);
        $this->assertStringContainsString((string) (int) $expectedTotal, $reply->content);
    }

    public function test_item_choice_advances_the_saved_multi_item_plan_to_the_next_variant(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $fries = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->tikkaPizza->category_id,
            'name' => 'Cheesy Loaded Fries',
            'price' => 450,
            'is_available' => true,
        ]);
        $masalaFries = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->tikkaPizza->category_id,
            'name' => 'Masala Fries',
            'price' => 300,
            'is_available' => true,
        ]);
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->tikkaPizza->id,
            'name' => 'Medium',
            'price_override' => 1250,
        ]);
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->tikkaPizza->id,
            'name' => 'Large',
            'price_override' => 1450,
        ]);

        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'item_selection',
                    'candidate_item_ids' => [(string) $fries->id, (string) $masalaFries->id],
                    'candidate_item_names' => [$fries->name, $masalaFries->name],
                    'quantity' => 2,
                    'created_at' => now()->toIso8601String(),
                ],
                'pending_order_plan' => [
                    'created_at' => now()->toIso8601String(),
                    'intents' => [
                        [
                            'state' => 'awaiting_variant',
                            'requires_variant' => true,
                            'menu_item_id' => (string) $this->tikkaPizza->id,
                            'quantity' => 1,
                        ],
                        [
                            'state' => 'pending',
                            'requires_variant' => false,
                            'menu_item_id' => (string) $this->biryani->id,
                            'quantity' => 3,
                        ],
                    ],
                ],
            ],
        ]);

        $choice = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'cheesy load fres',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        (new ProcessConversationMessage($this->conversation->id, $choice->id))
            ->handle($this->app->make(NativeChatbotEngine::class));

        $pending = $this->app->make(CustomerChoiceGrounder::class)
            ->getPendingClarification($this->conversation->fresh());
        $this->assertSame('variant_selection', $pending['type']);
        $this->assertSame((string) $this->tikkaPizza->id, $pending['menu_item_id']);

        $cart = Cart::where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->with('items')
            ->firstOrFail();
        $this->assertSame(2, $cart->items->firstWhere('menu_item_id', $fries->id)->quantity);
        $this->assertSame(3, $cart->items->firstWhere('menu_item_id', $this->biryani->id)->quantity);
        $this->assertNull($cart->items->firstWhere('menu_item_id', $this->tikkaPizza->id));

        $reply = Message::where('conversation_id', $this->conversation->id)
            ->where('metadata->intent', 'item_clarification_resolved')
            ->latest('id')
            ->firstOrFail();
        $this->assertStringContainsString('Cheesy Loaded Fries', $reply->content);
        $this->assertStringContainsString('Chicken Tikka Pizza ka size/variant', $reply->content);
    }

    public function test_business_authored_faq_turn_reaches_chatbot_engine(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $faq = KnowledgeFaq::create([
            'business_id' => $this->business->id,
            'question' => 'Kya family seating available hai?',
            'answer' => 'Ji haan, family seating available hai.',
            'category' => 'restaurant_info',
            'is_active' => true,
        ]);
        $question = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Kya family seating available hai?',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->once())->method('respond')
            ->willReturn(['success' => true, 'reply' => 'Ji haan, family seating available hai.', 'intent' => 'knowledge_faq', 'used_tools' => ['Search_Knowledge'], 'tool_traces' => []]);
        (new ProcessConversationMessage($this->conversation->id, $question->id))->handle($engine);

        $reply = Message::where('conversation_id', $this->conversation->id)
            ->where('metadata->intent', 'knowledge_faq')
            ->sole();
        $this->assertSame('Ji haan, family seating available hai.', $reply->content);
        $this->assertContains('Search_Knowledge', $reply->metadata['used_tools']);
    }

    public function test_english_hello_receives_an_english_greeting_not_an_urdu_salutation(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $hello = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
            'message_type' => 'text',
            'status' => 'received',
        ]);

        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->once())->method('respond')
            ->willReturn(['success' => true, 'reply' => 'Hello! How can I help you?', 'intent' => 'greeting', 'used_tools' => [], 'tool_traces' => []]);
        (new ProcessConversationMessage($this->conversation->id, $hello->id))->handle($engine);

        $reply = Message::where('conversation_id', $this->conversation->id)
            ->where('metadata->intent', 'greeting')
            ->sole();
        $this->assertStringStartsWith('Hello!', $reply->content);
        $this->assertStringNotContainsString('Walaikum Assalam', $reply->content);
    }

    public function test_delivery_address_is_saved_as_checkout_state_not_misreported_as_a_cart_failure(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $this->app->make(AddToCartTool::class)->execute([
            'item_id' => (string) $this->biryani->id,
            'quantity' => 1,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'trusted_programmatic_context' => true,
        ]);
        $address = 'House 566/C Latifabad Unit 5 near Bhitai Hospital';
        $incoming = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => $address,
            'message_type' => 'text',
            'status' => 'received',
        ]);

        $addressResult = app(SetDeliveryAddressTool::class)->execute(['delivery_address' => $address], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_message_id' => (string) $incoming->id,
            'incoming_text' => $address,
        ]);
        $this->assertTrue($addressResult['success']);
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->once())->method('respond')
            ->willReturn(['success' => true, 'reply' => 'Address save ho gaya hai. Payment method bata dein.', 'intent' => 'delivery_address_saved', 'used_tools' => ['Set_Delivery_Address'], 'tool_traces' => [['tool' => 'Set_Delivery_Address', 'result' => $addressResult]]]);
        (new ProcessConversationMessage($this->conversation->id, $incoming->id))->handle($engine);

        $reply = Message::where('conversation_id', $this->conversation->id)
            ->where('metadata->intent', 'delivery_address_saved')
            ->sole();
        $this->assertStringContainsString('Address save ho gaya', $reply->content);
        $this->assertSame(
            mb_strtolower($address),
            mb_strtolower((string) data_get($this->conversation->fresh()->metadata, 'delivery_address'))
        );
    }

    public function test_continuous_multi_item_delivery_checkout_creates_one_order_on_confirmation_replay(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $this->tikkaPizza->update(['aliases' => ['chicken tikka']]);
        $this->zingerFillet->update(['aliases' => ['zingar']]);
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->tikkaPizza->id,
            'name' => 'Regular',
            'price_override' => $this->tikkaPizza->price,
        ]);
        $selectedVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->tikkaPizza->id,
            'name' => 'Large',
            'price_override' => $this->tikkaPizza->price + 250,
        ]);

        $address = (string) $this->customer->delivery_address;
        $conversationLlm = new class($this->tikkaPizza->id, $address) implements AiLlmClient
        {
            private int $step = 0;

            public function __construct(
                private readonly string $itemId,
                private readonly string $address
            ) {}

            public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?\App\Domain\AI\Metering\AiProviderCallContext $meteringContext = null): AiLlmResponse
            {
                if (str_contains((string) $systemInstruction, "ALREADY been completed")) {
                    $facts = json_decode((string) substr((string) $systemInstruction, strrpos((string) $systemInstruction, 'Facts: ') + 7), true);
                    $items = collect($facts['persisted_items'] ?? [])->map(fn ($item) => ($item['quantity'] ?? 1).'x '.($item['name'] ?? '').' '.($item['variant'] ?? ''))->implode(', ');
                    $choice = $facts['next_choice'] ?? null;
                    $question = $choice ? ' Ab '.$choice['item'].' ke liye '.implode(' ya ', $choice['options']).' mein se konsa chahiye?' : '';

                    return new AiLlmResponse($items.' cart mein shamil hain. Total PKR '.($facts['cart_total'] ?? 0).'.'.$question, []);
                }
                if (str_contains((string) $systemInstruction, 'complete customer-facing order summary')) {
                    $payload = json_decode((string) ($messages[0]->parts[0]->text ?? ''), true);

                    return new AiLlmResponse(CheckoutSummaryFixture::fromFacts($payload['checkout_facts'] ?? []), []);
                }
                $this->step++;

                return match ($this->step) {
                    1, 3 => new AiLlmResponse(null, [new AiToolCallDTO('Add_To_Cart', [
                        'item_id' => $this->itemId,
                        'quantity' => 2,
                    ], 'add_'.$this->step)]),
                    2 => new AiLlmResponse('Aap item select kar dein.', []),
                    4 => new AiLlmResponse('Aap size select kar dein.', []),
                    5 => new AiLlmResponse(null, [new AiToolCallDTO('Create_Order', [
                        'fulfillment_type' => 'delivery',
                        'delivery_address' => $this->address,
                        'payment_method' => 'cod',
                    ], 'checkout_call')]),
                    default => new AiLlmResponse('Aap ka order summary tayyar hai. Kya main confirm kar doon?', []),
                };
            }

            public function getModel(): string
            {
                return 'test-continuous-conversation-llm';
            }
        };
        $this->app->instance(AiLlmClient::class, $conversationLlm);

        $request = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 chicken tikka krdo aur do zingar',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        (new ProcessConversationMessage($this->conversation->id, $request->id))
            ->handle($this->app->make(NativeChatbotEngine::class));
        $initialPending = $this->app->make(CustomerChoiceGrounder::class)
            ->getPendingClarification($this->conversation->fresh());
        $directMatch = $this->app->make(CustomerChoiceGrounder::class)->matchPhraseToMenuItems(
            MenuItem::where('business_id', $this->business->id)->with('variants')->get(),
            '2 chicken tikka'
        );
        $this->assertSame('ambiguous', $directMatch['status']);
        $this->assertNotNull($initialPending);
        $this->assertSame('item_selection', $initialPending['type']);
        $initialPlan = $this->conversation->fresh()->metadata['pending_order_plan'] ?? [];
        $this->assertNotNull(collect($initialPlan['intents'] ?? [])->firstWhere('menu_item_id', (string) $this->zingerFillet->id));

        $itemChoice = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => $this->tikkaPizza->name,
            'message_type' => 'text',
            'status' => 'received',
        ]);
        (new ProcessConversationMessage($this->conversation->id, $itemChoice->id))
            ->handle($this->app->make(NativeChatbotEngine::class));
        $variantPending = $this->app->make(CustomerChoiceGrounder::class)
            ->getPendingClarification($this->conversation->fresh());
        $this->assertSame('variant_selection', $variantPending['type']);

        $variantChoice = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'large',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        (new ProcessConversationMessage($this->conversation->id, $variantChoice->id))
            ->handle($this->app->make(NativeChatbotEngine::class));

        $variantReply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->reply_to_message_id', (string) $variantChoice->id)
            ->firstOrFail();
        $this->assertStringContainsString('Total PKR', $variantReply->content);

        $cart = Cart::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->with('items')
            ->firstOrFail();
        $this->assertSame(2, $cart->items->firstWhere('menu_item_id', $this->tikkaPizza->id)->quantity);
        $this->assertSame(2, $cart->items->firstWhere('menu_item_id', $this->zingerFillet->id)->quantity);
        $expectedSubtotal = (2 * (float) $selectedVariant->price_override) + (2 * (float) $this->zingerFillet->price);
        $this->assertSame($expectedSubtotal, (float) $cart->subtotal);
        $expectedDeliveryFee = (float) data_get($this->business->fresh()->metadata, 'delivery_fee', 0);
        $this->assertSame($expectedDeliveryFee, (float) $cart->delivery_fee);
        $this->assertSame($expectedSubtotal + $expectedDeliveryFee, (float) $cart->total);

        $addressMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => "Mera delivery address {$address} hai",
            'message_type' => 'text',
            'status' => 'received',
        ]);
        $addressResult = $this->app->make(SetDeliveryAddressTool::class)->execute(
            ['delivery_address' => $address],
            [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $this->conversation->id,
                'incoming_text' => $addressMessage->content,
                'incoming_message_id' => (string) $addressMessage->id,
            ]
        );
        $this->assertTrue($addressResult['success']);

        $checkoutMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'delivery aur cash on delivery',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        (new ProcessConversationMessage($this->conversation->id, $checkoutMessage->id))
            ->handle($this->app->make(NativeChatbotEngine::class));

        $pending = $this->app->make(OrderConfirmationGuard::class)->getPending($this->conversation->fresh());
        $this->assertSame(OrderConfirmationGuard::STATE_AWAITING, $pending['state']);
        $this->assertSame('delivery', $pending['fulfillment_type']);
        $this->assertSame($address, $pending['delivery_address']);
        $this->assertSame('cod', $pending['payment_method']);
        $this->assertSame((float) $cart->fresh()->subtotal, (float) $pending['subtotal']);
        $this->assertSame((float) $cart->fresh()->delivery_fee, (float) $pending['delivery_fee']);
        $this->assertSame((float) $cart->fresh()->total, (float) $pending['total']);

        $confirmation = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Krdo',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        $job = new ProcessConversationMessage($this->conversation->id, $confirmation->id);
        $job->handle(new class implements ChatbotEngine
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
                    'tool_traces' => [['tool' => 'Create_Order', 'args' => $args, 'result' => $result]],
                ];
            }
        });

        $this->assertSame(1, RestaurantOrder::where('business_id', $this->business->id)->where('conversation_id', $this->conversation->id)->count());
        $order = RestaurantOrder::where('business_id', $this->business->id)
            ->where('conversation_id', $this->conversation->id)
            ->with('items')
            ->sole();
        $this->assertSame(2, $order->items->firstWhere('menu_item_id', $this->tikkaPizza->id)->quantity);
        $this->assertSame(2, $order->items->firstWhere('menu_item_id', $this->zingerFillet->id)->quantity);
        $this->assertSame('cod', $order->payment_method);
        $this->assertSame((float) $cart->fresh()->total, (float) $order->total);

        $job->handle($this->app->make(NativeChatbotEngine::class));
        $this->assertSame(1, RestaurantOrder::where('conversation_id', $this->conversation->id)->count());
    }

    public function test_new_single_item_variant_selection_does_not_replay_consumed_multi_item_plan(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $variant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->biryani->id,
            'name' => 'Large',
            'price_override' => 380,
        ]);
        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'variant_selection',
                    'menu_item_id' => (string) $this->biryani->id,
                    'quantity' => 1,
                    'created_at' => now()->toIso8601String(),
                ],
                'pending_order_plan' => [
                    'created_at' => now()->toIso8601String(),
                    'intents' => [
                        [
                            'state' => 'awaiting_variant',
                            'requires_variant' => true,
                            'menu_item_id' => (string) $this->biryani->id,
                            'quantity' => 1,
                        ],
                        [
                            'state' => 'pending',
                            'requires_variant' => false,
                            'menu_item_id' => (string) $this->tikkaPizza->id,
                            'quantity' => 1,
                        ],
                    ],
                ],
            ],
        ]);

        $firstMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'large',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        (new ProcessConversationMessage($this->conversation->id, $firstMessage->id))
            ->handle($this->app->make(NativeChatbotEngine::class));

        $this->assertArrayNotHasKey('pending_order_plan', $this->conversation->fresh()->metadata);

        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => [
                    'type' => 'variant_selection',
                    'menu_item_id' => (string) $this->biryani->id,
                    'quantity' => 1,
                    'created_at' => now()->toIso8601String(),
                ],
            ],
        ]);
        $secondMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'large',
            'message_type' => 'text',
            'status' => 'received',
        ]);
        (new ProcessConversationMessage($this->conversation->id, $secondMessage->id))
            ->handle($this->app->make(NativeChatbotEngine::class));

        $cart = Cart::where('conversation_id', $this->conversation->id)
            ->where('status', 'active')
            ->with('items.menuItem')
            ->firstOrFail();

        $pizzaLine = $cart->items->firstWhere('menu_item_id', $this->tikkaPizza->id);
        $this->assertNotNull($pizzaLine);
        $this->assertSame(1, $pizzaLine->quantity);
        $this->assertNotNull($variant);
    }

    /**
     * Multi-item order must fail closed if ANY non-negated segment is unmatched (zero partial writes).
     * Regression for "2 biryni aur 1 unknown burger aur 2 tikka pizza".
     */
    public function test_multi_item_order_fails_closed_when_any_segment_is_unmatched_with_zero_partial_writes(): void
    {
        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 biryni aur 1 unknown burger aur 2 tikka pizza',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $tool = $this->app->make(AddToCartTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $incomingMessage->content,
            'incoming_message_id' => (string) $incomingMessage->id,
        ];

        $res = $tool->execute(['item_id' => 'Chicken Biryani'], $context);

        $this->assertFalse($res['success']);
        $this->assertEquals('UNMATCHED_ITEMS_IN_BATCH', $res['error']);
        $this->assertTrue(! empty($res['clarification_required']));
        $this->assertSame('rejected', $res['action_receipt']['result'] ?? null);
        $this->assertNotEmpty($res['action_receipt']['unresolved_lines'] ?? []);

        // Assert ZERO partial writes: neither Biryani nor Tikka Pizza was added to the cart
        $cart = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->with('items')->first();
        $this->assertTrue($cart === null || $cart->items->isEmpty(), 'Cart must have zero partial writes when any batch item is unmatched.');
    }

    /**
     * Regression test: existing pending_clarification -> successful cart mutation -> clear clarification -> retry same incoming_message_id -> zero duplicate additions.
     * Asserts that clearing pending clarification does NOT overwrite or erase committed_cart_batches metadata,
     * and preserves unrelated metadata keys (e.g. customer preferences).
     */
    public function test_pending_clarification_to_cart_mutation_preserves_idempotency_on_retry(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        // 1. Establish existing pending_clarification and unrelated metadata
        $this->conversation->update([
            'metadata' => [
                'customer_preference' => 'extra_spicy',
                'pending_clarification' => [
                    'type' => 'item_selection',
                    'candidate_item_ids' => [(string) $this->biryani->id],
                    'quantity' => 2,
                    'created_at' => now()->toIso8601String(),
                ],
            ],
        ]);

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'chicken biryani',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $tool = $this->app->make(AddToCartTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $incomingMessage->content,
            'incoming_message_id' => (string) $incomingMessage->id,
        ];

        // 2. First execution: resolves clarification and mutates cart
        $res1 = $tool->execute(['item_id' => (string) $this->biryani->id, 'quantity' => 2], $context);
        $this->assertTrue($res1['success']);
        $this->assertFalse(! empty($res1['idempotent_replay']));

        // 3. Verify DB conversation metadata: pending_clarification is cleared, customer_preference preserved, and committed_cart_batches recorded
        $this->conversation->refresh();
        $this->assertArrayNotHasKey('pending_clarification', $this->conversation->metadata ?? []);
        $this->assertEquals('extra_spicy', $this->conversation->metadata['customer_preference'] ?? null);
        $this->assertContains((string) $incomingMessage->id, $this->conversation->metadata['committed_cart_batches'] ?? []);

        // 4. Retry with the same incoming_message_id: must return idempotent replay without mutating cart
        $res2 = $tool->execute(['item_id' => (string) $this->biryani->id, 'quantity' => 2], $context);
        $this->assertTrue($res2['success']);
        $this->assertTrue(! empty($res2['idempotent_replay']));

        // 5. Verify database cart contains exactly 1 item and quantity 2 (zero duplicate additions)
        $cart = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->with('items')->first();
        $this->assertNotNull($cart);
        $this->assertCount(1, $cart->items);
        $this->assertEquals(2, $cart->items->first()->quantity);
        $this->assertEquals(760.00, (float) $cart->subtotal);
    }

    /**
     * Serialized retry test under row-level locking semantics:
     * Simulates two sequential tool invocations representing an incoming webhook retry with identical initial context.
     * Asserts that in-transaction row locking and idempotency recheck yield an idempotent replay on the second attempt with zero duplicate writes.
     * Note: True parallel multi-worker execution across separate OS processes is not simulated in this single-threaded PHPUnit test runner.
     */
    public function test_distinct_cart_actions_from_one_inbound_message_commit_independently_and_replay_exactly_once(): void
    {
        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'one biryani and one pizza',
            'status' => 'received',
            'message_type' => 'text',
        ]);
        $tool = $this->app->make(AddToCartTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_message_id' => (string) $incomingMessage->id,
            'trusted_programmatic_context' => true,
        ];

        $first = $tool->execute(['item_id' => (string) $this->biryani->id, 'quantity' => 1], $context);
        $second = $tool->execute(['item_id' => (string) $this->tikkaPizza->id, 'quantity' => 1], $context);
        $retry = $tool->execute(['item_id' => (string) $this->biryani->id, 'quantity' => 1], $context);

        $this->assertTrue($first['success']);
        $this->assertTrue($second['success']);
        $this->assertTrue($retry['idempotent_replay'] ?? false);
        $this->assertSame('applied', $first['action_receipt']['result'] ?? null);
        $this->assertSame('applied', $second['action_receipt']['result'] ?? null);
        $this->assertSame('replayed', $retry['action_receipt']['result'] ?? null);
        $cart = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->with('items')->firstOrFail();
        $this->assertCount(2, $cart->items);
        $this->assertSame(2, $cart->items->sum('quantity'));
        $this->assertArrayHasKey('committed_cart_actions', $this->conversation->fresh()->metadata ?? []);
    }

    public function test_exact_pending_choice_wins_over_shared_item_tokens(): void
    {
        $this->conversation->update(['metadata' => [
            'pending_clarification' => [
                'type' => 'item_selection',
                'candidate_item_ids' => [(string) $this->bbqTikka->id, (string) $this->tikkaPizza->id],
                'quantity' => 2,
                'created_at' => now()->toIso8601String(),
            ],
        ]]);

        $resolved = app(CustomerChoiceGrounder::class)->resolveGroundedMenuItem(
            (string) $this->business->id,
            null,
            'chicken tikka pizza',
            $this->conversation->fresh()
        );

        $this->assertSame('resolved', $resolved['status']);
        $this->assertSame((string) $this->tikkaPizza->id, (string) $resolved['item']->id);
        $this->assertSame(2, $resolved['quantity']);
    }

    public function test_trusted_pending_plan_line_does_not_reparse_sibling_clarification_text(): void
    {
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => 'cheesy loaded fries aur pizza medium',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $result = app(AddToCartTool::class)->execute([
            'item_id' => (string) $this->biryani->id,
            'quantity' => 3,
        ], [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $message->content,
            'incoming_message_id' => (string) $message->id,
            'trusted_programmatic_context' => true,
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('applied', $result['action_receipt']['result']);
        $this->assertSame(3, Cart::where('conversation_id', $this->conversation->id)->firstOrFail()->items()->sum('quantity'));
    }

    public function test_abandoned_cart_invalidates_stale_checkout_confirmation(): void
    {
        $cart = app(RestaurantCartService::class)->getOrCreateCart($this->business->id, $this->conversation->id);
        $cart->update(['status' => 'abandoned']);
        $this->conversation->update(['metadata' => [
            'pending_order_confirmation' => [
                'state' => OrderConfirmationGuard::STATE_AWAITING,
                'cart_id' => (string) $cart->id,
            ],
        ]]);

        $this->assertNull(app(OrderConfirmationGuard::class)->getPending($this->conversation));
        $this->assertSame('stale', $this->conversation->fresh()->metadata['pending_order_confirmation']['state']);
    }

    public function test_serialized_retry_under_row_lock_preserves_idempotency_with_zero_duplicate_writes(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => 'customer',
            'direction' => 'inbound',
            'content' => '2 biryni krdo or 2 tikka pizza or 1 zinger filet krdo',
            'status' => 'received',
            'message_type' => 'text',
        ]);

        $tool = $this->app->make(AddToCartTool::class);

        // Simulate two sequential execution contexts with the same incoming_message_id
        $context1 = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $incomingMessage->content,
            'incoming_message_id' => (string) $incomingMessage->id,
        ];

        $context2 = [
            'business_id' => (string) $this->business->id,
            'conversation_id' => (string) $this->conversation->id,
            'incoming_text' => $incomingMessage->content,
            'incoming_message_id' => (string) $incomingMessage->id,
        ];

        $batchArgs = [
            'item_id' => (string) $this->biryani->id,
            'quantity' => 2,
            'batch_items' => [
                ['item_id' => (string) $this->biryani->id, 'quantity' => 2],
                ['item_id' => (string) $this->tikkaPizza->id, 'quantity' => 2],
                ['item_id' => (string) $this->zingerFillet->id, 'quantity' => 1],
            ],
        ];

        // Worker 1 acquires row lock, executes batch, commits incoming_message_id
        $res1 = $tool->execute($batchArgs, $context1);
        $this->assertTrue($res1['success']);
        $this->assertFalse(! empty($res1['idempotent_replay']));
        $this->assertEquals(3950.00, (float) $res1['subtotal']);

        // Worker 2 (retry) reaches execution, row lock enforces serialized recheck inside transaction
        $res2 = $tool->execute($batchArgs, $context2);
        $this->assertTrue($res2['success']);
        $this->assertTrue(! empty($res2['idempotent_replay']));

        // Verify that exactly 3 items and 5 total quantity exist in DB (no duplicates)
        $cart = Cart::where('conversation_id', $this->conversation->id)->where('status', 'active')->with('items')->first();
        $this->assertNotNull($cart);
        $this->assertCount(3, $cart->items);
        $this->assertEquals(5, $cart->items->sum('quantity'));
        $this->assertEquals(3950.00, (float) $cart->subtotal);
    }
}
