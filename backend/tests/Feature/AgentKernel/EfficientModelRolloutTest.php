<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\Conversation;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Rolling out the cheaper model one business at a time: a superadmin opts a business in with the
 * 'ai_efficient_model' feature override, and only when an efficient model is configured.
 */
class EfficientModelRolloutTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULT = 'global.anthropic.claude-sonnet-5-5';

    private const EFFICIENT = 'global.anthropic.claude-haiku-5-5';

    private FixtureContext $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
        Config::set('agent.kernel.model', self::DEFAULT);
        $this->fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($this->fixture->conversation);
    }

    private function modelUsed(): string
    {
        $llm = new ScriptedLlm([ScriptedLlm::text('ok')]);
        $this->app->instance(AiLlmClient::class, $llm);
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->method('respond')->willReturn(['success' => true, 'reply' => 'legacy', 'used_tools' => []]);
        $conversation = Conversation::find($this->fixture->conversation->id);
        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation, 'hello there');
        (new ProcessConversationMessage($conversation->id, $inbound->id))->handle($engine);

        return (string) $llm->requests[0]['model'];
    }

    public function test_everyone_uses_the_default_model_unless_opted_in(): void
    {
        $this->assertSame(self::DEFAULT, $this->modelUsed());
    }

    public function test_an_opted_in_business_uses_the_efficient_model(): void
    {
        Config::set('agent.kernel.efficient_model', self::EFFICIENT);
        $this->fixture->business->setFeatureOverride('ai_efficient_model', true, 'Haiku pilot');

        $this->assertSame(self::EFFICIENT, $this->modelUsed());
    }

    public function test_the_override_does_nothing_when_no_efficient_model_is_configured(): void
    {
        Config::set('agent.kernel.efficient_model', '');
        $this->fixture->business->setFeatureOverride('ai_efficient_model', true, 'Haiku pilot');

        $this->assertSame(self::DEFAULT, $this->modelUsed());
    }

    public function test_a_business_that_is_not_opted_in_keeps_the_default_even_when_an_efficient_model_exists(): void
    {
        Config::set('agent.kernel.efficient_model', self::EFFICIENT);

        $this->assertSame(self::DEFAULT, $this->modelUsed());

        $this->fixture->business->setFeatureOverride('ai_efficient_model', false, 'Back to Sonnet');
        $this->assertSame(self::DEFAULT, $this->modelUsed());
    }

    public function test_removing_the_override_returns_the_business_to_the_default(): void
    {
        Config::set('agent.kernel.efficient_model', self::EFFICIENT);
        $this->fixture->business->setFeatureOverride('ai_efficient_model', true);
        $this->assertSame(self::EFFICIENT, $this->modelUsed());

        $this->fixture->business->fresh()->setFeatureOverride('ai_efficient_model', null);
        $this->assertSame(self::DEFAULT, $this->modelUsed());
    }
}
