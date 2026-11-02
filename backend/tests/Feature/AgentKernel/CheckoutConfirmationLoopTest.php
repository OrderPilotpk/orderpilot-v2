<?php

namespace Tests\Feature\AgentKernel;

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
use App\Models\BusinessHour;
use App\Models\Cart;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * The WhatsApp confirmation loop: clear Roman Urdu consent places exactly one order, a
 * contextual "g" is judged against the checkout question, and a closed restaurant is
 * explained once instead of inviting confirmations that can never succeed.
 */
class CheckoutConfirmationLoopTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    /** Decisions by customer reply; anything else is ambiguous. Records what it was shown. */
    private ConsentClassifier $consent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);

        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);

        $this->consent = new class implements ConsentClassifier
        {
            /** @var array<string, string> */
            public array $decisions = [];

            /** @var array<int, array{question: ?string, reply: string}> */
            public array $calls = [];

            public function classify(string $summary, ?string $assistantQuestion, string $customerReply, ?AiProviderCallContext $metering): array
            {
                $this->calls[] = ['question' => $assistantQuestion, 'reply' => $customerReply];

                return ['decision' => $this->decisions[$customerReply] ?? self::AMBIGUOUS, 'reason' => 'scripted for test'];
            }
        };
        $this->app->instance(ConsentClassifier::class, $this->consent);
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
        $engine->expects($this->never())->method('respond');
        $inbound = app(ConversationService::class)->simulateCustomerMessage($this->fixture->conversation->fresh(), $text);
        (new ProcessConversationMessage($this->fixture->conversation->id, $inbound->id))->handle($engine);

        return $inbound;
    }

    private function item(string $name): string
    {
        return (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', $name)->value('id');
    }

    /** Builds a ready order (zinger, pickup, JazzCash) and asks for its summary. */
    private function checkout(string $question = 'Upar summary hai. Kya main yeh order place kar doon?'): ScriptedLlm
    {
        $llm = $this->script([
            ScriptedLlm::tools([
                ['add_to_order', ['lines' => [['item_id' => $this->item('Zinger Burger'), 'quantity' => 1]]]],
                ['set_order_details', ['fulfillment_type' => 'pickup', 'payment_method' => 'jazzcash']],
            ]),
            ScriptedLlm::tool('request_checkout', [], 'call_2'),
            ScriptedLlm::text($question),
        ]);
        $this->turn('1 zinger burger, pickup, jazzcash');

        return $llm;
    }

    private function request(): ?AgentConfirmationRequest
    {
        return AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)->latest('created_at')->first();
    }

    private function confirmTurn(string $reply, ?string $confirmationId = null): ScriptedLlm
    {
        $llm = $this->script([ScriptedLlm::tool('confirm_order', ['confirmation_id' => $confirmationId ?? (string) $this->request()->id]), ScriptedLlm::text('...')]);
        $this->turn($reply);

        return $llm;
    }

    private function close(): void
    {
        BusinessHour::where('business_id', $this->fixture->business->id)->update(['is_closed' => true]);
    }

    private function cartLines(): int
    {
        return (int) Cart::where('conversation_id', $this->fixture->conversation->id)->where('status', 'active')->withCount('items')->value('items_count');
    }

    // ---- A. Clear Roman Urdu consent

    public function test_g_confirm_krin_and_a_repeat_place_exactly_one_order(): void
    {
        $this->consent->decisions = ['g confirm krin' => ConsentClassifier::AFFIRM, 'g confirm kr dain' => ConsentClassifier::AFFIRM];
        $this->checkout();
        $id = (string) $this->request()->id;

        $llm = $this->confirmTurn('g confirm krin', $id);
        $this->assertSame('ok', $llm->lastToolResults(1)[0]['status']);
        $this->assertSame(1, RestaurantOrder::count());

        // The customer repeats themselves: the same summary cannot place a second order.
        $llm = $this->confirmTurn('g confirm kr dain', $id);
        $this->assertSame('CONFIRMATION_NOT_ACTIVE', $llm->lastToolResults(1)[0]['data']['code']);
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_g_confirm_kr_dain_places_one_order(): void
    {
        $this->consent->decisions = ['g confirm kr dain' => ConsentClassifier::AFFIRM];
        $this->checkout();

        $this->confirmTurn('g confirm kr dain');

        $this->assertSame(1, RestaurantOrder::count());
        $this->assertSame('g confirm kr dain', $this->consent->calls[0]['reply']);
    }

    public function test_a_contextual_g_is_judged_against_the_checkout_question(): void
    {
        $this->consent->decisions = ['g' => ConsentClassifier::AFFIRM];
        $this->checkout('Kya main yeh order place kar doon?');

        $this->confirmTurn('g');

        $this->assertSame('Kya main yeh order place kar doon?', $this->consent->calls[0]['question'], 'The classifier sees the yes/no question "g" answers.');
        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_an_unclear_g_places_nothing_and_never_asks_for_a_set_phrase(): void
    {
        $this->checkout();

        $llm = $this->confirmTurn('g');

        $result = $llm->lastToolResults(1)[0];
        $this->assertSame('CONSENT_NOT_GIVEN', $result['data']['code']);
        $this->assertStringContainsString('never ask for a particular word or phrase', $result['message']);
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertSame(AgentConfirmationRequest::STATUS_ISSUED, $this->request()->status, 'The customer can still answer clearly.');
    }

    public function test_classifier_instruction_reads_short_replies_in_context(): void
    {
        $instruction = (new \ReflectionClassConstant(\App\Domain\Agent\Restaurant\LlmConsentClassifier::class, 'INSTRUCTION'))->getValue();

        $this->assertStringContainsString('Read the reply as an answer to the assistant\'s last message.', $instruction);
        $this->assertStringContainsString('is "ambiguous" when the assistant\'s last message did not ask that', $instruction);
        $this->assertStringContainsString('When unsure, answer "ambiguous".', $instruction);
    }

    // ---- B. Closed restaurant

    public function test_a_closed_restaurant_issues_no_summary_and_keeps_the_order(): void
    {
        $this->close();

        $llm = $this->checkout();

        // Model request 2 carries the request_checkout result.
        $this->assertSame('BUSINESS_CLOSED', $llm->lastToolResults(2)[0]['data']['code']);
        $this->assertNull($this->request(), 'No summary that could never be confirmed.');
        $this->assertSame(1, $this->cartLines(), 'The draft is kept.');
        $this->assertSame(0, Message::where('conversation_id', $this->fixture->conversation->id)->where('metadata->is_checkout_summary', true)->count());
        $this->assertStringContainsString('ORDERING CLOSED RIGHT NOW', $llm->requests[0]['system']);
    }

    public function test_the_screenshot_sequence_after_closing_explains_once_and_never_loops(): void
    {
        $this->consent->decisions = ['g confirm krin' => ConsentClassifier::AFFIRM, 'g confirm kr dain' => ConsentClassifier::AFFIRM, 'g' => ConsentClassifier::AFFIRM];
        $this->checkout();
        $id = (string) $this->request()->id;
        $this->close();

        // "g confirm krin": rejected as closed, without reading consent; the summary is withdrawn.
        $llm = $this->confirmTurn('g confirm krin', $id);
        $result = $llm->lastToolResults(1)[0];
        $this->assertSame('BUSINESS_CLOSED', $result['data']['code']);
        $this->assertStringContainsString('do not ask them to confirm', $result['message']);
        $this->assertSame([], $this->consent->calls);
        $request = $this->request()->fresh();
        $this->assertNull($request->active_key);
        $this->assertNull($request->consumed_by_message_id);
        $this->assertSame(AgentTransaction::STATE_OPEN, AgentTransaction::whereKey($request->transaction_id)->value('state'));
        $this->assertSame(1, $this->cartLines(), 'The draft is kept.');

        // "g confirm kr dain" and "g": no open summary to loop on, and the model is told ordering is closed.
        foreach (['g confirm kr dain', 'g'] as $reply) {
            $llm = $this->confirmTurn($reply, $id);
            $this->assertSame('CONFIRMATION_NOT_ACTIVE', $llm->lastToolResults(1)[0]['data']['code'], $reply);
            $this->assertStringContainsString('ORDERING CLOSED RIGHT NOW', $llm->requests[0]['system'], $reply);
            $this->assertStringNotContainsString('"pending_confirmation"', $llm->requests[0]['system'], $reply);
        }

        $this->assertSame(0, RestaurantOrder::count());
        $this->assertSame([], $this->consent->calls, 'Consent is never read while closed.');
    }

    public function test_accept_orders_when_closed_still_takes_orders(): void
    {
        $this->close();
        $this->fixture->business->forceFill(['metadata' => array_merge($this->fixture->business->metadata, ['accept_orders_when_closed' => true])])->save();
        $this->consent->decisions = ['g confirm krin' => ConsentClassifier::AFFIRM];

        $this->checkout();
        $this->assertSame(AgentConfirmationRequest::STATUS_ISSUED, $this->request()->status);
        $this->confirmTurn('g confirm krin');

        $this->assertSame(1, RestaurantOrder::count());
    }

    public function test_other_rejections_keep_their_own_code_for_the_model(): void
    {
        $this->consent->decisions = ['g confirm krin' => ConsentClassifier::AFFIRM];
        $this->checkout();
        $this->fixture->business->forceFill(['metadata' => array_merge($this->fixture->business->metadata, ['takeaway_enabled' => false])])->save();

        $llm = $this->confirmTurn('g confirm krin');

        $result = $llm->lastToolResults(1)[0]['data'];
        $this->assertSame('ORDER_REJECTED', $result['code']);
        $this->assertSame('FULFILLMENT_CHANNEL_DISABLED', $result['rejection_code'], 'The business rule is visible, not hidden under the generic code.');
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertNull($this->request()->fresh()->consumed_by_message_id);
    }
}
