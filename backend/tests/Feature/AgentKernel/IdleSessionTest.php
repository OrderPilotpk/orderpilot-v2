<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\IdleSessionGuard;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Jobs\ProcessConversationMessage;
use App\Models\AgentConfirmationRequest;
use App\Models\AgentTransaction;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * After a long silence the assistant starts fresh. A greeting is just a greeting, yesterday's unfinished cart cannot be
 * confirmed with a late "yes", and the older chat is no longer shown to the model. Placed orders, the customer and
 * the database facts are untouched, so "where is my order?" still works.
 */
class IdleSessionTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);
        Config::set('agent.kernel.session_idle_hours', 6);
        Config::set('agent.kernel.draft_idle_hours', 3);
        $this->start = Carbon::parse('2026-11-04 13:00:00', 'Asia/Karachi');
        Carbon::setTestNow($this->start);

        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);

        $this->app->instance(ConsentClassifier::class, new class implements ConsentClassifier
        {
            public function classify(string $summary, ?string $assistantQuestion, string $customerReply, ?AiProviderCallContext $metering): array
            {
                return ['decision' => $customerReply === 'yes' ? self::AFFIRM : self::AMBIGUOUS, 'reason' => 'scripted for test'];
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function advance(int $hours, int $minutes = 0): void
    {
        Carbon::setTestNow(Carbon::now()->addHours($hours)->addMinutes($minutes));
    }

    private function script(array $responses): ScriptedLlm
    {
        $llm = new ScriptedLlm($responses);
        $this->app->instance(AiLlmClient::class, $llm);

        return $llm;
    }

    private function turn(string $text): Message
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $inbound = app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), $text);
        (new ProcessConversationMessage($this->fixture->conversation->id, $inbound->id))->handle($engine);

        return $inbound;
    }

    private function item(string $name): string
    {
        return (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', $name)->value('id');
    }

    /** Builds a ready order and asks for its summary (the draft waits for "yes"). */
    private function leaveACartAwaitingConfirmation(): void
    {
        $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Zinger Burger'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => 'jazzcash']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text('Upar summary hai. Kya main yeh order place kar doon?'),
        ]);
        $this->turn('1 zinger burger, pickup, jazzcash');
        $this->assertNotNull($this->liveDraft(), 'the cart is waiting for a yes');
    }

    private function liveDraft(): ?AgentTransaction
    {
        return AgentTransaction::where('conversation_id', $this->fixture->conversation->id)->where('active_key', AgentTransaction::ACTIVE)->first();
    }

    private function orders(): int
    {
        return RestaurantOrder::where('business_id', $this->fixture->business->id)->count();
    }

    private function shownToTheModel(ScriptedLlm $llm): string
    {
        return json_encode($llm->requests[0]['messages']);
    }

    public function test_a_late_yes_the_next_morning_does_not_confirm_yesterdays_cart(): void
    {
        $this->leaveACartAwaitingConfirmation();

        $this->advance(15); // the next morning

        $llm = $this->script([ScriptedLlm::text('Hello! How can I help you?')]);
        $this->turn('yes');

        $this->assertSame(0, $this->orders(), 'no order was placed from yesterday\'s cart');
        $this->assertNull($this->liveDraft());
        $this->assertSame('abandoned', Cart::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->value('status'));
        $this->assertStringNotContainsString('zinger', mb_strtolower($this->shownToTheModel($llm)), 'yesterday\'s chat is not shown');
        $this->assertNotNull($this->fixture->conversation->fresh()->metadata['ai_session_started_at']);
    }

    public function test_an_unfinished_cart_expires_after_three_hours_but_the_chat_is_still_remembered_before_six(): void
    {
        $this->leaveACartAwaitingConfirmation();

        $this->advance(4); // more than the 3 hour draft limit, less than the 6 hour session limit

        $llm = $this->script([ScriptedLlm::text('Welcome back.')]);
        $this->turn('hello again');

        $this->assertNull($this->liveDraft(), 'the old cart is closed');
        $this->assertSame(0, $this->orders());
        $this->assertStringContainsString('zinger', mb_strtolower($this->shownToTheModel($llm)), 'the recent chat is still in view');
        $this->assertArrayNotHasKey('ai_context_reset_at', $this->fixture->conversation->fresh()->metadata ?? []);
    }

    public function test_a_prompt_yes_still_places_the_order(): void
    {
        $this->leaveACartAwaitingConfirmation();
        $confirmationId = (string) AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->value('id');

        $this->advance(0, 10); // inside the 15 minute life of the summary

        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => $confirmationId]), ScriptedLlm::text('Order placed.')]);
        $this->turn('yes');

        $this->assertSame(1, $this->orders());
    }

    public function test_within_three_hours_the_cart_and_the_chat_are_kept(): void
    {
        $this->leaveACartAwaitingConfirmation();

        $this->advance(2, 30); // the summary itself lapses after 15 minutes, but the cart is still the customer's

        $llm = $this->script([ScriptedLlm::text('Shall I send the summary again?')]);
        $this->turn('hello');

        $this->assertNotNull($this->liveDraft(), 'the cart is not expired inside the draft window');
        $this->assertStringContainsString('zinger', mb_strtolower($this->shownToTheModel($llm)));
    }

    public function test_a_greeting_after_a_long_silence_sees_no_old_conversation(): void
    {
        $this->script([ScriptedLlm::text('Hello!')]);
        $this->turn('I want a zinger burger for my brother');

        $this->advance(7);

        $llm = $this->script([ScriptedLlm::text('Walaikum assalam!')]);
        $this->turn('salam');

        $this->assertStringNotContainsString('brother', $this->shownToTheModel($llm));
        $this->assertCount(1, $llm->requests[0]['messages'], 'only the new message is shown');
    }

    public function test_a_greeting_after_a_short_silence_still_sees_the_chat(): void
    {
        $this->script([ScriptedLlm::text('Hello!')]);
        $this->turn('I want a zinger burger for my brother');

        $this->advance(1);

        $llm = $this->script([ScriptedLlm::text('Anything else?')]);
        $this->turn('salam');

        $this->assertStringContainsString('brother', $this->shownToTheModel($llm));
    }

    public function test_placed_orders_and_the_customer_survive_the_reset(): void
    {
        $this->leaveACartAwaitingConfirmation();
        $confirmationId = (string) AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->value('id');
        $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => $confirmationId]), ScriptedLlm::text('Order placed.')]);
        $this->turn('yes');
        $this->assertSame(1, $this->orders());
        $customerId = $this->fixture->conversation->fresh()->customer_id;

        $this->advance(30);
        $this->script([ScriptedLlm::text('Hello')]);
        $this->turn('salam');

        $this->assertSame(1, $this->orders());
        $this->assertSame($customerId, $this->fixture->conversation->fresh()->customer_id);
        $this->assertNotNull(Customer::find($customerId));
    }

    public function test_a_retried_job_does_not_reset_twice_or_wipe_what_the_first_attempt_added(): void
    {
        $this->script([ScriptedLlm::text('Hello!')]);
        $this->turn('I want a zinger burger for my brother');
        $this->advance(8);

        $conversation = $this->fixture->conversation->fresh();
        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation, 'add a zinger please');
        $guard = app(IdleSessionGuard::class);

        $this->assertSame(IdleSessionGuard::SESSION_RESET, $guard->apply($conversation, $inbound));
        $conversation = $conversation->fresh();
        $this->assertSame(IdleSessionGuard::NONE, $guard->apply($conversation, $inbound), 'the retry of the same message changes nothing');
    }

    public function test_a_draft_created_by_the_message_being_processed_is_not_called_idle_on_a_retry(): void
    {
        $this->leaveACartAwaitingConfirmation();
        $this->advance(5);
        $conversation = $this->fixture->conversation->fresh();
        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation, 'add one more zinger');
        $guard = app(IdleSessionGuard::class);

        $this->assertSame(IdleSessionGuard::DRAFT_EXPIRED, $guard->apply($conversation, $inbound));

        // The first attempt of the retried job builds a fresh draft from this very message.
        $this->script([ScriptedLlm::tool('add_to_order', ['lines' => [['item_id' => $this->item('Zinger Burger'), 'quantity' => 1]]]), ScriptedLlm::text('Added.')]);
        $this->turn('add one more zinger');
        $fresh = $this->liveDraft();
        $this->assertNotNull($fresh);

        $this->assertSame(IdleSessionGuard::NONE, $guard->apply($this->fixture->conversation->fresh(), $inbound));
        $this->assertNotNull($this->liveDraft(), 'the new draft survives');
    }

    public function test_the_windows_can_be_switched_off(): void
    {
        Config::set('agent.kernel.session_idle_hours', 0);
        Config::set('agent.kernel.draft_idle_hours', 0);
        $this->leaveACartAwaitingConfirmation();
        $this->advance(48);

        $llm = $this->script([ScriptedLlm::text('Hello')]);
        $this->turn('hello');

        $this->assertNotNull($this->liveDraft());
        $this->assertStringContainsString('zinger', mb_strtolower($this->shownToTheModel($llm)));
    }

    // ---- "Active orders" means recent orders

    private function openOrder(string $number, string $status, int $hoursOld): RestaurantOrder
    {
        $order = RestaurantOrder::create([
            'business_id' => $this->fixture->business->id, 'customer_id' => $this->fixture->conversation->customer_id, 'conversation_id' => $this->fixture->conversation->id,
            'order_number' => $number, 'status' => $status, 'fulfillment_type' => 'pickup', 'subtotal' => '500.00', 'delivery_fee' => '0.00', 'discount' => '0.00',
            'total' => '500.00', 'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp', 'is_test' => false, 'placed_at' => now()->subHours($hoursOld),
        ]);
        $order->forceFill(['created_at' => now()->subHours($hoursOld)])->saveQuietly();

        return $order;
    }

    public function test_only_recent_open_orders_are_listed_as_active_and_older_ones_are_counted(): void
    {
        $this->openOrder('OP-0100', 'confirmed', 1);
        $this->openOrder('OP-0090', 'confirmed', 72);
        $this->openOrder('OP-0080', 'preparing', 120);

        $llm = $this->script([ScriptedLlm::tool('get_order_status', []), ScriptedLlm::text('Your order is confirmed.')]);
        $this->turn('what is my order');

        $data = $llm->lastToolResults(1)[0]['data'];
        $this->assertSame(['OP-0100'], array_column($data['active_orders'], 'order_number'));
        $this->assertSame(2, $data['older_open_orders']);
        $this->assertStringContainsString('older order', $data['note']);
    }

    public function test_an_older_open_order_is_still_found_by_its_number(): void
    {
        $this->openOrder('OP-0090', 'confirmed', 72);

        $llm = $this->script([ScriptedLlm::tool('get_order_status', ['order_number' => 'op-0090']), ScriptedLlm::text('It is accepted.')]);
        $this->turn('status of OP-0090');

        $this->assertSame('confirmed', $llm->lastToolResults(1)[0]['data']['orders'][0]['status']);
    }

    public function test_when_only_old_orders_are_open_nothing_is_called_active(): void
    {
        $this->openOrder('OP-0090', 'confirmed', 72);

        $llm = $this->script([ScriptedLlm::tool('get_order_status', []), ScriptedLlm::text('No active order right now.')]);
        $this->turn('where is my order');

        $data = $llm->lastToolResults(1)[0]['data'];
        $this->assertSame([], $data['active_orders']);
        $this->assertSame(1, $data['older_open_orders']);
        $this->assertSame('OP-0090', $data['most_recent_order']['order_number']);
    }

    public function test_the_window_for_active_orders_can_be_switched_off(): void
    {
        Config::set('agent.kernel.active_orders_hours', 0);
        $this->openOrder('OP-0090', 'confirmed', 72);

        $llm = $this->script([ScriptedLlm::tool('get_order_status', []), ScriptedLlm::text('Accepted.')]);
        $this->turn('where is my order');

        $this->assertSame(['OP-0090'], array_column($llm->lastToolResults(1)[0]['data']['active_orders'], 'order_number'));
    }

    public function test_a_finished_order_is_not_to_be_volunteered_in_the_prompt(): void
    {
        $llm = $this->script([ScriptedLlm::text('Walaikum assalam!')]);
        $this->turn('salam');

        $this->assertStringContainsString('A finished order', $llm->requests[0]['system']);
    }
}
