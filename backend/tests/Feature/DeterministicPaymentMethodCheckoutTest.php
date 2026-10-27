<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\BusinessPaymentMethodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeterministicPaymentMethodCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Conversation $conversation;

    private Cart $cart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Payment Flow Restaurant',
            'slug' => 'payment-flow-restaurant',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'metadata' => [
                'accept_orders_when_closed' => true,
                'delivery_fee' => 120,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'jazzcash' => [
                        'enabled' => true,
                        'account_title' => 'Restaurant Owner',
                        'account_number' => '03001234567',
                    ],
                    'easypaisa' => [
                        'enabled' => true,
                        'account_title' => 'Restaurant Owner',
                        'account_number' => '03007654321',
                    ],
                    'bank_transfer' => [
                        'enabled' => true,
                        'bank_name' => 'Meezan Bank',
                        'account_title' => 'Restaurant Owner',
                        'account_number' => '1234567890',
                    ],
                    'receipt_required' => true,
                ],
            ],
        ]);

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Payment Customer',
            'phone' => '+923009876543',
            'delivery_address' => 'House 12, Latifabad Unit 7',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'test',
            'handling_mode' => 'ai',
            'metadata' => ['delivery_address' => $customer->delivery_address],
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);

        $this->cart = Cart::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'subtotal' => 650,
            'delivery_fee' => 120,
            'total' => 770,
        ]);
        CartItem::create([
            'cart_id' => $this->cart->id,
            'menu_item_id' => $item->id,
            'item_name_snapshot' => $item->name,
            'unit_price' => 650,
            'quantity' => 1,
            'line_total' => 650,
        ]);

        $msg0 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'House 12, Latifabad Unit 7',
            'status' => 'received',
        ]);

        $this->conversation->update([
            'metadata' => array_merge($this->conversation->metadata ?? [], [
                'delivery_address_state' => [
                    'business_id' => (string) $this->business->id,
                    'conversation_id' => (string) $this->conversation->id,
                    'cart_id' => (string) $this->cart->id,
                    'address' => $customer->delivery_address,
                    'source' => 'current_customer_text',
                    'source_message_id' => (string) $msg0->id,
                ],
            ]),
        ]);
    }

    public function test_cash_selection_creates_cod_order_without_calling_gemini(): void
    {
        $this->awaitPaymentSelection();

        $this->process('cash', $this->failingEngine());
        $this->process('ji order confirm kar do', $this->failingEngine());

        $order = RestaurantOrder::sole();
        $this->assertSame('cod', $order->payment_method);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('new', $order->status);
        $this->assertSame(770.0, (float) $order->total);
        $this->assertNull($this->conversation->fresh()->metadata['pending_clarification'] ?? null);
    }

    public function test_bank_transfer_selection_preserves_manual_verification(): void
    {
        $this->awaitPaymentSelection();

        $this->process('bank transfer', $this->failingEngine());
        $this->process('ji order confirm kar do', $this->failingEngine());

        $order = RestaurantOrder::sole();
        $this->assertSame('bank_transfer', $order->payment_method);
        $this->assertSame('awaiting_receipt', $order->payment_status);
        $this->assertNull($order->payment_verified_at);
        $this->assertNull($order->payment_verified_by);
    }

    public function test_jazzcash_alias_selection_preserves_manual_verification(): void
    {
        $this->awaitPaymentSelection();

        $this->process('jc', $this->failingEngine());
        $this->process('ji order confirm kar do', $this->failingEngine());

        $order = RestaurantOrder::sole();
        $this->assertSame('jazzcash', $order->payment_method);
        $this->assertSame('awaiting_receipt', $order->payment_status);
    }

    public function test_a_stale_receipt_setting_turned_off_cannot_skip_the_receipt_in_the_legacy_bot(): void
    {
        $metadata = $this->business->metadata;
        $metadata['payment_settings']['receipt_required'] = false;
        $this->business->update(['metadata' => $metadata]);
        $this->awaitPaymentSelection();

        $this->process('easypaisa', $this->failingEngine());
        $this->process('ji order confirm kar do', $this->failingEngine());

        $order = RestaurantOrder::sole();
        $this->assertSame('easypaisa', $order->payment_method);
        $this->assertSame('awaiting_receipt', $order->payment_status);
        $this->assertNull($order->payment_verified_at);
    }

    public function test_disabled_or_unsupported_payment_keeps_checkout_state_and_cart_intact(): void
    {
        $metadata = $this->business->metadata;
        $metadata['payment_settings']['jazzcash']['enabled'] = false;
        $this->business->update(['metadata' => $metadata]);
        $this->awaitPaymentSelection();

        $this->process('jazzcash', $this->failingEngine());
        $this->process('something else', $this->failingEngine());

        $this->assertSame(0, RestaurantOrder::count());
        $this->assertSame('active', $this->cart->fresh()->status);
        $this->assertSame(1, $this->cart->fresh()->items()->count());
        $this->assertSame('payment_selection', $this->conversation->fresh()->metadata['pending_clarification']['type']);
        $reply = Message::where('direction', 'outbound')->latest()->firstOrFail();
        $this->assertSame('payment_method_selection_required', $reply->metadata['intent']);
    }

    public function test_payment_phrase_outside_pending_selection_does_not_create_order(): void
    {
        $engineCalled = false;
        $engine = new class($engineCalled) implements ChatbotEngine
        {
            public function __construct(private bool &$engineCalled) {}

            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                $this->engineCalled = true;

                return ['success' => true, 'reply' => 'How can I help?'];
            }
        };

        $this->process('cash', $engine);

        $this->assertTrue($engineCalled);
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertSame('active', $this->cart->fresh()->status);
    }

    public function test_create_order_tool_records_pending_payment_selection_when_customer_choice_is_missing(): void
    {
        $grounder = app(CustomerChoiceGrounder::class);
        $methods = app(BusinessPaymentMethodService::class)->getEnabledMethods($this->business);

        $grounder->storePendingPaymentSelection($this->conversation, $methods);

        $pending = $this->conversation->fresh()->metadata['pending_clarification'];
        $this->assertSame('payment_selection', $pending['type']);
        $this->assertSame(['cod', 'jazzcash', 'easypaisa', 'bank_transfer'], $pending['available_payment_methods']);
    }

    private function awaitPaymentSelection(): void
    {
        app(CustomerChoiceGrounder::class)->storePendingPaymentSelection(
            $this->conversation,
            app(BusinessPaymentMethodService::class)->getEnabledMethods($this->business)
        );
    }

    private function process(string $content, ChatbotEngine $engine): void
    {
        sleep(1); // 1-second pause to ensure distinct 1-second DB timestamp resolution between turns

        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => $content,
            'message_type' => 'text',
            'status' => 'received',
        ]);

        (new ProcessConversationMessage($this->conversation->id, $message->id))->handle($engine);
    }

    private function failingEngine(): ChatbotEngine
    {
        return new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                throw new \RuntimeException('Gemini must not run after deterministic payment selection.');
            }
        };
    }
}
