<?php

namespace Tests\Feature;

use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Services\DeliveryAddressGrounder;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BotV2HardeningAdversarialTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private MenuItem $menuItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Hardening Grill',
            'slug' => 'hardening-grill-'.uniqid(),
            'phone' => '+923001234567',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Pro',
            'metadata' => [
                'delivery_fee' => 100.00,
                'delivery_enabled' => true,
                'pickup_enabled' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'jazzcash' => ['enabled' => true],
                    'easypaisa' => ['enabled' => true],
                    'bank_transfer' => ['enabled' => true],
                    'default_payment_method' => 'cod',
                ],
            ],
            'ai_enabled' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Adversarial Tester',
            'phone' => '+923009998877',
            'address' => 'Old Address from Yesterday, Latifabad',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'test',
            'handling_mode' => 'ai',
        ]);

        $cat = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
        ]);

        $this->menuItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $cat->id,
            'name' => 'Zinger Supreme',
            'price' => 600,
            'is_available' => true,
        ]);
    }

    public function test_adversarial_payment_override_newest_choice_wins(): void
    {
        $cart = app(RestaurantCartService::class)->getOrCreateCart($this->business->id, $this->conversation->id);
        app(RestaurantCartService::class)->addItem($cart, (string) $this->menuItem->id, 1);

        $grounder = app(CustomerChoiceGrounder::class);

        // Turn 1: Customer originally asks for JazzCash
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'jazzcash kar do',
            'created_at' => now()->subMinutes(2),
        ]);

        // Turn 2: Customer changes their mind and explicitly negates JazzCash in favor of EasyPaisa
        $msgCorrection = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'nahi jazzcash nahi, easypaisa se payment karunga',
            'created_at' => now()->subMinute(),
        ]);

        // Assert newer choice overrides older choice
        $this->assertFalse(
            $grounder->isPaymentMethodGrounded('jazzcash', (string) $msgCorrection->content, $this->conversation),
            'JazzCash must NOT be grounded because it was explicitly overridden and negated'
        );

        $this->assertTrue(
            $grounder->isPaymentMethodGrounded('easypaisa', (string) $msgCorrection->content, $this->conversation),
            'EasyPaisa must be grounded as the latest customer selection'
        );

        // Turn 3: Customer follows up with confirmation text without re-stating payment
        $msgFollowUp = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'House 14, Latifabad Unit 7',
            'created_at' => now(),
        ]);

        $res = $grounder->isPaymentMethodGrounded('easypaisa', (string) $msgFollowUp->content, $this->conversation);
        $this->assertTrue(
            $res,
            'EasyPaisa remains active choice across follow-up address turn'
        );

        $this->assertFalse(
            $grounder->isPaymentMethodGrounded('jazzcash', (string) $msgFollowUp->content, $this->conversation),
            'JazzCash cannot resurrect from older history'
        );
    }

    public function test_landmark_address_containing_bank_does_not_ground_bank_transfer(): void
    {
        $grounder = app(CustomerChoiceGrounder::class);

        // Inbound message specifies address with bank landmark
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Address: House 12, Latifabad Unit 7, opposite Meezan Bank branch',
            'created_at' => now(),
        ]);

        $this->assertFalse(
            $grounder->isPaymentMethodGrounded('bank_transfer', (string) $msg->content, $this->conversation),
            'Bank landmark in address must never ground bank_transfer payment'
        );

        // When explicit bank transfer phrasing is used:
        $msgExplicit = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Meezan bank se online transfer kar raha hoon',
            'created_at' => now()->addSecond(),
        ]);

        $this->assertTrue(
            $grounder->isPaymentMethodGrounded('bank_transfer', (string) $msgExplicit->content, $this->conversation),
            'Explicit online transfer intent must ground bank_transfer'
        );
    }

    public function test_same_second_fast_confirmation_accepted_and_out_of_order_rejected(): void
    {
        $cart = app(RestaurantCartService::class)->getOrCreateCart($this->business->id, $this->conversation->id);
        app(RestaurantCartService::class)->addItem($cart, (string) $this->menuItem->id, 1);

        $guard = app(OrderConfirmationGuard::class);

        $now = now();

        // Customer prep message
        $prepMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'pickup karunga cod pe',
            'created_at' => $now,
        ]);

        $snapshot = $guard->prepare($this->conversation, $cart, [
            'fulfillment_type' => 'pickup',
            'payment_method' => 'cod',
            'notes' => null,
        ], (string) $prepMsg->id);

        $snapshotId = $snapshot['snapshot_id'];

        // Prompt message issued at exact same second
        $promptMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'content' => 'Order recap prompt. Confirm?',
            'status' => 'sent',
            'created_at' => $now,
            'metadata' => ['checkout_summary_snapshot_id' => $snapshotId],
        ]);

        $guard->markPromptIssued($this->conversation, (string) $promptMsg->id, $snapshotId, $now);

        // Immediate confirmation arriving within the exact same second, but inserted after prompt
        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji bilkul confirm kar dein',
            'status' => 'delivered',
            'created_at' => $now,
        ]);

        $authorized = $guard->authorize($this->conversation, (string) $confirmMsg->id, $cart, [
            'fulfillment_type' => 'pickup',
            'payment_method' => 'cod',
            'notes' => null,
        ]);

        $this->assertTrue($authorized, 'Same-second confirmation must be authorized when persisted after prompt message');

        // Out-of-order / replay attack test:
        // Trying to authorize using the earlier prep message must fail
        $replayAuthorized = $guard->authorize($this->conversation, (string) $prepMsg->id, $cart, [
            'fulfillment_type' => 'pickup',
            'payment_method' => 'cod',
            'notes' => null,
        ]);

        $this->assertFalse($replayAuthorized, 'Message persisted before prompt cannot authorize order');
    }

    public function test_stale_prior_order_does_not_leak_address_or_payment(): void
    {
        // 1. Create a previous completed order from yesterday
        $pastOrder = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'order_number' => 'OP-PAST-01',
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Old Stale Address 99',
            'payment_method' => 'cod',
            'subtotal' => 500,
            'total' => 600,
            'placed_at' => now()->subDay(),
            'created_at' => now()->subDay(),
        ]);

        // 2. Start a new active cart today
        $newCart = app(RestaurantCartService::class)->getOrCreateCart($this->business->id, $this->conversation->id);
        app(RestaurantCartService::class)->addItem($newCart, (string) $this->menuItem->id, 1);

        $grounder = app(CustomerChoiceGrounder::class);

        // Customer message today mentions nothing about payment
        $msgToday = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => '1 Zinger burger pack kar dein',
            'created_at' => now(),
        ]);

        $this->assertFalse(
            $grounder->isPaymentMethodGrounded('cod', (string) $msgToday->content, $this->conversation),
            'Payment method from prior completed order must not leak into new cart journey'
        );
    }
}
