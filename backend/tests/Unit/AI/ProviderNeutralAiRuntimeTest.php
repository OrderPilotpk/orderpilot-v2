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

    public string $providerName;
    public string $modelName;

    public function __construct(array $responses = [], string $providerName = 'fake-provider', string $modelName = 'fake-neutral-model')
    {
        $this->responses = $responses;
        $this->providerName = $providerName;
        $this->modelName = $modelName;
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

        $resp = array_shift($this->responses);
        if ($resp !== null) {
            return new AiLlmResponse(
                text: $resp->text,
                toolCalls: $resp->toolCalls,
                assistantMessage: $resp->assistantMessage,
                provider: $resp->provider ?? $this->providerName,
                model: $resp->model ?? $this->modelName,
                rawResponse: $resp->rawResponse,
                httpStatus: $resp->httpStatus,
                latencyMs: $resp->latencyMs,
            );
        }

        return new AiLlmResponse(
            text: 'Default fake response',
            provider: $this->providerName,
            model: $this->modelName,
        );
    }

    public function getModel(): string
    {
        return $this->modelName;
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
            new AiLlmResponse(text: 'Hello from neutral fake LLM!', provider: 'custom_provider', model: 'custom_model'),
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
        $this->assertEquals('custom_provider', $result['provider']);
        $this->assertEquals('custom_model', $result['model']);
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
        $this->assertEquals('gemini', $response->provider);
        $this->assertEquals('gemini-3.6-flash', $response->model);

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

    public function test_image_serialization_uses_gemini_inline_data(): void
    {
        $business = Business::create(['name' => 'Test Image Biz', 'slug' => 'test-image-'.uniqid(), 'phone' => '+923001234578', 'currency' => 'PKR']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Image inspected']]]]],
        ], 200)]);

        $client = new GeminiLlmClient('testing_key_123');
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash');
        $client->generateContent([AiMessage::user([
            AiMessagePart::image('image/png', base64_encode('image bytes')),
            AiMessagePart::text('Inspect this image'),
        ])], [], null, $context);

        Http::assertSent(function ($request) {
            $parts = json_decode($request->body(), true)['contents'][0]['parts'] ?? [];

            return ($parts[0]['inlineData']['mimeType'] ?? null) === 'image/png'
                && ($parts[0]['inlineData']['data'] ?? null) === base64_encode('image bytes')
                && ($parts[1]['text'] ?? null) === 'Inspect this image';
        });
    }

    /** Test 1: Gemini thoughtSignature round-trip preservation. */
    public function test_thought_signature_round_trip_preservation(): void
    {
        $business = Business::create(['name' => 'Test Thought Biz', 'slug' => 'test-thought-' . uniqid(), 'phone' => '+923001234569', 'currency' => 'PKR']);
        $fakeTool = new FakeTool();
        $registry = new AiToolRegistry();
        $registry->register($fakeTool);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    [
                                        'functionCall' => [
                                            'name' => 'Fake_Search',
                                            'args' => ['query' => 'pizza'],
                                        ],
                                        'thoughtSignature' => 'sig_thought_999_secret',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    ['text' => 'Here is your pizza!'],
                                ],
                            ],
                        ],
                    ],
                ], 200),
        ]);

        $geminiClient = new GeminiLlmClient('testing_key_123');
        $runtime = new AgentRuntime($geminiClient, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Find pizza',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash')
        );

        $this->assertEquals('Here is your pizza!', $result['reply']);
        Http::assertSentCount(2);

        // Verify that in turn 2 HTTP request, the model turn contains the exact thoughtSignature back
        Http::assertSent(function ($request) {
            $data = json_decode($request->body(), true);
            $contents = $data['contents'] ?? [];

            // We look for turn 2 request which has 3 messages (user, model with toolCall, tool result)
            if (count($contents) < 3) {
                return false;
            }

            $modelTurn = $contents[1] ?? [];
            if (($modelTurn['role'] ?? '') !== 'model') {
                return false;
            }

            $part0 = $modelTurn['parts'][0] ?? [];

            return ($part0['functionCall']['name'] ?? '') === 'Fake_Search'
                && ($part0['thoughtSignature'] ?? '') === 'sig_thought_999_secret';
        });
    }

    /** Test 2: Parallel function-call order and state preservation. */
    public function test_parallel_function_call_order_and_state_preservation(): void
    {
        $business = Business::create(['name' => 'Test Parallel Biz', 'slug' => 'test-par-' . uniqid(), 'phone' => '+923001234570', 'currency' => 'PKR']);
        $fakeTool = new FakeTool();
        $registry = new AiToolRegistry();
        $registry->register($fakeTool);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    [
                                        'functionCall' => [
                                            'name' => 'Fake_Search',
                                            'args' => ['query' => 'burger'],
                                        ],
                                        'thoughtSignature' => 'sig_parallel_1',
                                    ],
                                    [
                                        'functionCall' => [
                                            'name' => 'Fake_Search',
                                            'args' => ['query' => 'fries'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    ['text' => 'Found burger and fries!'],
                                ],
                            ],
                        ],
                    ],
                ], 200),
        ]);

        $geminiClient = new GeminiLlmClient('testing_key_123');
        $runtime = new AgentRuntime($geminiClient, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Find burger and fries',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash')
        );

        $this->assertEquals('Found burger and fries!', $result['reply']);
        Http::assertSentCount(2);

        Http::assertSent(function ($request) {
            $data = json_decode($request->body(), true);
            $contents = $data['contents'] ?? [];

            if (count($contents) < 3) {
                return false;
            }

            $modelTurn = $contents[1] ?? [];
            $parts = $modelTurn['parts'] ?? [];

            if (count($parts) !== 2) {
                return false;
            }

            return ($parts[0]['functionCall']['name'] ?? '') === 'Fake_Search'
                && ($parts[0]['functionCall']['args']['query'] ?? '') === 'burger'
                && ($parts[0]['thoughtSignature'] ?? '') === 'sig_parallel_1'
                && ($parts[1]['functionCall']['name'] ?? '') === 'Fake_Search'
                && ($parts[1]['functionCall']['args']['query'] ?? '') === 'fries'
                && !isset($parts[1]['thoughtSignature']);
        });
    }

    /** Test 3: Actual fallback model identity in response and runtime. */
    public function test_actual_fallback_model_identity_returned_in_response_and_runtime(): void
    {
        $business = Business::create(['name' => 'Test Fallback Biz', 'slug' => 'test-fallback-' . uniqid(), 'phone' => '+923001234571', 'currency' => 'PKR']);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.6-flash:generateContent' => Http::response(['error' => ['code' => 404, 'message' => 'model not found']], 404),
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'Response from fallback model!'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $geminiClient = new GeminiLlmClient('testing_key_123');

        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash');
        $response = $geminiClient->generateContent([AiMessage::user('Hello')], [], null, $context);

        $this->assertEquals('Response from fallback model!', $response->text);
        $this->assertEquals('gemini', $response->provider);
        $this->assertEquals('gemini-3.1-flash-lite', $response->model);

        // Verify AgentRuntime captures actual fallback model
        $runtime = new AgentRuntime($geminiClient, new AiToolRegistry());
        $runResult = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Hello',
            context: ['business_id' => $business->id],
            meteringContext: $context
        );

        $this->assertEquals('gemini-3.1-flash-lite', $runResult['model']);
        $this->assertEquals('gemini', $runResult['provider']);
    }

    /** Test 4: AgentRuntime provider value comes from provider response, not a literal string. */
    public function test_agent_runtime_provider_value_comes_from_provider_response(): void
    {
        $fakeLlm = new FakeLlmClient([
            new AiLlmResponse(text: 'Response from provider Y', provider: 'provider_y_cloud', model: 'y-model-pro'),
        ]);

        $runtime = new AgentRuntime($fakeLlm, new AiToolRegistry());
        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Hello',
            context: ['business_id' => 'b123']
        );

        $this->assertEquals('provider_y_cloud', $result['provider']);
        $this->assertEquals('y-model-pro', $result['model']);
    }

    /** Test 5: Static assertion — AgentRuntime contains NO provider literal names or payload keys. */
    public function test_agent_runtime_contains_no_provider_literal_names(): void
    {
        $code = file_get_contents(app_path('Domain/AI/Runtime/AgentRuntime.php'));

        $this->assertStringNotContainsString('Gemini', $code);
        $this->assertStringNotContainsString('gemini', $code);
        $this->assertStringNotContainsString('Bedrock', $code);
        $this->assertStringNotContainsString('bedrock', $code);
        $this->assertStringNotContainsString('inlineData', $code);
        $this->assertStringNotContainsString('functionCall', $code);
        $this->assertStringNotContainsString('functionResponse', $code);
        $this->assertStringNotContainsString('functionDeclarations', $code);
        $this->assertStringNotContainsString('x-goog-api-key', $code);
    }

    /** Test 6: Canonical contract callers use AiMessage and AiToolDefinition only. */
    public function test_canonical_contract_callers_use_aimessage_and_aitooldefinition_only(): void
    {
        $reflection = new \ReflectionMethod(AiLlmClient::class, 'generateContent');
        $params = $reflection->getParameters();

        $this->assertEquals('messages', $params[0]->getName());
        $this->assertEquals('tools', $params[1]->getName());

        $docComment = $reflection->getDocComment();
        $this->assertStringContainsString('@param array<int, AiMessage> $messages', $docComment);
        $this->assertStringContainsString('@param array<int, AiToolDefinition> $tools', $docComment);
    }

    /** Test 7: Gemini functionCall.id end-to-end round-trip preservation into functionResponse.id. */
    public function test_gemini_function_call_id_end_to_end_preservation(): void
    {
        $business = Business::create(['name' => 'Test ID Biz', 'slug' => 'test-id-' . uniqid(), 'phone' => '+923001234572', 'currency' => 'PKR']);
        $fakeTool = new FakeTool();
        $registry = new AiToolRegistry();
        $registry->register($fakeTool);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    [
                                        'functionCall' => [
                                            'id' => 'call_exact_123',
                                            'name' => 'Fake_Search',
                                            'args' => ['query' => 'biryani'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    ['text' => 'Found biryani!'],
                                ],
                            ],
                        ],
                    ],
                ], 200),
        ]);

        $geminiClient = new GeminiLlmClient('testing_key_123');
        $runtime = new AgentRuntime($geminiClient, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Find biryani',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash')
        );

        $this->assertEquals('Found biryani!', $result['reply']);
        Http::assertSentCount(2);

        Http::assertSent(function ($request) {
            $data = json_decode($request->body(), true);
            $contents = $data['contents'] ?? [];

            if (count($contents) < 3) {
                return false;
            }

            $modelTurnPart = $contents[1]['parts'][0] ?? [];
            $toolResultPart = $contents[2]['parts'][0] ?? [];

            return ($modelTurnPart['functionCall']['id'] ?? null) === 'call_exact_123'
                && ($modelTurnPart['functionCall']['name'] ?? null) === 'Fake_Search'
                && ($toolResultPart['functionResponse']['id'] ?? null) === 'call_exact_123'
                && ($toolResultPart['functionResponse']['name'] ?? null) === 'Fake_Search';
        });
    }

    /** Test 8: Parallel tool calls with distinct IDs preserve matching IDs and order. */
    public function test_parallel_tool_calls_with_distinct_ids_preservation(): void
    {
        $business = Business::create(['name' => 'Test Parallel ID Biz', 'slug' => 'test-par-id-' . uniqid(), 'phone' => '+923001234573', 'currency' => 'PKR']);
        $fakeTool = new FakeTool();
        $registry = new AiToolRegistry();
        $registry->register($fakeTool);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    [
                                        'functionCall' => [
                                            'id' => 'call_id_a',
                                            'name' => 'Fake_Search',
                                            'args' => ['query' => 'item_a'],
                                        ],
                                    ],
                                    [
                                        'functionCall' => [
                                            'id' => 'call_id_b',
                                            'name' => 'Fake_Search',
                                            'args' => ['query' => 'item_b'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    ['text' => 'Parallel results retrieved'],
                                ],
                            ],
                        ],
                    ],
                ], 200),
        ]);

        $geminiClient = new GeminiLlmClient('testing_key_123');
        $runtime = new AgentRuntime($geminiClient, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Find both items',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash')
        );

        $this->assertEquals('Parallel results retrieved', $result['reply']);
        Http::assertSentCount(2);

        Http::assertSent(function ($request) {
            $data = json_decode($request->body(), true);
            $contents = $data['contents'] ?? [];

            if (count($contents) < 3) {
                return false;
            }

            $modelParts = $contents[1]['parts'] ?? [];
            $toolResultParts = $contents[2]['parts'] ?? [];

            if (count($modelParts) !== 2 || count($toolResultParts) !== 2) {
                return false;
            }

            return ($modelParts[0]['functionCall']['id'] ?? null) === 'call_id_a'
                && ($modelParts[1]['functionCall']['id'] ?? null) === 'call_id_b'
                && ($toolResultParts[0]['functionResponse']['id'] ?? null) === 'call_id_a'
                && ($toolResultParts[1]['functionResponse']['id'] ?? null) === 'call_id_b';
        });
    }

    /** Test 9: Multipart text concatenation preserves spaces between parts. */
    public function test_multipart_text_concatenation_preserves_spaces(): void
    {
        $business = Business::create(['name' => 'Test MultiText Biz', 'slug' => 'test-multi-' . uniqid(), 'phone' => '+923001234574', 'currency' => 'PKR']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'Hello '],
                                ['text' => 'world'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $geminiClient = new GeminiLlmClient('testing_key_123');
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'gemini-3.6-flash');

        $response = $geminiClient->generateContent([AiMessage::user('Hi')], [], null, $context);

        $this->assertEquals('Hello world', $response->text);
    }
}
