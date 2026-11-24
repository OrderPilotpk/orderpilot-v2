<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Cost guards (BOT-E7): a cap on what the model reads, a per-chat message rate limit and an optional
 * per-business daily budget. All checks happen before any model call.
 */
class UsageLimitsTest extends TestCase
{
    use RefreshDatabase;

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function conversation(): Conversation
    {
        return $this->fixture->conversation->fresh();
    }

    /** @return array{0: ?Message, 1: ScriptedLlm} */
    private function turn(string $text, ?Conversation $conversation = null, ?ScriptedLlm $llm = null): array
    {
        $conversation ??= $this->conversation();
        $llm ??= new ScriptedLlm([ScriptedLlm::text('Bot answer.')]);
        $this->app->instance(AiLlmClient::class, $llm);
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->method('respond')->willReturn(['success' => true, 'reply' => 'legacy', 'used_tools' => []]);

        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation->fresh(), $text);
        (new ProcessConversationMessage($conversation->id, $inbound->id))->handle($engine);

        $reply = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->latest('created_at')->first();

        return [$reply, $llm];
    }

    public function test_the_model_reads_only_the_first_part_of_a_huge_message_and_the_stored_message_is_untouched(): void
    {
        Config::set('agent.limits.max_inbound_chars', 500);
        $huge = str_repeat('biryani ', 2000); // 16,000 characters

        [$reply, $llm] = $this->turn($huge);

        $this->assertSame('Bot answer.', $reply->content);
        $sent = end($llm->requests[0]['messages'])->parts[0]->text;
        $this->assertLessThanOrEqual(500, mb_strlen($sent));
        $this->assertGreaterThan(400, mb_strlen($sent));
        $this->assertSame(mb_strlen($huge), mb_strlen(Message::where('direction', 'inbound')->latest('created_at')->first()->content), 'The customer message is stored in full.');
    }

    public function test_a_short_message_is_not_changed_and_old_huge_messages_are_capped_in_the_history(): void
    {
        Config::set('agent.limits.max_inbound_chars', 500);
        $this->turn(str_repeat('x', 5000));

        [, $llm] = $this->turn('hello there');

        $texts = array_map(fn ($m) => $m->parts[0]->text ?? '', $llm->requests[0]['messages']);
        $this->assertSame('hello there', end($texts));
        foreach ($texts as $text) {
            $this->assertLessThanOrEqual(500, mb_strlen($text));
        }
    }

    public function test_too_many_messages_in_the_window_get_one_notice_and_no_model_call(): void
    {
        Config::set('agent.limits.conversation_messages', 3);
        Config::set('agent.limits.conversation_window_minutes', 10);

        foreach (['one', 'two', 'three'] as $text) {
            [$reply] = $this->turn($text);
            $this->assertSame('Bot answer.', $reply->content, $text);
        }

        [$fourth, $llm] = $this->turn('four');
        $this->assertSame('rate_limited', $fourth->metadata['error_type']);
        $this->assertStringContainsString('sending messages very quickly', $fourth->content);
        $this->assertSame([], $llm->requests);

        [$fifth, $llm] = $this->turn('five');
        $this->assertNull($fifth, 'The notice is sent once per window; further messages get no reply.');
        $this->assertSame([], $llm->requests);
        $this->assertSame(3, AiRun::count(), 'No bot turn was started for the blocked messages.');
    }

    public function test_the_bot_answers_again_after_the_window_has_passed(): void
    {
        Config::set('agent.limits.conversation_messages', 2);
        Config::set('agent.limits.conversation_window_minutes', 10);
        $this->turn('one');
        $this->turn('two');
        [$blocked] = $this->turn('three');
        $this->assertSame('rate_limited', $blocked->metadata['error_type']);

        Carbon::setTestNow(now()->addMinutes(11));
        [$reply, $llm] = $this->turn('four');

        $this->assertSame('Bot answer.', $reply->content);
        $this->assertCount(1, $llm->requests);
    }

    public function test_the_rate_limit_is_per_conversation_and_can_be_switched_off(): void
    {
        Config::set('agent.limits.conversation_messages', 0);
        foreach (range(1, 30) as $i) {
            [$reply] = $this->turn("message {$i}");
            $this->assertSame('Bot answer.', $reply->content, "message {$i}");
        }
    }

    public function test_the_daily_budget_has_a_generous_default_and_zero_switches_it_off(): void
    {
        $this->assertSame(2000, (int) Config::get('agent.limits.business_daily_turns'), 'A safety net is on by default.');
        Config::set('agent.limits.business_daily_turns', 0);
        Config::set('agent.limits.conversation_messages', 0);
        foreach (range(1, 8) as $i) {
            [$reply] = $this->turn("question {$i}");
            $this->assertSame('Bot answer.', $reply->content);
        }
    }

    public function test_reaching_the_daily_budget_stops_the_bot_notifies_once_and_flags_the_chat(): void
    {
        Config::set('agent.limits.conversation_messages', 0);
        Config::set('agent.limits.business_daily_turns', 2);
        $this->fixture->business->update(['metadata' => array_merge($this->fixture->business->metadata ?? [], ['fallback_message' => 'Our team will reply shortly.'])]);

        $this->turn('one');
        $this->turn('two');
        [$third, $llm] = $this->turn('three');

        $this->assertSame('daily_budget_reached', $third->metadata['error_type']);
        $this->assertSame('Our team will reply shortly.', $third->content);
        $this->assertSame([], $llm->requests);
        $this->assertSame('needs_attention', $this->conversation()->ai_status);

        [$fourth] = $this->turn('four');
        $this->assertNull($fourth, 'One notice per hour per chat.');
        $this->assertSame(2, AiRun::count());
    }

    public function test_the_budget_notice_has_a_default_text_and_the_budget_resets_the_next_day(): void
    {
        Config::set('agent.limits.conversation_messages', 0);
        Config::set('agent.limits.business_daily_turns', 1);
        $this->turn('one');
        [$blocked] = $this->turn('two');
        $this->assertStringContainsString('automated assistant', $blocked->content);

        Carbon::setTestNow(now()->addDay()->addHour());
        [$reply, $llm] = $this->turn('good morning');

        $this->assertSame('Bot answer.', $reply->content);
        $this->assertCount(1, $llm->requests);
    }
}
