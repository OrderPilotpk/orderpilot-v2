<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\Clients\BedrockModelProfile;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Tools\AiToolInterface;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Models\AiProviderCall;
use App\Models\Business;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class CompatibilityLookupTool implements AiToolInterface
{
    public function getName(): string
    {
        return 'Lookup_Item';
    }

    public function getDescription(): string
    {
        return 'Look up a menu item.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => ['query' => ['type' => 'STRING']],
            'required' => ['query'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        return ['found' => true, 'name' => 'Zinger Burger', 'price' => 550];
    }
}

class BedrockModelCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private const NOVA = 'apac.amazon.nova-lite-v1:0';

    private const HAIKU = 'global.anthropic.claude-haiku-5-5';

    private const SONNET = 'global.anthropic.claude-sonnet-5-5';

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Compat Biz',
            'slug' => 'compat-'.uniqid(),
            'phone' => '+923000000000',
            'currency' => 'PKR',
        ]);
    }

    private function bedrockMock()
    {
        return $this->getMockBuilder(BedrockRuntimeClient::class)
            ->disableOriginalConstructor()
            ->addMethods(['converse'])
            ->getMock();
    }

    private function context(string $model): AiProviderCallContext
    {
        return new AiProviderCallContext($this->business->id, null, null, 'managed', 1, null, $model);
    }

    private static function textResponse(string $text, string $stopReason = 'end_turn', array $extraBlocks = [], array $usage = []): array
    {
        return [
            '@metadata' => ['statusCode' => 200],
            'stopReason' => $stopReason,
            'usage' => $usage + ['inputTokens' => 10, 'outputTokens' => 5, 'totalTokens' => 15],
            'output' => ['message' => ['role' => 'assistant', 'content' => array_merge($extraBlocks, [['text' => $text]])]],
        ];
    }

    private static function reasoningBlock(string $text, string $signature): array
    {
        return ['reasoningContent' => ['reasoningText' => ['text' => $text, 'signature' => $signature]]];
    }

    /** The active production model keeps exactly the request shape it had before. */
    public function test_nova_lite_request_parameters_are_unchanged(): void
    {
        $captured = null;
        $mock = $this->bedrockMock();
        $mock->expects($this->once())->method('converse')->willReturnCallback(function (array $params) use (&$captured) {
            $captured = $params;

            return self::textResponse('Ji, hazir hain.');
        });

        (new BedrockLlmClient(bedrockClient: $mock))->generateContent([AiMessage::user('Salam')], [], 'System', $this->context(self::NOVA));

        $this->assertSame(['temperature' => 0.2, 'maxTokens' => 2048], $captured['inferenceConfig']);
        $this->assertArrayNotHasKey('additionalModelRequestFields', $captured);
        $this->assertSame(self::NOVA, $captured['modelId']);
    }

    public function test_claude_adaptive_thinking_omits_temperature_and_sets_explicit_budget(): void
    {
        Config::set('ai.bedrock.anthropic', ['thinking' => 'adaptive', 'effort' => 'low', 'max_tokens' => 8192]);

        $captured = null;
        $mock = $this->bedrockMock();
        $mock->expects($this->once())->method('converse')->willReturnCallback(function (array $params) use (&$captured) {
            $captured = $params;

            return self::textResponse('Hello!');
        });

        (new BedrockLlmClient(bedrockClient: $mock))->generateContent([AiMessage::user('Hi')], [], 'System', $this->context(self::HAIKU));

        $this->assertSame(['maxTokens' => 8192], $captured['inferenceConfig']);
        $this->assertSame(
            ['thinking' => ['type' => 'adaptive'], 'output_config' => ['effort' => 'low']],
            $captured['additionalModelRequestFields']
        );
    }

    public function test_claude_disabled_thinking_keeps_temperature(): void
    {
        Config::set('ai.bedrock.anthropic', ['thinking' => 'disabled', 'effort' => 'medium', 'max_tokens' => 4096]);

        $profile = BedrockModelProfile::resolve(self::SONNET, 0.2, 2048);

        $this->assertSame(BedrockModelProfile::FAMILY_ANTHROPIC, $profile->family);
        $this->assertSame(['temperature' => 0.2, 'maxTokens' => 4096], $profile->inferenceConfig());
        $this->assertSame(['thinking' => ['type' => 'disabled'], 'output_config' => ['effort' => 'medium']], $profile->additionalModelRequestFields);
    }

    public function test_invalid_claude_configuration_fails_before_metering_or_provider_call(): void
    {
        Config::set('ai.bedrock.anthropic', ['thinking' => 'disabled', 'effort' => 'xhigh', 'max_tokens' => 4096]);

        $mock = $this->bedrockMock();
        $mock->expects($this->never())->method('converse');

        try {
            (new BedrockLlmClient(bedrockClient: $mock))->generateContent([AiMessage::user('Hi')], [], null, $this->context(self::HAIKU));
            $this->fail('Invalid effort with disabled thinking must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('xhigh', $e->getMessage());
        }

        $this->assertSame(0, AiProviderCall::count(), 'No metering row may be prepared for an invalid request.');
    }

    public function test_unknown_thinking_mode_is_rejected(): void
    {
        Config::set('ai.bedrock.anthropic', ['thinking' => 'enabled', 'effort' => null, 'max_tokens' => 4096]);

        $this->expectException(InvalidArgumentException::class);
        BedrockModelProfile::resolve(self::SONNET, 0.2, 2048);
    }

    /** Claude rejects a tool-use continuation that drops the reasoning block it produced. */
    public function test_reasoning_blocks_are_returned_unchanged_during_tool_loop_and_never_shown(): void
    {
        Config::set('ai.bedrock.anthropic', ['thinking' => 'adaptive', 'effort' => 'low', 'max_tokens' => 8192]);

        $reasoning = self::reasoningBlock('Customer wants a zinger; check the menu.', 'sig-abc-123');
        $secondCallParams = null;
        $calls = 0;

        $mock = $this->bedrockMock();
        $mock->expects($this->exactly(2))->method('converse')->willReturnCallback(function (array $params) use (&$secondCallParams, &$calls, $reasoning) {
            $calls++;
            if ($calls === 1) {
                return [
                    '@metadata' => ['statusCode' => 200],
                    'stopReason' => 'tool_use',
                    'usage' => ['inputTokens' => 50, 'outputTokens' => 30, 'totalTokens' => 80],
                    'output' => ['message' => ['role' => 'assistant', 'content' => [
                        $reasoning,
                        ['toolUse' => ['toolUseId' => 'tooluse_1', 'name' => 'Lookup_Item', 'input' => ['query' => 'zinger']]],
                    ]]],
                ];
            }

            $secondCallParams = $params;

            return self::textResponse('Zinger Burger is Rs 550.');
        });

        $registry = new AiToolRegistry;
        $registry->register(new CompatibilityLookupTool);
        $runtime = new AgentRuntime(new BedrockLlmClient(bedrockClient: $mock), $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Do you have a zinger?',
            context: ['business_id' => $this->business->id, 'target_language' => 'english'],
            meteringContext: $this->context(self::HAIKU)
        );

        $assistantTurn = collect($secondCallParams['messages'])->firstWhere('role', 'assistant');
        $this->assertNotNull($assistantTurn);
        $this->assertSame($reasoning, $assistantTurn['content'][0], 'Reasoning must be returned verbatim and first.');
        $this->assertArrayHasKey('toolUse', $assistantTurn['content'][1]);
        $this->assertStringNotContainsString('check the menu', $result['reply']);
        $this->assertStringNotContainsString('sig-abc-123', $result['reply']);
    }

    public function test_redacted_reasoning_and_reasoning_on_user_turns(): void
    {
        $redacted = ['reasoningContent' => ['redactedContent' => 'opaque-bytes']];
        $captured = null;

        $mock = $this->bedrockMock();
        $mock->expects($this->once())->method('converse')->willReturnCallback(function (array $params) use (&$captured) {
            $captured = $params;

            return self::textResponse('ok');
        });

        $messages = [
            AiMessage::user([AiMessagePart::text('Hi'), AiMessagePart::reasoning(['reasoningText' => ['text' => 'x', 'signature' => 'y']], 'bedrock')]),
            AiMessage::assistant([AiMessagePart::reasoning($redacted['reasoningContent'], 'bedrock'), AiMessagePart::text('Hello')]),
            AiMessage::assistant([AiMessagePart::reasoning(['thought' => 'other provider'], 'gemini')]),
            AiMessage::user('Again'),
        ];

        (new BedrockLlmClient(bedrockClient: $mock))->generateContent($messages, [], null, $this->context(self::SONNET));

        $this->assertSame([['text' => 'Hi']], $captured['messages'][0]['content'], 'Reasoning is never sent on user turns.');
        $this->assertSame($redacted, $captured['messages'][1]['content'][0]);
        $this->assertCount(2, $captured['messages'][1]['content'], 'Non-Bedrock reasoning is dropped.');
    }

    public function test_truncated_text_is_flagged(): void
    {
        $mock = $this->bedrockMock();
        $mock->method('converse')->willReturn(self::textResponse('Our menu has burg', 'max_tokens'));

        $response = (new BedrockLlmClient(bedrockClient: $mock))->generateContent([AiMessage::user('menu')], [], null, $this->context(self::NOVA));

        $this->assertSame('max_tokens', $response->stopReason);
        $this->assertTrue($response->isTruncated());
        $this->assertSame('max_tokens', $response['stop_reason']);
    }

    public function test_truncated_tool_request_is_refused_but_metering_is_finalized(): void
    {
        $mock = $this->bedrockMock();
        $mock->method('converse')->willReturn([
            '@metadata' => ['statusCode' => 200],
            'stopReason' => 'max_tokens',
            'usage' => ['inputTokens' => 40, 'outputTokens' => 2048, 'totalTokens' => 2088],
            'output' => ['message' => ['role' => 'assistant', 'content' => [
                ['toolUse' => ['toolUseId' => 'tooluse_cut', 'name' => 'Add_To_Cart', 'input' => ['item_id' => 'abc']]],
            ]]],
        ]);

        try {
            (new BedrockLlmClient(bedrockClient: $mock))->generateContent([AiMessage::user('add')], [], null, $this->context(self::NOVA));
            $this->fail('A tool request cut off by the token limit must not be executed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('truncated', $e->getMessage());
        }

        $call = AiProviderCall::firstOrFail();
        $this->assertSame('finalized', $call->metering_state);
        $this->assertSame(2048, (int) $call->output_tokens);
    }

    public function test_cache_read_tokens_are_recorded(): void
    {
        $mock = $this->bedrockMock();
        $mock->method('converse')->willReturn(self::textResponse('ok', 'end_turn', [], [
            'inputTokens' => 100,
            'outputTokens' => 5,
            'totalTokens' => 105,
            'cacheReadInputTokens' => 64,
            'cacheWriteInputTokens' => 0,
        ]));

        (new BedrockLlmClient(bedrockClient: $mock))->generateContent([AiMessage::user('hi')], [], null, $this->context(self::SONNET));

        $call = AiProviderCall::firstOrFail();
        $this->assertSame(64, (int) $call->cached_input_tokens);
        $this->assertSame('unresolved', $call->cost_status, 'Bedrock ledger pricing remains disabled in this phase.');
    }

    public function test_model_family_detection(): void
    {
        $this->assertSame(BedrockModelProfile::FAMILY_NOVA, BedrockModelProfile::familyFor(self::NOVA));
        $this->assertSame(BedrockModelProfile::FAMILY_ANTHROPIC, BedrockModelProfile::familyFor(self::HAIKU));
        $this->assertSame(BedrockModelProfile::FAMILY_ANTHROPIC, BedrockModelProfile::familyFor('anthropic.claude-sonnet-5-5'));
        $this->assertSame(BedrockModelProfile::FAMILY_GENERIC, BedrockModelProfile::familyFor('meta.llama3-70b-instruct-v1:0'));
    }
}
