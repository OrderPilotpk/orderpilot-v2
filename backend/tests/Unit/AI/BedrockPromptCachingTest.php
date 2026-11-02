<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiToolDefinition;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Models\Business;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * Prompt caching: the prompt part that repeats on every call (tools, system prompt, earlier turns) is billed
 * at the cheap cache-read rate. Off by default, and only for Claude models.
 */
class BedrockPromptCachingTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKPOINT = ['cachePoint' => ['type' => 'default']];

    private function params(string $model): array
    {
        return [
            'modelId' => $model,
            'messages' => [
                ['role' => 'user', 'content' => [['text' => 'first question']]],
                ['role' => 'assistant', 'content' => [['text' => 'first answer']]],
                ['role' => 'user', 'content' => [['text' => 'second question']]],
            ],
            'system' => [['text' => 'You are a restaurant assistant.']],
            'toolConfig' => ['tools' => [['toolSpec' => ['name' => 'search_menu']], ['toolSpec' => ['name' => 'add_to_order']]]],
            'inferenceConfig' => ['maxTokens' => 100],
        ];
    }

    public function test_caching_is_off_by_default_and_the_request_is_unchanged(): void
    {
        $this->assertFalse((bool) Config::get('ai.bedrock.prompt_caching'));
        $params = $this->params('global.anthropic.claude-haiku-5-5');

        $this->assertSame($params, BedrockLlmClient::withPromptCaching($params));
    }

    public function test_when_on_claude_gets_a_checkpoint_after_tools_system_and_the_last_message(): void
    {
        Config::set('ai.bedrock.prompt_caching', true);

        $out = BedrockLlmClient::withPromptCaching($this->params('global.anthropic.claude-haiku-5-5'));

        $this->assertSame(self::CHECKPOINT, end($out['toolConfig']['tools']));
        $this->assertCount(3, $out['toolConfig']['tools']);
        $this->assertSame(self::CHECKPOINT, end($out['system']));
        $this->assertCount(2, $out['system']);
        $this->assertSame(self::CHECKPOINT, end($out['messages'][2]['content']));
        $this->assertSame([['text' => 'first question']], $out['messages'][0]['content'], 'Earlier messages are untouched.');
        $this->assertSame([['text' => 'first answer']], $out['messages'][1]['content']);

        $count = 0;
        array_walk_recursive($out, function ($value, $key) use (&$count) {
            if ($key === 'type' && $value === 'default') {
                $count++;
            }
        });
        $this->assertSame(3, $count, 'Three checkpoints; Converse allows four.');
    }

    /** @dataProvider otherFamilies */
    public function test_other_model_families_never_get_checkpoints(string $model): void
    {
        Config::set('ai.bedrock.prompt_caching', true);
        $params = $this->params($model);

        $this->assertSame($params, BedrockLlmClient::withPromptCaching($params), $model);
    }

    /** @return array<string, array{0: string}> */
    public static function otherFamilies(): array
    {
        return [
            'nova' => ['apac.amazon.nova-lite-v1:0'],
            'gpt-oss' => ['openai.gpt-oss-120b-1:0'],
            'qwen' => ['qwen.qwen3-32b-v1:0'],
        ];
    }

    public function test_a_request_without_tools_or_system_still_works(): void
    {
        Config::set('ai.bedrock.prompt_caching', true);
        $params = ['modelId' => 'global.anthropic.claude-sonnet-5-5', 'messages' => [['role' => 'user', 'content' => [['text' => 'hi']]]]];

        $out = BedrockLlmClient::withPromptCaching($params);

        $this->assertArrayNotHasKey('system', $out);
        $this->assertArrayNotHasKey('toolConfig', $out);
        $this->assertSame(self::CHECKPOINT, end($out['messages'][0]['content']));
    }

    public function test_the_checkpoints_reach_the_converse_call_only_when_enabled(): void
    {
        $business = Business::create(['name' => 'Cache Biz', 'slug' => 'cache-'.uniqid(), 'phone' => '+923000000000', 'currency' => 'PKR']);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'global.anthropic.claude-haiku-5-5');
        $sent = [];
        $mock = $this->getMockBuilder(BedrockRuntimeClient::class)->disableOriginalConstructor()->addMethods(['converse'])->getMock();
        $mock->method('converse')->willReturnCallback(function (array $p) use (&$sent) {
            $sent[] = $p;

            return [
                '@metadata' => ['statusCode' => 200], 'stopReason' => 'end_turn',
                'usage' => ['inputTokens' => 10, 'outputTokens' => 5, 'totalTokens' => 15],
                'output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'ok']]]],
            ];
        });
        $client = new BedrockLlmClient(bedrockClient: $mock);
        $tools = [new AiToolDefinition('search_menu', 'Search the menu', ['type' => 'OBJECT', 'properties' => []])];

        $client->generateContent([AiMessage::user('hi')], $tools, 'system text', $context);
        Config::set('ai.bedrock.prompt_caching', true);
        $client->generateContent([AiMessage::user('hi')], $tools, 'system text', $context);

        $this->assertStringNotContainsString('cachePoint', json_encode($sent[0]));
        $this->assertSame(3, substr_count(json_encode($sent[1]), 'cachePoint'));
    }
}
