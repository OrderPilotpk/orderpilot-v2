<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\AiRun;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\MenuItem;
use App\Models\Message;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * A worker that dies after the model changed the order leaves the run 'running'. The retry used to ask
 * the model again, which could add the same items a second time ("2 biryani" becoming 4).
 */
class CrashedAttemptRetryTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.ordering.enabled', true);

        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
    }

    private function zinger(): string
    {
        return (string) MenuItem::where('business_id', $this->fixture->business->id)->where('name', 'Zinger Burger')->value('id');
    }

    private function conversation(): Conversation
    {
        return $this->fixture->conversation->fresh();
    }

    private function llm(array $responses): ScriptedLlm
    {
        $llm = new ScriptedLlm($responses);
        $this->app->instance(AiLlmClient::class, $llm);

        return $llm;
    }

    private function addTwoZingers(): array
    {
        return [
            ScriptedLlm::tool('add_to_order', ['lines' => [['item_id' => $this->zinger(), 'quantity' => 2]]]),
            ScriptedLlm::text('Added 2 Zinger Burgers.'),
        ];
    }

    private function runJob(Message $inbound): void
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($this->never())->method('respond');
        (new ProcessConversationMessage($this->conversation()->id, $inbound->id))->handle($engine);
    }

    private function inbound(string $text): Message
    {
        return app(ConversationService::class)->simulateCustomerMessage($this->conversation(), $text);
    }

    private function zingerQuantity(): int
    {
        return (int) CartItem::whereIn('cart_id', Cart::where('conversation_id', $this->conversation()->id)->pluck('id'))->sum('quantity');
    }

    private function repliesTo(Message $inbound): \Illuminate\Support\Collection
    {
        return Message::where('conversation_id', $this->conversation()->id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->get();
    }

    /** Puts the first attempt back into the state a killed worker leaves behind. */
    private function simulateKilledWorker(Message $inbound): void
    {
        AiRun::where('message_id', $inbound->id)->update(['status' => 'running']);
        Message::where('conversation_id', $this->conversation()->id)->where('direction', 'outbound')->delete();
    }

    public function test_a_retry_after_the_cart_changed_does_not_repeat_the_change(): void
    {
        $inbound = $this->inbound('2 zinger burger please');
        $this->llm($this->addTwoZingers());
        $this->runJob($inbound);
        $this->assertSame(2, $this->zingerQuantity());

        $this->simulateKilledWorker($inbound);
        $second = $this->llm($this->addTwoZingers());
        $this->runJob($inbound);

        $this->assertSame(2, $this->zingerQuantity(), 'The retry must not add another 2.');
        $this->assertSame([], $second->requests, 'The model is not asked again.');
        $this->assertSame('needs_attention', $this->conversation()->ai_status);
        $replies = $this->repliesTo($inbound);
        $this->assertCount(1, $replies);
        $this->assertSame(Config::get('agent.kernel.fallback_reply'), $replies->first()->content);
        $this->assertSame(0, AiRun::where('message_id', $inbound->id)->where('status', 'running')->count());
    }

    public function test_a_retry_when_nothing_had_changed_answers_normally_and_closes_the_dead_run(): void
    {
        $inbound = $this->inbound('2 zinger burger please');
        AiRun::create([
            'business_id' => $this->fixture->business->id,
            'conversation_id' => $this->conversation()->id,
            'message_id' => $inbound->id,
            'request_id' => (string) \Illuminate\Support\Str::uuid(),
            'status' => 'running',
            'latency_ms' => 0,
        ]);

        $llm = $this->llm($this->addTwoZingers());
        $this->runJob($inbound);

        $this->assertSame(2, $this->zingerQuantity());
        $this->assertNotEmpty($llm->requests);
        $this->assertSame('Added 2 Zinger Burgers.', $this->repliesTo($inbound)->last()->content);
        $this->assertSame(1, AiRun::where('message_id', $inbound->id)->where('status', 'failed')->count(), 'The dead run is closed.');
        $this->assertSame(1, AiRun::where('message_id', $inbound->id)->where('status', 'completed')->count());
    }

    public function test_a_change_that_happened_before_the_dead_run_started_does_not_block_the_retry(): void
    {
        $first = $this->inbound('1 zinger burger');
        $this->llm([ScriptedLlm::tool('add_to_order', ['lines' => [['item_id' => $this->zinger(), 'quantity' => 1]]]), ScriptedLlm::text('Added.')]);
        $this->runJob($first);
        $this->assertSame(1, $this->zingerQuantity());

        Carbon::setTestNow(now()->addMinutes(10));
        $second = $this->inbound('what is the delivery charge?');
        AiRun::create([
            'business_id' => $this->fixture->business->id,
            'conversation_id' => $this->conversation()->id,
            'message_id' => $second->id,
            'request_id' => (string) \Illuminate\Support\Str::uuid(),
            'status' => 'running',
            'latency_ms' => 0,
        ]);
        $llm = $this->llm([ScriptedLlm::text('Delivery is Rs 100.')]);
        $this->runJob($second);
        Carbon::setTestNow();

        $this->assertNotEmpty($llm->requests);
        $this->assertSame('Delivery is Rs 100.', $this->repliesTo($second)->last()->content);
        $this->assertSame(1, $this->zingerQuantity());
    }

    public function test_a_running_run_of_another_message_does_not_matter(): void
    {
        $old = $this->inbound('hello');
        AiRun::create([
            'business_id' => $this->fixture->business->id,
            'conversation_id' => $this->conversation()->id,
            'message_id' => $old->id,
            'request_id' => (string) \Illuminate\Support\Str::uuid(),
            'status' => 'running',
            'latency_ms' => 0,
        ]);
        $inbound = $this->inbound('2 zinger burger please');

        $this->llm($this->addTwoZingers());
        $this->runJob($inbound);

        $this->assertSame(2, $this->zingerQuantity());
        $this->assertSame('Added 2 Zinger Burgers.', $this->repliesTo($inbound)->last()->content);
    }
}
