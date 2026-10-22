<?php

namespace Tests\Feature\AgentKernel;

use App\Domain\Agent\AgentKernel;
use App\Domain\Agent\Capabilities\Capability;
use App\Domain\Agent\Capabilities\CapabilityRegistry;
use App\Domain\Agent\ContextBuilder;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiToolCall;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** Scripted provider: returns queued responses and records every request it receives. */
class ScriptedLlm implements AiLlmClient
{
    /** @var array<int, array{messages: array, tools: array, system: ?string, model: ?string}> */
    public array $requests = [];

    /** @param array<int, AiLlmResponse|\Throwable> $script */
    public function __construct(private array $script) {}

    public static function tool(string $name, array $args, string $id = 'call_1'): AiLlmResponse
    {
        return new AiLlmResponse(toolCalls: [new AiToolCallDTO($name, $args, $id)], provider: 'scripted', model: 'scripted', stopReason: 'tool_use');
    }

    public static function text(string $text, string $stopReason = 'end_turn'): AiLlmResponse
    {
        return new AiLlmResponse(text: $text, provider: 'scripted', model: 'scripted', stopReason: $stopReason);
    }

    public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
    {
        $this->requests[] = ['messages' => $messages, 'tools' => array_map(fn ($t) => $t->name, $tools), 'system' => $systemInstruction, 'model' => $meteringContext?->requestedModel];
        $next = count($this->script) > 1 ? array_shift($this->script) : $this->script[0];
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function getModel(): string
    {
        return 'scripted';
    }

    /** Tool result payloads sent to the model in the given request. */
    public function toolResults(int $request): array
    {
        $results = [];
        foreach ($this->requests[$request]['messages'] as $message) {
            foreach ($message->parts as $part) {
                if ($part->type === 'tool_result') {
                    $results[] = $part->toolResult;
                }
            }
        }

        return $results;
    }
}

class AgentKernelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
    }

    private function restaurant(): FixtureContext
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($fixture->conversation);

        return $fixture;
    }

    private function salon(): FixtureContext
    {
        $fixture = app(FixtureRegistry::class)->make('salon_informational')->build();
        AgentKernelRouting::pin($fixture->conversation);

        return $fixture;
    }

    private function script(array $responses): ScriptedLlm
    {
        $llm = new ScriptedLlm($responses);
        $this->app->instance(AiLlmClient::class, $llm);

        return $llm;
    }

    /** Runs one customer turn through the production job; the legacy engine must not be used. */
    private function turn(Conversation $conversation, string $text, bool $expectLegacy = false): ?Message
    {
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->expects($expectLegacy ? $this->atLeastOnce() : $this->never())->method('respond')->willReturn(['success' => true, 'reply' => 'legacy reply', 'used_tools' => []]);

        $conversation = $conversation->fresh();
        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation, $text);
        (new ProcessConversationMessage($conversation->id, $inbound->id))->handle($engine);

        return Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->latest('created_at')->first();
    }

    public function test_reads_menu_through_a_validated_tool_and_returns_the_model_answer_unchanged(): void
    {
        $fixture = $this->restaurant();
        $llm = $this->script([
            ScriptedLlm::tool('search_menu', ['query' => 'zinger']),
            ScriptedLlm::text('Zinger Burger Rs 550 ka hai.'),
        ]);

        $reply = $this->turn($fixture->conversation, 'zinger burger kitne ka hai?');

        $this->assertSame('Zinger Burger Rs 550 ka hai.', $reply->content);
        $this->assertSame(AgentKernelRouting::KERNEL_V1, $reply->metadata['architecture']);
        $this->assertSame(['search_menu'], AiToolCall::pluck('tool_name')->all());

        $result = $llm->toolResults(1)[0];
        $this->assertSame('ok', $result['status']);
        $this->assertSame('Zinger Burger', $result['data']['items'][0]['name']);
        $this->assertSame(550.0, $result['data']['items'][0]['price']);
        $this->assertArrayNotHasKey('id', $result['data']['items'][0], 'Internal IDs are not exposed to the model.');

        $this->assertSame(0, Cart::count());
        $this->assertSame(0, RestaurantOrder::count());
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    public function test_multi_turn_context_carries_the_session_dialogue(): void
    {
        $fixture = $this->restaurant();
        $llm = $this->script([ScriptedLlm::text('We have Chicken Tikka Pizza in Small, Medium and Large.')]);
        $this->turn($fixture->conversation, 'Do you have pizza?');

        $llm->requests = [];
        $this->turn($fixture->conversation, 'How much is the large one?');

        $texts = array_map(fn (AiMessage $m) => [$m->role, $m->parts[0]->text ?? null], $llm->requests[0]['messages']);
        $this->assertSame(['user', 'Do you have pizza?'], $texts[0]);
        $this->assertSame(['assistant', 'We have Chicken Tikka Pizza in Small, Medium and Large.'], $texts[1]);
        $this->assertSame(['user', 'How much is the large one?'], end($texts));
    }

    public function test_history_excludes_operator_alerts_and_other_conversations(): void
    {
        $fixture = $this->restaurant();
        Message::create(['business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id, 'client_message_id' => 'sys-1', 'direction' => 'outbound', 'sender_type' => 'system', 'content' => 'SYSTEM ALERT: provider error', 'status' => 'sent']);
        $other = app(ConversationService::class)->createTestConversation($fixture->business->id);
        Message::create(['business_id' => $fixture->business->id, 'conversation_id' => $other->id, 'client_message_id' => 'other-1', 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'message from another chat', 'status' => 'delivered']);

        $llm = $this->script([ScriptedLlm::text('Hello!')]);
        $this->turn($fixture->conversation, 'Hi');

        $all = json_encode(array_map(fn (AiMessage $m) => $m->parts[0]->text ?? '', $llm->requests[0]['messages']));
        $this->assertStringNotContainsString('SYSTEM ALERT', $all);
        $this->assertStringNotContainsString('another chat', $all);
    }

    public function test_invalid_or_tenant_override_arguments_are_rejected_before_execution(): void
    {
        $fixture = $this->restaurant();
        $llm = $this->script([
            ScriptedLlm::tool('search_menu', ['query' => 'zinger', 'business_id' => 'another-tenant']),
            ScriptedLlm::tool('search_menu', ['query' => 5], 'call_2'),
            ScriptedLlm::text('Which item would you like to know about?'),
        ]);

        $this->turn($fixture->conversation, 'zinger price?');

        $first = $llm->toolResults(1)[0];
        $this->assertSame('rejected', $first['status']);
        $this->assertStringContainsString("unknown argument 'business_id'", $first['message']);
        $second = $llm->toolResults(2)[1];
        $this->assertSame('rejected', $second['status']);
        $this->assertStringContainsString('must be of type string', $second['message']);
        $this->assertSame(['failed', 'failed'], AiToolCall::pluck('status')->all());
    }

    public function test_transactional_and_unexposed_tools_cannot_be_called(): void
    {
        $fixture = $this->restaurant();
        $llm = $this->script([
            ScriptedLlm::tool('Add_To_Cart', ['item_id' => 'x', 'quantity' => 2]),
            ScriptedLlm::tool('Create_Order', ['payment_method' => 'cod'], 'call_2'),
            ScriptedLlm::text('I can share menu details; our team will help you place the order.'),
        ]);

        $this->turn($fixture->conversation, '2 zinger burger chahiye, order kar do');

        $this->assertSame('rejected', $llm->toolResults(1)[0]['status']);
        $this->assertSame('rejected', $llm->toolResults(2)[1]['status']);
        $this->assertNotContains('Add_To_Cart', $llm->requests[0]['tools']);
        $this->assertNotContains('Create_Order', $llm->requests[0]['tools']);
        $this->assertSame(0, Cart::count());
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertStringContainsString('cannot place orders', $llm->requests[0]['system']);
    }

    public function test_draft_or_commit_tier_tools_are_never_exposed_or_executed(): void
    {
        $fixture = $this->restaurant();
        $executed = false;
        $draftTool = new class($executed) implements AgentTool
        {
            public function __construct(private bool &$executed) {}

            public function name(): string
            {
                return 'change_something';
            }

            public function description(): string
            {
                return 'test';
            }

            public function parameters(): array
            {
                return ['type' => 'OBJECT', 'properties' => (object) []];
            }

            public function tier(): ToolTier
            {
                return ToolTier::Draft;
            }

            public function execute(array $arguments, ToolContext $context): ToolResult
            {
                $this->executed = true;

                return ToolResult::ok([]);
            }
        };
        $capability = new class($draftTool) implements Capability
        {
            public function __construct(private AgentTool $tool) {}

            public function key(): string
            {
                return 'draft_pack';
            }

            public function appliesTo(Business $business): bool
            {
                return true;
            }

            public function tools(Business $business): array
            {
                return [$this->tool];
            }

            public function guidance(Business $business): string
            {
                return 'draft guidance';
            }
        };

        $resolved = (new CapabilityRegistry(['draft_pack' => $capability]))->resolve($fixture->business);
        $this->assertSame([], $resolved->toolNames(), 'Draft tools are filtered out under the Phase 1 tier policy.');
        $this->assertFalse($resolved->canChangeState());

        $this->app->instance(CapabilityRegistry::class, new CapabilityRegistry(['draft_pack' => $capability]));
        $this->script([ScriptedLlm::tool('change_something', []), ScriptedLlm::text('Done?')]);
        $this->turn($fixture->conversation, 'change it');
        $this->assertFalse($executed);
    }

    public function test_tool_loop_is_bounded_and_ends_in_the_safe_fallback(): void
    {
        Config::set('agent.kernel.max_tool_steps', 2);
        $fixture = $this->restaurant();
        $llm = $this->script([ScriptedLlm::tool('browse_menu', [])]);

        $reply = $this->turn($fixture->conversation, 'menu?');

        $this->assertCount(3, $llm->requests, 'max_tool_steps plus one answer-only call');
        $this->assertSame(Config::get('agent.kernel.fallback_reply'), $reply->content);
        $this->assertSame(AgentKernel::FAILURE_STEP_LIMIT, $reply->metadata['kernel_failure']);
        $this->assertSame('needs_attention', $fixture->conversation->fresh()->ai_status);
    }

    public function test_provider_failure_returns_the_fallback_without_throwing(): void
    {
        $fixture = $this->restaurant();
        $this->script([new RuntimeException('Bedrock API request failed: throttled')]);

        $reply = $this->turn($fixture->conversation, 'Hi');

        $this->assertSame(Config::get('agent.kernel.fallback_reply'), $reply->content);
        $this->assertSame(AgentKernel::FAILURE_PROVIDER, $reply->metadata['kernel_failure']);
        $this->assertStringNotContainsString('Bedrock', $reply->content);
        $this->assertSame('ai', $fixture->conversation->fresh()->handling_mode);
    }

    public function test_truncated_or_empty_answers_are_not_sent(): void
    {
        $fixture = $this->restaurant();
        $this->script([ScriptedLlm::text('Our menu has burg', 'max_tokens')]);
        $this->assertSame(AgentKernel::FAILURE_TRUNCATED, $this->turn($fixture->conversation, 'menu')->metadata['kernel_failure']);

        $this->script([ScriptedLlm::text('<thinking>internal only</thinking>')]);
        $reply = $this->turn($fixture->conversation, 'hello');
        $this->assertSame(AgentKernel::FAILURE_EMPTY, $reply->metadata['kernel_failure']);
        $this->assertStringNotContainsString('internal only', $reply->content);
    }

    public function test_tenant_isolation_tools_only_read_the_conversations_own_business(): void
    {
        $fixture = $this->restaurant();
        $otherBusiness = Business::create(['name' => 'Other Diner', 'slug' => 'other-'.uniqid(), 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true, 'ai_enabled' => true, 'currency' => 'PKR']);
        $customer = Customer::create(['business_id' => $otherBusiness->id, 'name' => 'T', 'phone' => 'TEST-9', 'is_test' => true]);
        $otherConversation = Conversation::create(['business_id' => $otherBusiness->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai', 'metadata' => ['is_test' => true]]);
        AgentKernelRouting::pin($otherConversation);

        $llm = $this->script([ScriptedLlm::tool('search_menu', ['query' => 'zinger']), ScriptedLlm::text('We do not have that.')]);
        $this->turn($otherConversation, 'zinger burger?');

        $result = $llm->toolResults(1)[0];
        $this->assertSame('not_found', $result['status']);
        $this->assertStringNotContainsString('Zinger', json_encode($result));
        $this->assertNotNull($fixture->business->id);
    }

    public function test_the_same_kernel_serves_a_non_restaurant_tenant_without_restaurant_assumptions(): void
    {
        $fixture = $this->salon();
        $llm = $this->script([
            ScriptedLlm::tool('search_knowledge', ['query' => 'haircut price']),
            ScriptedLlm::text("A men's haircut is Rs 1,200."),
        ]);

        $reply = $this->turn($fixture->conversation, 'How much is a haircut?');

        $this->assertSame(['get_business_profile', 'search_knowledge', 'request_staff_follow_up'], $llm->requests[0]['tools']);
        $system = strtolower($llm->requests[0]['system']);
        $this->assertStringContainsString('glow studio, a salon', $system);
        foreach (['menu', 'restaurant', 'delivery', 'dish', 'cart'] as $word) {
            $this->assertStringNotContainsString($word, $system, "Salon prompt must not mention '{$word}'.");
        }

        // Equal-score passages have no defined order, so assert retrieval, not position.
        $passages = $llm->toolResults(1)[0]['data']['passages'];
        $haircut = collect($passages)->first(fn ($p) => str_contains($p['content'], 'Rs 1,200'));
        $this->assertNotNull($haircut, 'The haircut price FAQ is retrieved.');
        $this->assertSame('faq', $haircut['source']);
        $this->assertSame("A men's haircut is Rs 1,200.", $reply->content);
    }

    public function test_missing_knowledge_is_reported_as_not_found(): void
    {
        $fixture = $this->salon();
        $llm = $this->script([ScriptedLlm::tool('search_knowledge', ['query' => 'gift vouchers']), ScriptedLlm::text("I don't have information about that.")]);

        $this->turn($fixture->conversation, 'Do you sell gift vouchers?');

        $this->assertSame('not_found', $llm->toolResults(1)[0]['status']);
    }

    public function test_staff_follow_up_flags_the_conversation_without_taking_it_out_of_ai(): void
    {
        $fixture = $this->salon();
        $this->script([ScriptedLlm::tool('request_staff_follow_up', ['reason' => 'Customer wants a bridal consultation']), ScriptedLlm::text('Our team will contact you about the consultation.')]);

        $this->turn($fixture->conversation, 'I want to talk to someone about bridal makeup');

        $conversation = $fixture->conversation->fresh();
        $this->assertSame('needs_attention', $conversation->ai_status);
        $this->assertSame('ai', $conversation->handling_mode);
    }

    public function test_roman_urdu_and_english_are_handled_by_the_model_not_by_rules(): void
    {
        $fixture = $this->restaurant();
        $llm = $this->script([ScriptedLlm::text('Ji, hum roz 24 ghante khule hain.')]);

        $reply = $this->turn($fixture->conversation, 'aap kab tak khule hain?');

        $this->assertSame('Ji, hum roz 24 ghante khule hain.', $reply->content);
        $this->assertStringContainsString('Roman Urdu', $llm->requests[0]['system']);
        $this->assertStringContainsString('language and script of the customer', $llm->requests[0]['system']);
    }

    public function test_managed_kernel_conversations_use_the_kernel_model_setting(): void
    {
        Config::set('agent.kernel.model', 'global.anthropic.claude-sonnet-5-5');
        $fixture = $this->restaurant();
        $llm = $this->script([ScriptedLlm::text('Hello!')]);

        $this->turn($fixture->conversation, 'Hi');

        $this->assertSame('global.anthropic.claude-sonnet-5-5', $llm->requests[0]['model']);
        $this->assertSame('apac.amazon.nova-lite-v1:0', Config::get('ai.bedrock.managed_model'), 'Production managed model is untouched.');
    }

    public function test_routing_keeps_every_other_conversation_on_the_existing_bot(): void
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $llm = $this->script([ScriptedLlm::text('kernel reply')]);

        // Test conversation not pinned to the kernel.
        $this->turn($fixture->conversation, 'Hi', expectLegacy: true);

        // Flag off: even a pinned conversation stays on the existing bot.
        AgentKernelRouting::pin($fixture->conversation);
        Config::set('agent.kernel.enabled', false);
        $this->turn($fixture->conversation, 'Hello again', expectLegacy: true);

        // A real (non-test) conversation can never be pinned or routed to the kernel.
        Config::set('agent.kernel.enabled', true);
        $customer = Customer::create(['business_id' => $fixture->business->id, 'name' => 'Real', 'phone' => '+920000000099']);
        $real = Conversation::create(['business_id' => $fixture->business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai', 'metadata' => [AgentKernelRouting::ARCHITECTURE_KEY => AgentKernelRouting::KERNEL_V1]]);
        $this->assertFalse(AgentKernelRouting::handles($real));
        $this->assertSame([], $llm->requests, 'The kernel model was never called.');

        $this->expectException(\DomainException::class);
        AgentKernelRouting::pin($real);
    }

    public function test_duplicate_delivery_of_the_same_message_is_answered_once(): void
    {
        $fixture = $this->restaurant();
        $llm = $this->script([ScriptedLlm::text('Hello!')]);
        $engine = $this->createMock(ChatbotEngine::class);
        $inbound = app(ConversationService::class)->simulateCustomerMessage($fixture->conversation->fresh(), 'Hi');

        (new ProcessConversationMessage($fixture->conversation->id, $inbound->id))->handle($engine);
        (new ProcessConversationMessage($fixture->conversation->id, $inbound->id))->handle($engine);

        $this->assertCount(1, $llm->requests);
        $this->assertSame(1, Message::where('conversation_id', $fixture->conversation->id)->where('direction', 'outbound')->count());
    }

    public function test_context_builder_is_category_neutral_and_capability_driven(): void
    {
        $restaurant = $this->restaurant();
        $salon = $this->salon();
        $builder = app(ContextBuilder::class);

        $restaurantTools = $builder->build($restaurant->conversation->fresh(), $this->inbound($restaurant))->capabilities->toolNames();
        $salonTools = $builder->build($salon->conversation->fresh(), $this->inbound($salon))->capabilities->toolNames();

        $this->assertSame(['get_business_profile', 'search_knowledge', 'request_staff_follow_up', 'search_menu', 'browse_menu', 'get_delivery_info'], $restaurantTools);
        $this->assertSame(['get_business_profile', 'search_knowledge', 'request_staff_follow_up'], $salonTools);
    }

    private function inbound(FixtureContext $fixture): Message
    {
        return Message::create(['business_id' => $fixture->business->id, 'conversation_id' => $fixture->conversation->id, 'client_message_id' => uniqid('in'), 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hi', 'status' => 'delivered']);
    }
}
