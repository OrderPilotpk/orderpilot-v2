<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\DTOs\AiToolDefinition;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Tools\AiToolInterface;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FakeLlmClient implements AiLlmClient
{
    /** @var array<int, array{messages: array, tools: array, systemInstruction: ?string}> */
    public array $calls = [];

    /** @var array<int, AiLlmResponse> */
    public array $responses = [];

    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    public function generateContent(
        array $messages,
        array $tools = [],
        ?string $systemInstruction = null,
        ?AiProviderCallContext $meteringContext = null,
    ): AiLlmResponse {
        $this->calls[] = [
            'messages' => $messages,
            'tools' => $tools,
            'systemInstruction' => $systemInstruction,
        ];

        return array_shift($this->responses) ?? new AiLlmResponse(text: 'Default fake response');
    }

    public function getModel(): string
    {
        return 'fake-neutral-model';
    }
}

class FakeTool implements AiToolInterface
{
    public int $executionCount = 0;
    public array $lastArgs = [];

    public function getName(): string
    {
        return 'Fake_Search';
    }

    public function getDescription(): string
    {
        return 'Fake tool for testing neutral abstraction';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string'],
            ],
            'required' => ['query'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $this->executionCount++;
        $this->lastArgs = $args;

        return [
            'success' => true,
            'items' => ['fake item 1', 'fake item 2'],
        ];
    }
}

class FakeMutationTool implements AiToolInterface
{
    public int $executionCount = 0;

    public function getName(): string
    {
        return 'Add_To_Cart';
    }

    public function getDescription(): string
    {
        return 'Fake mutation tool';
    }

    public function getParameters(): array
    {
        return ['type' => 'object'];
    }

    public function execute(array $args, array $context): array
    {
        $this->executionCount++;

        return [
            'success' => true,
            'added_item' => ['name' => 'Pizza'],
            'total' => '1200',
        ];
    }
}

class ProviderNeutralAiRuntimeTest extends TestCase
{
    use RefreshDatabase;

    /** Test A: AgentRuntime works with a pure stub/fake AiLlmClient (no GeminiLlmClient dependency). */
    public function test_agent_runtime_works_with_fake_llm_client(): void
    {
        $fakeLlm = new FakeLlmClient([
            new AiLlmResponse(text: 'Hello from neutral fake LLM!'),
        ]);

        $registry = new AiToolRegistry();
        $runtime = new AgentRuntime($fakeLlm, $registry);

        $result = $runtime->run(
            systemInstruction: 'You are a helpful assistant.',
            history: [['role' => 'user', 'text' => 'Hi']],
            incomingText: 'Hello',
            context: ['business_id' => 'b123']
        );

        $this->assertEquals('Hello from neutral fake LLM!', $result['reply']);
        $this->assertEquals('fake-neutral-model', $result['model']);
        $this->assertCount(1, $fakeLlm->calls);

        /** @var AiMessage $userMsg */
        $userMsg = $fakeLlm->calls[0]['messages'][1] ?? null;
        $this->assertInstanceOf(AiMessage::class, $userMsg);
        $this->assertEquals('user', $userMsg->role);
        $this->assertEquals('Hello', $userMsg->parts[0]->text);
    }

    /** Test B: Tool-call round trip using provider-neutral structures. */
    public function test_tool_call_round_trip_with_canonical_structures(): void
    {
        $fakeTool = new FakeTool();
        $registry = new AiToolRegistry();
        $registry->register($fakeTool);

        $fakeLlm = new FakeLlmClient([
            // Turn 1: Model requests Fake_Search tool
            new AiLlmResponse(
                text: null,
                toolCalls: [new AiToolCallDTO('Fake_Search', ['query' => 'biryani'], 'call_abc_123')]
            ),
            // Turn 2: Model returns final synthesis after seeing tool result
            new AiLlmResponse(
                text: 'We found delicious biryani for you!',
                toolCalls: []
            ),
        ]);

        $runtime = new AgentRuntime($fakeLlm, $registry);

        $result = $runtime->run(
            systemInstruction: 'Search catalog assistant',
            history: [],
            incomingText: 'Do you have biryani?',
            context: ['business_id' => 'b123']
        );

        $this->assertEquals('We found delicious biryani for you!', $result['reply']);
        $this->assertContains('Fake_Search', $result['used_tools']);
        $this->assertEquals(1, $fakeTool->executionCount);
        $this->assertEquals(['query' => 'biryani'], $fakeTool->lastArgs);

        // Turn 2 check: verify canonical tool result message sent to LLM
        $this->assertCount(2, $fakeLlm->calls);
        $turn2Messages = $fakeLlm->calls[1]['messages'];

        // Message 0: user turn ("Do you have biryani?")
        // Message 1: assistant tool call turn
        // Message 2: tool result turn
        $toolResMsg = $turn2Messages[2] ?? null;
        $this->assertInstanceOf(AiMessage::class, $toolResMsg);
        $this->assertEquals('tool', $toolResMsg->role);
        $this->assertEquals('Fake_Search', $toolResMsg->parts[0]->toolName);
        $this->assertEquals(['success' => true, 'items' => ['fake item 1', 'fake item 2']], $toolResMsg->parts[0]->toolResult);
    }

    /** Test C: Mutation safety remains unchanged (duplicate tool-call in same turn is not executed twice). */
    public function test_duplicate_tool_call_in_same_turn_is_exec_once(): void
    {
        $mutationTool = new FakeMutationTool();
        $registry = new AiToolRegistry();
        $registry->register($mutationTool);

        $fakeLlm = new FakeLlmClient([
            new AiLlmResponse(
                text: null,
                toolCalls: [
                    new AiToolCallDTO('Add_To_Cart', ['item_id' => 1]),
                    new AiToolCallDTO('Add_To_Cart', ['item_id' => 1]), // Duplicate call in same turn
                ]
            ),
            new AiLlmResponse(text: 'Added pizza to cart!'),
        ]);

        $runtime = new AgentRuntime($fakeLlm, $registry);

        $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Add pizza',
            context: ['business_id' => 'b123']
        );

        // Idempotency guard must execute the mutation tool exactly once
        $this->assertEquals(1, $mutationTool->executionCount);
    }

    /** Test D: Generic tool definitions provided to AgentRuntime and translated by Gemini adapter. */
    public function test_generic_tool_definitions_translated_to_gemini_declarations(): void
    {
        $fakeTool = new FakeTool();
        $registry = new AiToolRegistry();
        $registry->register($fakeTool);

        $definitions = $registry->getDefinitions();
        $this->assertCount(1, $definitions);
        $this->assertInstanceOf(AiToolDefinition::class, $definitions[0]);
        $this->assertEquals('Fake_Search', $definitions[0]->name);
        $this->assertEquals('Fake tool for testing neutral abstraction', $definitions[0]->description);

        // Verify GeminiLlmClient translates neutral definitions to functionDeclarations
        $geminiClient = new GeminiLlmClient('dummy_key');
        $translated = (new \ReflectionClass($geminiClient))
            ->getMethod('translateToolsToGeminiDeclarations')
            ->invoke($geminiClient, $definitions);

        $expected = [
            [
                'functionDeclarations' => [
                    [
                        'name' => 'Fake_Search',
                        'description' => 'Fake tool for testing neutral abstraction',
                        'parameters' => [
                            'type' => 'object',
                            'properties' => [
                                'query' => ['type' => 'string'],
                            ],
                            'required' => ['query'],
                        ],
                    ],
                ],
            ],
        ];

        $this->assertEquals($expected, $translated);
    }

    /** Test E: Gemini text serialization compatibility using Http::fake. */
    public function test_gemini_text_serialization_compatibility(): void
    {
        $business = Business::create(['name' => 'Test Biz', 'slug' => 'test-biz-' . uniqid(), 'phone' => '+923001234567', 'currency' => 'PKR']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'Hello from fake Gemini endpoint!'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $geminiClient = new GeminiLlmClient('testing_key_123');

        $messages = [
            AiMessage::user('Can I order food?'),
        ];
        $tools = [
            new AiToolDefinition('Browse_Catalog', 'Browse catalog items', ['type' => 'object']),
        ];

        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash');
        $response = $geminiClient->generateContent($messages, $tools, 'System instructions here', $context);

        $this->assertEquals('Hello from fake Gemini endpoint!', $response->text);

        Http::assertSent(function ($request) {
            $data = json_decode($request->body(), true);

            return $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.6-flash:generateContent'
                && $request->header('x-goog-api-key')[0] === 'testing_key_123'
                && ($data['systemInstruction']['parts'][0]['text'] ?? null) === 'System instructions here'
                && ($data['contents'][0]['role'] ?? null) === 'user'
                && ($data['contents'][0]['parts'][0]['text'] ?? null) === 'Can I order food?'
                && ($data['tools'][0]['functionDeclarations'][0]['name'] ?? null) === 'Browse_Catalog';
        });
    }

    /** Test F: Audio serialization compatibility to Gemini inlineData. */
    public function test_audio_serialization_compatibility(): void
    {
        $business = Business::create(['name' => 'Test Audio Biz', 'slug' => 'test-audio-' . uniqid(), 'phone' => '+923001234568', 'currency' => 'PKR']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'Audio processed successfully'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $geminiClient = new GeminiLlmClient('testing_key_123');

        $messages = [
            AiMessage::user([
                AiMessagePart::audio('audio/ogg', 'BASE64_AUDIO_PAYLOAD_HERE'),
                AiMessagePart::text('Please process this audio'),
            ]),
        ];

        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash');
        $response = $geminiClient->generateContent($messages, [], null, $context);

        $this->assertEquals('Audio processed successfully', $response->text);

        Http::assertSent(function ($request) {
            $data = json_decode($request->body(), true);
            $parts = $data['contents'][0]['parts'] ?? [];

            return isset($parts[0]['inlineData'])
                && $parts[0]['inlineData']['mimeType'] === 'audio/ogg'
                && $parts[0]['inlineData']['data'] === 'BASE64_AUDIO_PAYLOAD_HERE'
                && ($parts[1]['text'] ?? null) === 'Please process this audio';
        });
    }
}
