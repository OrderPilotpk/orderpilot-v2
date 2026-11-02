<?php

namespace Tests\Feature;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\ConversationService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * A business whose trial ended must not get bot replies (every reply costs us a model call), exactly as its
 * owner cannot log in to the dashboard. Paid subscribers and businesses without a trial date are unaffected.
 */
class TrialExpiredBotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        $this->seed(PlanSeeder::class);
    }

    private function restaurant(?\DateTimeInterface $trialEndsAt)
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($fixture->conversation);
        $fixture->business->forceFill(['trial_ends_at' => $trialEndsAt])->save();

        return $fixture;
    }

    /** @return array{0: ?Message, 1: ScriptedLlm} */
    private function turn(Conversation $conversation, string $text): array
    {
        $llm = new ScriptedLlm([ScriptedLlm::text('Bot answer.')]);
        $this->app->instance(AiLlmClient::class, $llm);
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->method('respond')->willReturn(['success' => true, 'reply' => 'legacy reply', 'used_tools' => []]);

        $conversation = $conversation->fresh();
        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation, $text);
        (new ProcessConversationMessage($conversation->id, $inbound->id))->handle($engine);

        $reply = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')
            ->where('sender_type', '!=', 'system')->latest('created_at')->first();

        return [$reply, $llm];
    }

    public function test_an_expired_trial_turns_the_bot_off_and_costs_no_model_call(): void
    {
        $fixture = $this->restaurant(now()->subDay());

        $this->assertTrue($fixture->business->fresh()->isTrialExpired());
        $this->assertFalse($fixture->business->fresh()->isAiEnabled());

        [$reply, $llm] = $this->turn($fixture->conversation, 'Do you have pizza?');

        $this->assertSame([], $llm->requests, 'No model call, so no AI cost, after the trial ended.');
        $this->assertSame('ai_disabled', $reply->metadata['error_type'] ?? null);
        $this->assertNotSame('Bot answer.', $reply->content);
    }

    public function test_a_running_trial_keeps_the_bot_on(): void
    {
        $fixture = $this->restaurant(now()->addDays(3));

        $this->assertTrue($fixture->business->fresh()->isAiEnabled());

        [$reply, $llm] = $this->turn($fixture->conversation, 'Do you have pizza?');

        $this->assertSame('Bot answer.', $reply->content);
        $this->assertCount(1, $llm->requests);
    }

    public function test_a_business_without_a_trial_date_is_not_affected(): void
    {
        $fixture = $this->restaurant(null);

        $this->assertTrue($fixture->business->fresh()->isAiEnabled());
    }

    public function test_a_paid_active_subscription_keeps_the_bot_on_after_the_trial_date(): void
    {
        $fixture = $this->restaurant(now()->subDays(10));
        $this->assertFalse($fixture->business->fresh()->isAiEnabled());

        $plan = Plan::where('slug', 'business')->firstOrFail();
        Subscription::create([
            'business_id' => $fixture->business->id,
            'plan_id' => (string) $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'amount' => 5000,
            'currency' => 'PKR',
            'starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addMonth(),
        ]);

        $this->assertFalse($fixture->business->fresh()->isTrialExpired());
        $this->assertTrue($fixture->business->fresh()->isAiEnabled());
    }

    public function test_extending_the_trial_turns_the_bot_back_on(): void
    {
        $fixture = $this->restaurant(now()->subDay());
        $this->assertFalse($fixture->business->fresh()->isAiEnabled());

        $fixture->business->forceFill(['trial_ends_at' => now()->addDays(3)])->save();

        $this->assertTrue($fixture->business->fresh()->isAiEnabled());
    }
}
