<?php

namespace Tests\Feature;

use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\ConversationStateSnapshotService;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Tools\ResetSessionTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationSessionExpiryAndResetTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Customer $customer;

    private Conversation $conversation;

    private ConversationSessionManager $sessionManager;

    private RestaurantCartService $cartService;

    private CustomerChoiceGrounder $grounder;

    private ConversationStateSnapshotService $snapshotService;

    private NativeChatbotEngine $engine;

    private MenuItem $burger;

    private MenuItem $pizza;

    private MenuItemVariant $pizzaMedium;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionManager = app(ConversationSessionManager::class);
        $this->cartService = app(RestaurantCartService::class);
        $this->grounder = app(CustomerChoiceGrounder::class);
        $this->snapshotService = app(ConversationStateSnapshotService::class);
        $this->engine = app(NativeChatbotEngine::class);

        $this->business = Business::create([
            'name' => 'Khyber Shinwari BBQ',
            'slug' => 'khyber-shinwari-bbq',
            'type' => 'restaurant',
            'phone' => '+923001239988',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'is_active' => true,
            'metadata' => [
                'ai_reply_style' => 'friendly',
                'ai_response_length' => 'balanced',
                'ai_languages' => ['english' => true, 'romanUrdu' => true],
            ],
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Fahad Customer',
            'phone' => '+923009991122',
            'delivery_address' => 'House 12, Street 4, Latifabad',
            'delivery_area' => 'Latifabad',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'metadata' => [],
        ]);

        $cat = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Fast Food',
        ]);

        $this->burger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $cat->id,
            'name' => 'Zinger Burger',
            'base_price' => 500.00,
            'is_available' => true,
        ]);

        $this->pizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $cat->id,
            'name' => 'Fajita Pizza',
            'base_price' => 1000.00,
            'is_available' => true,
        ]);

        $this->pizzaMedium = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->pizza->id,
            'name' => 'Medium',
            'price_override' => 1200.00,
        ]);
    }

    /**
     * S1 — Within timeout:
     * Last customer message 23h ago. New message arrives.
     * Expected: existing valid current-session clarification/cart may continue.
     */
    public function test_s1_within_timeout_session_and_cart_continue(): void
    {
        $past = Carbon::parse('2026-09-20 13:00:00');
        $now = Carbon::parse('2026-09-21 12:00:00'); // 23 hours later

        Carbon::setTestNow($past);
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Zinger burger chahiye',
        ]);
        $this->sessionManager->ensureActiveSession($this->conversation, $msg1);

        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, $this->burger->id, 1);

        // Advance time to 23h later
        Carbon::setTestNow($now);
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Aur ek coke add krdo',
        ]);

        $rolledOver = $this->sessionManager->ensureActiveSession($this->conversation, $msg2);

        $this->assertFalse($rolledOver, 'Session should NOT roll over within 23 hours');
        $this->assertEquals('active', $cart->fresh()->status);
        $this->assertEquals(1, $cart->fresh()->items()->count());

        Carbon::setTestNow();
    }

    /**
     * S2 — Timeout exceeded:
     * Last customer message 25 hours ago. Old cart had 2 burgers.
     * New message: "1 pizza".
     * Expected: Old cart abandoned, not continued; new active cart only contains new item.
     */
    public function test_s2_timeout_exceeded_abandons_old_cart_and_starts_new_cart(): void
    {
        $past = Carbon::parse('2026-09-20 11:00:00');
        $now = Carbon::parse('2026-09-21 12:00:00'); // 25 hours later

        Carbon::setTestNow($past);
        $oldMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 zinger burger krdo',
        ]);
        $this->sessionManager->ensureActiveSession($this->conversation, $oldMsg);

        $oldCart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($oldCart, $this->burger->id, 2);

        $this->assertEquals('active', $oldCart->status);
        $this->assertEquals(2, $oldCart->items()->first()->quantity);

        // Advance time to 25 hours later
        Carbon::setTestNow($now);
        $newMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 fajita pizza krdo',
        ]);

        $rolledOver = $this->sessionManager->ensureActiveSession($this->conversation, $newMsg);

        $this->assertTrue($rolledOver, 'Session MUST roll over after 25 hours of customer inactivity');
        $this->assertEquals('abandoned', $oldCart->fresh()->status, 'Stale cart must be marked abandoned');

        // Fresh cart created now should only contain the new item
        $newCart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->assertNotEquals($oldCart->id, $newCart->id, 'A brand new cart must be created');
        $this->assertEquals(0, $newCart->items()->count(), 'New cart starts empty before item addition');

        $this->cartService->addItem($newCart, $this->pizza->id, 1);
        $this->assertEquals(1, $newCart->fresh()->items()->count());
        $this->assertEquals($this->pizza->id, $newCart->fresh()->items()->first()->menu_item_id);

        Carbon::setTestNow();
    }

    /**
     * S3 — Old conversation history:
     * Yesterday conversation has: "2 jumbo pizza".
     * 25h later new session: "Assalam o Alaikum".
     * Expected: history query excludes yesterday's messages.
     */
    public function test_s3_old_conversation_history_excluded_from_current_session(): void
    {
        $past = Carbon::parse('2026-09-20 11:00:00');
        $now = Carbon::parse('2026-09-21 12:00:00'); // 25 hours later

        Carbon::setTestNow($past);
        $oldCustomerMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '2 jumbo pizza krdo',
        ]);
        $this->sessionManager->ensureActiveSession($this->conversation, $oldCustomerMsg);

        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'assistant',
            'content' => 'Ji bilkul note kar liya! Anything else?',
        ]);

        // Advance time to 25 hours later
        Carbon::setTestNow($now);
        $newMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Assalam o Alaikum',
        ]);

        $this->sessionManager->ensureActiveSession($this->conversation, $newMsg);

        $sessionStart = $this->sessionManager->getSessionStartedAt($this->conversation);
        $this->assertNotNull($sessionStart);

        $historyMessages = $this->conversation->messages()
            ->where('id', '!=', $newMsg->id)
            ->where('created_at', '>=', $sessionStart)
            ->get();

        $this->assertCount(0, $historyMessages, "Yesterday's messages must NOT be in the current session history");

        Carbon::setTestNow();
    }

    /**
     * S4 — Placed order survives expiry:
     * Old placed order exists. 25h later new session.
     * Expected: old order row and status in DB remain unchanged.
     */
    public function test_s4_placed_order_survives_session_expiry_untouched(): void
    {
        $past = Carbon::parse('2026-09-20 11:00:00');
        $now = Carbon::parse('2026-09-21 12:00:00');

        Carbon::setTestNow($past);
        $placedOrder = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'OP-0042',
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'cod',
            'subtotal' => 1500.00,
            'total' => 1600.00,
            'placed_at' => $past,
        ]);

        Carbon::setTestNow($now);
        $newMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
        ]);

        $this->sessionManager->ensureActiveSession($this->conversation, $newMsg);

        $freshOrder = RestaurantOrder::find($placedOrder->id);
        $this->assertNotNull($freshOrder);
        $this->assertEquals('confirmed', $freshOrder->status);
        $this->assertEquals('paid', $freshOrder->payment_status);
        $this->assertEquals(1600.00, (float) $freshOrder->total);

        Carbon::setTestNow();
    }

    /**
     * S5 — Pending clarification expires at session boundary:
     * Old pending clarification exists. 25h later inbound customer message.
     * Expected: pending clarification is cleared from conversation metadata.
     */
    public function test_s5_pending_clarification_expires_at_session_boundary(): void
    {
        $past = Carbon::parse('2026-09-20 11:00:00');
        $now = Carbon::parse('2026-09-21 12:00:00');

        Carbon::setTestNow($past);
        $oldMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Fajita pizza krdo',
        ]);
        $this->sessionManager->ensureActiveSession($this->conversation, $oldMsg);

        $this->conversation->update([
            'metadata' => array_merge($this->conversation->metadata ?? [], [
                'pending_clarification' => [
                    'type' => 'variant_selection',
                    'menu_item_id' => $this->pizza->id,
                    'quantity' => 1,
                    'created_at' => $past->toIso8601String(),
                ],
            ]),
        ]);

        Carbon::setTestNow($now);
        $newMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 zinger burger',
        ]);

        $this->sessionManager->ensureActiveSession($this->conversation, $newMsg);

        $this->assertNull(
            $this->conversation->fresh()->metadata['pending_clarification'] ?? null,
            'Pending clarification must be cleared on session rollover'
        );

        Carbon::setTestNow();
    }

    /**
     * S6 — /reset:
     * Active cart exists. Customer sends /reset.
     * Expected: cart abandoned, pending cleared, fresh session timestamp, deterministic acknowledgement.
     */
    public function test_s6_reset_command_abandons_cart_clears_pending_and_acknowledges(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, $this->burger->id, 2);

        $this->conversation->update([
            'metadata' => [
                'pending_clarification' => ['type' => 'variant_selection'],
                'pending_order_plan' => ['intents' => [['state' => 'pending']]],
                'pending_order_confirmation' => ['state' => 'awaiting_final_confirmation'],
                'delivery_address_state' => ['address' => 'Old address'],
                'payment_method' => 'cod',
                'greeted_at' => now()->subHours(2)->toIso8601String(),
            ],
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '/reset',
        ]);

        $result = $this->engine->respond($this->conversation, $msg);

        $this->assertEquals(ConversationSessionManager::RESET_ACKNOWLEDGEMENT, $result['reply']);
        $this->assertEquals('reset_session', $result['intent']);
        $this->assertEquals('abandoned', $cart->fresh()->status);
        $this->assertNull($this->conversation->fresh()->metadata['pending_clarification'] ?? null);
        $this->assertNull($this->conversation->fresh()->metadata['pending_order_plan'] ?? null);
        $this->assertNull($this->conversation->fresh()->metadata['pending_order_confirmation'] ?? null);
        $this->assertNull($this->conversation->fresh()->metadata['delivery_address_state'] ?? null);
        $this->assertNull($this->conversation->fresh()->metadata['payment_method'] ?? null);
        $this->assertNull($this->conversation->fresh()->metadata['greeted_at'] ?? null);
        $this->assertNotNull($this->conversation->fresh()->metadata['ai_session_started_at'] ?? null);
    }

    /**
     * S7 — /clear:
     * Same expectations as /reset.
     */
    public function test_s7_clear_slash_command_functions_identically(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, $this->burger->id, 1);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '/clear',
        ]);

        $result = $this->engine->respond($this->conversation, $msg);

        $this->assertEquals(ConversationSessionManager::RESET_ACKNOWLEDGEMENT, $result['reply']);
        $this->assertEquals('abandoned', $cart->fresh()->status);
    }

    /**
     * S8 — Natural-language clear goes through the bot-selected reset tool.
     */
    public function test_s8_plain_clear_reset_requires_bot_tool(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, $this->burger->id, 1);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'clear',
        ]);

        $this->assertFalse(ConversationSessionManager::isResetCommand($msg->content));
        $result = app(ResetSessionTool::class)->execute(['reset_evidence' => 'clear'], [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_message_id' => $msg->id,
            'incoming_text' => $msg->content,
        ]);

        $this->assertTrue($result['success']);
        $this->assertEquals('abandoned', $cart->fresh()->status);
    }

    public function test_reset_tool_rejects_fabricated_evidence_and_diagnostic_mutation(): void
    {
        $cart = $this->cartService->getOrCreateCart($this->business->id, $this->conversation->id);
        $this->cartService->addItem($cart, $this->burger->id, 1);
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Aaj ka menu batao',
        ]);
        $context = [
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'incoming_message_id' => $msg->id,
            'incoming_text' => $msg->content,
        ];
        $tool = app(ResetSessionTool::class);
        $this->assertSame('CUSTOMER_RESET_EVIDENCE_REQUIRED', $tool->execute(['reset_evidence' => 'start over'], $context)['error']);
        $this->assertSame('MUTATION_DISABLED_IN_DIAGNOSTIC_MODE', $tool->execute(['reset_evidence' => $msg->content], $context + ['diagnostic_read_only' => true])['error']);
        $this->assertSame('active', $cart->fresh()->status);
    }

    /**
     * S9 — Substring safety:
     * "clear soup add krdo" must NOT trigger reset.
     * "new order ka price kya hai?" must NOT trigger reset.
     * "reset password kaise hota hai?" must NOT trigger reset.
     */
    public function test_s9_substring_safety_does_not_trigger_reset(): void
    {
        $phrases = [
            'clear soup add krdo',
            'new order ka price kya hai?',
            'reset password kaise hota hai?',
            'start over sauce nahi',
            'clear the table please',
        ];

        foreach ($phrases as $phrase) {
            $this->assertFalse(
                ConversationSessionManager::isResetCommand($phrase),
                "Phrase '{$phrase}' must NOT trigger a reset command"
            );
        }
    }

    /**
     * S10 — Reset does not cancel placed order:
     * Placed order is pending_confirmation. Customer sends /reset.
     * Expected: Order remains pending_confirmation; only cart/chat context resets.
     */
    public function test_s10_reset_does_not_cancel_placed_order(): void
    {
        $placedOrder = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'OP-0099',
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'cod',
            'subtotal' => 800.00,
            'total' => 900.00,
            'placed_at' => now(),
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '/reset',
        ]);

        $this->engine->respond($this->conversation, $msg);

        $this->assertEquals('pending', $placedOrder->fresh()->status, 'Placed order status must not change');
        $this->assertEquals('pending', $placedOrder->fresh()->payment_status);
    }

    /**
     * S11 — Human takeover:
     * handling_mode = human. Customer sends /reset.
     * Expected: handling_mode stays human.
     */
    public function test_s11_reset_does_not_change_human_takeover_mode(): void
    {
        $this->conversation->update(['handling_mode' => 'human']);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '/reset',
        ]);

        $this->sessionManager->handleResetCommand($this->conversation, $msg);

        $this->assertEquals('human', $this->conversation->fresh()->handling_mode);
    }

    /**
     * S12 — Saved customer data:
     * Customer has saved name and delivery address. Customer sends /reset.
     * Expected: Customer profile survives untouched.
     */
    public function test_s12_saved_customer_data_survives_reset(): void
    {
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '/reset',
        ]);

        $this->engine->respond($this->conversation, $msg);

        $freshCustomer = Customer::find($this->customer->id);
        $this->assertEquals('Fahad Customer', $freshCustomer->name);
        $this->assertEquals('+923009991122', $freshCustomer->phone);
        $this->assertEquals('House 12, Street 4, Latifabad', $freshCustomer->delivery_address);
        $this->assertEquals('Latifabad', $freshCustomer->delivery_area);
    }

    /**
     * S13 — Duplicate reset:
     * Two identical reset commands executed in succession.
     * Expected: Completely idempotent, no errors, identical output.
     */
    public function test_s13_duplicate_reset_is_idempotent(): void
    {
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '/reset',
        ]);

        $res1 = $this->engine->respond($this->conversation, $msg1);

        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '/reset',
        ]);

        $res2 = $this->engine->respond($this->conversation, $msg2);

        $this->assertEquals($res1['reply'], $res2['reply']);
        $this->assertEquals('reset_session', $res2['intent']);
    }

    /**
     * S14 — Greeting state:
     * Previous session already greeted. After 25h new inbound message arrives.
     * Expected: New session allows bot to greet naturally again (isAlreadyGreeted returns false).
     */
    public function test_s14_greeting_state_resets_on_new_session(): void
    {
        $past = Carbon::parse('2026-09-20 11:00:00');
        $now = Carbon::parse('2026-09-21 12:00:00');

        Carbon::setTestNow($past);
        $oldMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
        ]);
        $this->sessionManager->ensureActiveSession($this->conversation, $oldMsg);
        $this->grounder->recordGreeting($this->conversation);

        $this->assertTrue($this->grounder->isAlreadyGreeted($this->conversation->fresh()));

        // Advance time to 25 hours later
        Carbon::setTestNow($now);
        $newMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Assalam o Alaikum',
        ]);

        $this->sessionManager->ensureActiveSession($this->conversation, $newMsg);

        $this->assertFalse(
            $this->grounder->isAlreadyGreeted($this->conversation->fresh()),
            'Bot must NOT be considered already greeted in a new session'
        );

        Carbon::setTestNow();
    }

    /**
     * S15 — Old latest placed order:
     * Yesterday OP-0050. Today "1 zinger krdo".
     * Expected: OP-0050 not injected as current/active latest_placed_order in fresh-session snapshot.
     */
    public function test_s15_old_placed_order_not_injected_as_current_in_fresh_session(): void
    {
        $past = Carbon::parse('2026-09-20 11:00:00');
        $now = Carbon::parse('2026-09-21 12:00:00');

        Carbon::setTestNow($past);
        $oldMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Kal wala order confirm ho gaya tha',
        ]);
        $this->sessionManager->ensureActiveSession($this->conversation, $oldMsg);

        // Yesterday order OP-0050 placed at past time
        RestaurantOrder::create([
            'business_id' => $this->business->id,
            'order_number' => 'OP-0050',
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'jazzcash',
            'subtotal' => 2000.00,
            'total' => 2100.00,
            'placed_at' => $past,
        ]);

        // Today customer sends a new message after 25h
        Carbon::setTestNow($now);
        $newMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 zinger krdo',
        ]);

        $this->sessionManager->ensureActiveSession($this->conversation, $newMsg);

        // Build snapshot
        $snapshot = $this->snapshotService->buildSnapshot($this->business, $this->conversation->fresh());

        $this->assertNull(
            $snapshot['latest_placed_order'],
            "Yesterday's order OP-0050 must NOT be injected as active latest_placed_order in the fresh session snapshot"
        );

        Carbon::setTestNow();
    }
}
