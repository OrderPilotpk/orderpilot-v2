<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Clients\ModeAwareAiLlmClient;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\BedrockProviderCallRecorder;
use App\Domain\AI\Pricing\AiPricingVersionResolver;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Domain\AI\Runtime\ManagedAiRuntimeSelection;
use App\Domain\AI\Tools\AiToolInterface;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Models\AiModel;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FakeSearchTool implements AiToolInterface
{
    public function getName(): string
    {
        return 'Fake_Search';
    }

    public function getDescription(): string
    {
        return 'Search catalog fake tool.';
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
        return [
            'status' => 'success',
            'query' => $args['query'] ?? '',
            'found' => ['biryani'],
        ];
    }
}

class BedrockRuntimeTest extends TestCase
{
    use RefreshDatabase;

    private function createBedrockClientMock()
    {
        return $this->getMockBuilder(\Aws\BedrockRuntime\BedrockRuntimeClient::class)
            ->disableOriginalConstructor()
            ->addMethods(['converse'])
            ->getMock();
    }

    /** Test A & I: Managed text routes to Bedrock and reports provider identity as bedrock. */
    public function test_managed_text_routes_to_bedrock(): void
    {
        $business = Business::create(['name' => 'Managed Text Biz', 'slug' => 'managed-text-' . uniqid(), 'phone' => '+923001111111', 'currency' => 'PKR']);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->once())
            ->method('converse')
            ->willReturn([
                '@metadata' => [
                    'statusCode' => 200,
                    'headers' => ['x-amzn-requestid' => 'amzn-req-id-7777'],
                ],
                'stopReason' => 'end_turn',
                'usage' => ['inputTokens' => 10, 'outputTokens' => 15, 'totalTokens' => 25],
                'output' => [
                    'message' => [
                        'role' => 'assistant',
                        'content' => [
                            ['text' => 'Hello from Bedrock!'],
                        ],
                    ],
                ],
            ]);

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);

        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');
        $response = $router->generateContent([AiMessage::user('Hi')], [], null, $context);

        $this->assertEquals('Hello from Bedrock!', $response->text);
        $this->assertEquals('bedrock', $response->provider);
        $this->assertEquals('apac.amazon.nova-lite-v1:0', $response->model);

        // Assert response_id persisted from x-amzn-requestid header
        $call = AiProviderCall::where('business_id', $business->id)->firstOrFail();
        $this->assertEquals('amzn-req-id-7777', $call->response_id);
    }

    /** Test B & I & J & K & L: Managed tool call round-trip through Bedrock and toolUseId preservation & metering without cost. */
    public function test_managed_tool_call_loop_and_metering_with_bedrock(): void
    {
        $business = Business::create(['name' => 'Managed Tool Biz', 'slug' => 'managed-tool-' . uniqid(), 'phone' => '+923002222222', 'currency' => 'PKR']);
        $fakeTool = new FakeSearchTool();
        $registry = new AiToolRegistry();
        $registry->register($fakeTool);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->exactly(2))
            ->method('converse')
            ->willReturnOnConsecutiveCalls(
                [
                    '@metadata' => ['statusCode' => 200],
                    'stopReason' => 'tool_use',
                    'usage' => ['inputTokens' => 20, 'outputTokens' => 10, 'totalTokens' => 30],
                    'output' => [
                        'message' => [
                            'role' => 'assistant',
                            'content' => [
                                [
                                    'toolUse' => [
                                        'toolUseId' => 'tool_use_exact_999',
                                        'name' => 'Fake_Search',
                                        'input' => ['query' => 'biryani'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    '@metadata' => ['statusCode' => 200],
                    'stopReason' => 'end_turn',
                    'usage' => ['inputTokens' => 35, 'outputTokens' => 20, 'totalTokens' => 55],
                    'output' => [
                        'message' => [
                            'role' => 'assistant',
                            'content' => [
                                ['text' => 'Found biryani in catalog!'],
                            ],
                        ],
                    ],
                ]
            );

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);
        $runtime = new AgentRuntime($router, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Find biryani',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0')
        );

        $this->assertEquals('Found biryani in catalog!', $result['reply']);
        $this->assertEquals('bedrock', $result['provider']);

        // Assert provider calls recorded in DB
        $calls = AiProviderCall::where('business_id', $business->id)->get();
        $this->assertCount(2, $calls);
        $firstCall = $calls->first();
        $this->assertEquals('bedrock', $firstCall->provider);
        $this->assertEquals('converse', $firstCall->call_type);
        $this->assertEquals(20, $firstCall->input_tokens);
        $this->assertEquals(10, $firstCall->output_tokens);
        $this->assertEquals(30, $firstCall->total_tokens);
        $this->assertEquals('unresolved', $firstCall->cost_status);
        $this->assertStringContainsString('Bedrock pricing is not enabled in Phase 2.', $firstCall->pricing_error);
    }

    /** Test C: Parallel Bedrock toolUse IDs preserve correlation and order. */
    public function test_parallel_bedrock_tool_use_ids_preservation(): void
    {
        $business = Business::create(['name' => 'Parallel Bedrock Biz', 'slug' => 'par-bedrock-' . uniqid(), 'phone' => '+923003333333', 'currency' => 'PKR']);
        $fakeTool = new FakeSearchTool();
        $registry = new AiToolRegistry();
        $registry->register($fakeTool);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->exactly(2))
            ->method('converse')
            ->willReturnCallback(function (array $params) {
                if (count($params['messages']) === 1) {
                    return [
                        '@metadata' => ['statusCode' => 200],
                        'stopReason' => 'tool_use',
                        'usage' => ['inputTokens' => 30, 'outputTokens' => 20, 'totalTokens' => 50],
                        'output' => [
                            'message' => [
                                'role' => 'assistant',
                                'content' => [
                                    [
                                        'toolUse' => [
                                            'toolUseId' => 'tool_use_alpha',
                                            'name' => 'Fake_Search',
                                            'input' => ['query' => 'item_a'],
                                        ],
                                    ],
                                    [
                                        'toolUse' => [
                                            'toolUseId' => 'tool_use_beta',
                                            'name' => 'Fake_Search',
                                            'input' => ['query' => 'item_b'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }

                // Verify toolResult turn contains exact matching toolUseIds in order
                $toolMsg = $params['messages'][2] ?? [];
                $this->assertEquals('user', $toolMsg['role']);
                $content = $toolMsg['content'];
                $this->assertCount(2, $content);
                $this->assertEquals('tool_use_alpha', $content[0]['toolResult']['toolUseId']);
                $this->assertEquals('tool_use_beta', $content[1]['toolResult']['toolUseId']);

                return [
                    '@metadata' => ['statusCode' => 200],
                    'stopReason' => 'end_turn',
                    'usage' => ['inputTokens' => 40, 'outputTokens' => 15, 'totalTokens' => 55],
                    'output' => [
                        'message' => [
                            'role' => 'assistant',
                            'content' => [
                                ['text' => 'Both items found!'],
                            ],
                        ],
                    ],
                ];
            });

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);
        $runtime = new AgentRuntime($router, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Find both items',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0')
        );

        $this->assertEquals('Both items found!', $result['reply']);
    }

    /** Test D & E: BYOK text routes ONLY to Gemini, and Managed Voice routes to platform Gemini. */
    public function test_byok_text_and_managed_voice_routing(): void
    {
        $business = Business::create(['name' => 'BYOK Biz', 'slug' => 'byok-biz-' . uniqid(), 'phone' => '+923004444444', 'currency' => 'PKR']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'Gemini response'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->never())->method('converse');

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_platform_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);

        // Case 1: BYOK mode -> Gemini
        $byokContext = new AiProviderCallContext($business->id, null, null, 'business_api', 1, null, 'gemini-3.6-flash');

        // Mock credential resolver for BYOK business
        $resolverMock = $this->createMock(BusinessAiCredentialResolver::class);
        $resolverMock->method('resolve')->willReturn('restaurant_byok_key_999');
        $this->app->instance(BusinessAiCredentialResolver::class, $resolverMock);

        $response1 = $router->generateContent([AiMessage::user('Hello BYOK')], [], null, $byokContext);
        $this->assertEquals('Gemini response', $response1->text);
        $this->assertEquals('gemini', $response1->provider);

        // Case 2: Managed Mode + Audio -> Gemini
        $managedAudioContext = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0', 'gemini-3.6-flash');
        $audioMessage = new AiMessage('user', [
            AiMessagePart::audio('audio/ogg', base64_encode('fake_audio')),
            AiMessagePart::text('Listen to audio'),
        ]);

        $response2 = $router->generateContent([$audioMessage], [], null, $managedAudioContext);
        $this->assertEquals('Gemini response', $response2->text);
        $this->assertEquals('gemini', $response2->provider);

        Http::assertSentCount(2);
    }

    public function test_image_serialization_uses_bedrock_image_block(): void
    {
        $client = new BedrockLlmClient;
        $translate = new \ReflectionMethod($client, 'translateMessagesToBedrockConverse');
        $messages = $translate->invoke($client, [AiMessage::user([
            AiMessagePart::image('image/jpeg', base64_encode('image bytes')),
            AiMessagePart::text('Inspect this image'),
        ])]);

        $this->assertSame('jpeg', $messages[0]['content'][0]['image']['format']);
        $this->assertSame('image bytes', $messages[0]['content'][0]['image']['source']['bytes']);
        $this->assertSame('Inspect this image', $messages[0]['content'][1]['text']);
    }

    /** Test end-to-end: Managed Audio uses transitionalVoiceModel (Gemini) and NEVER receives Bedrock model ID. */
    public function test_end_to_end_managed_voice_never_contains_bedrock_model_id(): void
    {
        $business = Business::create(['name' => 'Voice Biz', 'slug' => 'voice-biz-' . uniqid(), 'phone' => '+923009998877', 'currency' => 'PKR']);
        $selectedModel = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-3.6-flash',
            'display_name' => 'Gemini 3.6 Flash',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
        ]);
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'selected_model_id' => $selectedModel->id,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => 'Voice transcribed']]]],
                ],
            ], 200),
        ]);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->never())->method('converse');

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('testing_platform_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);

        $policyResolver = new BusinessAiRuntimePolicyResolver(new AiPricingVersionResolver());
        $selection = $policyResolver->resolve($business);

        $audioMessage = new AiMessage('user', [
            AiMessagePart::audio('audio/ogg', base64_encode('fake_audio')),
            AiMessagePart::text('Audio note'),
        ]);

        $context = new AiProviderCallContext(
            $business->id,
            null,
            null,
            $selection->providerMode,
            1,
            null,
            $selection->requestedModel,
            $selection->transitionalVoiceModel
        );

        $response = $router->generateContent([$audioMessage], [], null, $context);

        $this->assertEquals('Voice transcribed', $response->text);
        $this->assertEquals('gemini', $response->provider);

        // Verify request URL was sent to Gemini with gemini-3.6-flash, NEVER apac.amazon.nova-lite-v1:0
        Http::assertSent(function ($request) {
            $url = $request->url();
            return str_contains($url, '/models/gemini-3.6-flash:generateContent')
                && !str_contains($url, 'nova-lite');
        });
    }

    /** Test F: Managed Bedrock failure does NOT call Gemini (fails closed). */
    public function test_managed_bedrock_failure_does_not_call_gemini(): void
    {
        $business = Business::create(['name' => 'Bedrock Fail Biz', 'slug' => 'bedrock-fail-' . uniqid(), 'phone' => '+923005555555', 'currency' => 'PKR']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => 'Should not be called'], 500),
        ]);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->once())
            ->method('converse')
            ->willThrowException(new \RuntimeException('Bedrock throttling exception'));

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_platform_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);

        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bedrock API request failed');

        try {
            $router->generateContent([AiMessage::user('Fail test')], [], null, $context);
        } finally {
            // Explicitly assert Gemini HTTP endpoint was NEVER called
            Http::assertNothingSent();
        }
    }

    /** Test G: Missing or invalid BYOK key does NOT route to Bedrock. */
    public function test_missing_byok_key_does_not_route_to_bedrock(): void
    {
        $business = Business::create(['name' => 'No Key Biz', 'slug' => 'nokey-biz-' . uniqid(), 'phone' => '+923006666666', 'currency' => 'PKR']);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->never())->method('converse');

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_platform_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);

        $byokContext = new AiProviderCallContext($business->id, null, null, 'business_api', 1, null, 'gemini-3.6-flash');

        // Mock credential resolver to throw BusinessApiCredentialRequiredException
        $resolverMock = $this->createMock(BusinessAiCredentialResolver::class);
        $resolverMock->method('resolve')->willThrowException(new BusinessApiCredentialRequiredException());
        $this->app->instance(BusinessAiCredentialResolver::class, $resolverMock);

        $this->expectException(BusinessApiCredentialRequiredException::class);
        $router->generateContent([AiMessage::user('Test')], [], null, $byokContext);
    }

    /** Test H: BusinessAiRuntimePolicyResolver mode-aware model selection. */
    public function test_policy_resolver_model_selection(): void
    {
        $businessManaged = Business::create(['name' => 'Biz Managed Policy', 'slug' => 'pol-man-' . uniqid(), 'phone' => '+923007777777', 'currency' => 'PKR']);
        BusinessAiSetting::create([
            'business_id' => $businessManaged->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
        ]);

        $businessByok = Business::create(['name' => 'Biz BYOK Policy', 'slug' => 'pol-byok-' . uniqid(), 'phone' => '+923008888888', 'currency' => 'PKR']);
        BusinessAiSetting::create([
            'business_id' => $businessByok->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
        ]);

        Config::set('ai.bedrock.managed_model', 'apac.amazon.nova-lite-v1:0');
        $pricingResolver = new AiPricingVersionResolver();
        $policyResolver = new BusinessAiRuntimePolicyResolver($pricingResolver);

        $selectionManaged = $policyResolver->resolve($businessManaged);
        $this->assertEquals('managed', $selectionManaged->providerMode);
        $this->assertEquals('apac.amazon.nova-lite-v1:0', $selectionManaged->requestedModel);
        $this->assertEquals('bedrock', $selectionManaged->runtimeProvider);
        $this->assertNotEmpty($selectionManaged->transitionalVoiceModel);

        $selectionByok = $policyResolver->resolve($businessByok);
        $this->assertEquals('business_api', $selectionByok->providerMode);
        $this->assertNotEmpty($selectionByok->requestedModel);
        $this->assertEquals('gemini', $selectionByok->runtimeProvider);
    }

    /** Test: Bedrock finalization exception propagates without double finalization. */
    public function test_bedrock_finalization_exception_propagates_without_double_finalization(): void
    {
        $business = Business::create(['name' => 'Finalize Error Biz', 'slug' => 'fin-err-' . uniqid(), 'phone' => '+923009990011', 'currency' => 'PKR']);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->once())
            ->method('converse')
            ->willReturn([
                '@metadata' => ['statusCode' => 200],
                'stopReason' => 'end_turn',
                'output' => [
                    'message' => [
                        'role' => 'assistant',
                        'content' => [['text' => 'Finalize test']],
                    ],
                ],
            ]);

        $preparedCall = AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'bedrock',
            'call_type' => 'converse',
            'provider_mode' => 'managed',
            'requested_model' => 'apac.amazon.nova-lite-v1:0',
            'status' => 'prepared',
            'metering_state' => 'prepared',
            'cost_status' => 'unresolved',
            'financial_status' => 'pending',
            'started_at' => now(),
        ]);

        $mockRecorder = $this->createMock(BedrockProviderCallRecorder::class);
        $mockRecorder->expects($this->once())
            ->method('prepare')
            ->willReturn($preparedCall);

        $mockRecorder->expects($this->once())
            ->method('finalize')
            ->willThrowException(new AiProviderAttemptFinalizationException($preparedCall->id, new \RuntimeException('Database lock timeout')));

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient, providerCallRecorder: $mockRecorder);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');

        $this->expectException(AiProviderAttemptFinalizationException::class);
        $bedrockClient->generateContent([AiMessage::user('Test')], [], null, $context);
    }

    /** Test: Bedrock fails safely when toolUse response is missing toolUseId. */
    public function test_bedrock_fails_safely_when_tool_use_id_is_missing(): void
    {
        $business = Business::create(['name' => 'Missing ToolUseId Biz', 'slug' => 'missing-id-' . uniqid(), 'phone' => '+923009990022', 'currency' => 'PKR']);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->once())
            ->method('converse')
            ->willReturn([
                '@metadata' => ['statusCode' => 200],
                'stopReason' => 'tool_use',
                'output' => [
                    'message' => [
                        'role' => 'assistant',
                        'content' => [
                            [
                                'toolUse' => [
                                    'name' => 'Fake_Search',
                                    'input' => ['query' => 'biryani'],
                                    // toolUseId missing!
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bedrock toolUse response is missing required toolUseId.');

        $bedrockClient->generateContent([AiMessage::user('Test')], [], null, $context);
    }

    /** Test A-J: Unit test BedrockLlmClient::normalizeJsonSchema covering all JSON Schema type conversions and invariants. */
    public function test_bedrock_schema_normalization_unit_and_invariants(): void
    {
        $client = new BedrockLlmClient();

        $inputSchema = [
            'type' => 'OBJECT',
            'description' => 'ROOT OBJECT DESCRIPTION',
            'properties' => [
                'query' => [
                    'type' => 'STRING',
                    'description' => 'SEARCH QUERY',
                ],
                'quantity' => [
                    'type' => 'INTEGER',
                ],
                'price' => [
                    'type' => 'NUMBER',
                ],
                'is_active' => [
                    'type' => 'BOOLEAN',
                ],
                'nullable_field' => [
                    'type' => 'NULL',
                ],
                'multi_type' => [
                    'type' => ['STRING', 'NULL'],
                ],
                'mode' => [
                    'type' => 'STRING',
                    'enum' => ['FAST_SEARCH', 'DEEP_SEARCH'],
                ],
                'addons' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => ['type' => 'STRING'],
                            'qty' => ['type' => 'INTEGER'],
                        ],
                    ],
                ],
                'already_lowercase' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                    ],
                ],
            ],
            'required' => ['query'],
        ];

        $normalized = $client->normalizeJsonSchema($inputSchema);

        $this->assertEquals('object', $normalized['type']);
        $this->assertEquals('ROOT OBJECT DESCRIPTION', $normalized['description']);
        $this->assertEquals('string', $normalized['properties']['query']['type']);
        $this->assertEquals('SEARCH QUERY', $normalized['properties']['query']['description']);
        $this->assertEquals('integer', $normalized['properties']['quantity']['type']);
        $this->assertEquals('number', $normalized['properties']['price']['type']);
        $this->assertEquals('boolean', $normalized['properties']['is_active']['type']);
        $this->assertEquals('null', $normalized['properties']['nullable_field']['type']);
        $this->assertEquals(['string', 'null'], $normalized['properties']['multi_type']['type']);
        $this->assertEquals('string', $normalized['properties']['mode']['type']);
        $this->assertEquals(['FAST_SEARCH', 'DEEP_SEARCH'], $normalized['properties']['mode']['enum']);
        $this->assertEquals('array', $normalized['properties']['addons']['type']);
        $this->assertEquals('object', $normalized['properties']['addons']['items']['type']);
        $this->assertEquals('string', $normalized['properties']['addons']['items']['properties']['name']['type']);
        $this->assertEquals('integer', $normalized['properties']['addons']['items']['properties']['qty']['type']);
        $this->assertEquals('object', $normalized['properties']['already_lowercase']['type']);
        $this->assertEquals('string', $normalized['properties']['already_lowercase']['properties']['name']['type']);
    }

    /** Test: Exact failure regression - Bedrock Converse call receives normalized lowercase JSON Schema. */
    public function test_exact_failure_regression_bedrock_converse_receives_lowercase_json_schema(): void
    {
        $business = Business::create(['name' => 'Schema Normalization Biz', 'slug' => 'norm-biz-' . uniqid(), 'phone' => '+923009990033', 'currency' => 'PKR']);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->once())
            ->method('converse')
            ->with($this->callback(function (array $params) {
                $toolConfig = $params['toolConfig'] ?? [];
                $tools = $toolConfig['tools'] ?? [];
                $inputSchema = $tools[0]['toolSpec']['inputSchema']['json'] ?? [];

                return $inputSchema['type'] === 'object'
                    && ($inputSchema['properties']['query']['type'] ?? null) === 'string'
                    && ($inputSchema['properties']['query']['description'] ?? null) === 'SEARCH QUERY'
                    && ($inputSchema['properties']['status']['enum'] ?? null) === ['ACTIVE', 'INACTIVE'];
            }))
            ->willReturn([
                '@metadata' => ['statusCode' => 200],
                'stopReason' => 'end_turn',
                'output' => [
                    'message' => [
                        'role' => 'assistant',
                        'content' => [['text' => 'Schema test passed']],
                    ],
                ],
            ]);

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');

        $toolDefinition = new \App\Domain\AI\DTOs\AiToolDefinition(
            name: 'Uppercase_Schema_Tool',
            description: 'Tool with Gemini uppercase schema',
            inputSchema: [
                'type' => 'OBJECT',
                'properties' => [
                    'query' => [
                        'type' => 'STRING',
                        'description' => 'SEARCH QUERY',
                    ],
                    'status' => [
                        'type' => 'STRING',
                        'enum' => ['ACTIVE', 'INACTIVE'],
                    ],
                ],
            ]
        );

        $response = $bedrockClient->generateContent([AiMessage::user('Test')], [$toolDefinition], null, $context);
        $this->assertEquals('Schema test passed', $response->text);
    }

    /** Test: Real OrderPilot tools in AiToolRegistry normalize without uppercase JSON Schema type values. */
    public function test_real_orderpilot_tools_serialize_without_uppercase_json_schema_type_values(): void
    {
        $client = new BedrockLlmClient();
        $tools = [
            new \App\Domain\AI\Tools\SearchCatalogTool($this->createMock(\App\Domain\Restaurant\Services\CatalogSearchService::class)),
            new \App\Domain\AI\Tools\AddToCartTool($this->createMock(\App\Domain\Restaurant\Services\RestaurantCartService::class)),
        ];

        foreach ($tools as $tool) {
            $def = new \App\Domain\AI\DTOs\AiToolDefinition(
                name: $tool->getName(),
                description: $tool->getDescription(),
                inputSchema: $tool->getParameters(),
            );
            $normalizedSchema = $client->normalizeJsonSchema($def->inputSchema);

            $this->assertNoUppercaseTypeValues($normalizedSchema, $tool->getName());
        }
    }

    private function assertNoUppercaseTypeValues(array $schema, string $toolName): void
    {
        $uppercaseTypes = ['OBJECT', 'STRING', 'INTEGER', 'ARRAY', 'BOOLEAN', 'NUMBER', 'NULL'];

        foreach ($schema as $key => $value) {
            if ($key === 'type') {
                if (is_string($value)) {
                    $this->assertNotContains($value, $uppercaseTypes, "Tool {$toolName} schema contains uppercase type '{$value}'");
                } elseif (is_array($value)) {
                    foreach ($value as $item) {
                        if (is_string($item)) {
                            $this->assertNotContains($item, $uppercaseTypes, "Tool {$toolName} schema contains uppercase type '{$item}'");
                        }
                    }
                }
            } elseif ($key !== 'enum' && is_array($value)) {
                $this->assertNoUppercaseTypeValues($value, $toolName);
            }
        }
    }

    /** Test: Unit test normalizeBedrockConversation for leading assistant removal, merging, and tool preservation. */
    public function test_bedrock_conversation_sequence_normalization_unit(): void
    {
        $client = new BedrockLlmClient();

        // A. Leading assistant removal
        $inputLeadingAssistant = [
            ['role' => 'assistant', 'content' => [['text' => 'old bot reply']]],
            ['role' => 'user', 'content' => [['text' => 'old customer reply']]],
            ['role' => 'assistant', 'content' => [['text' => 'another bot reply']]],
            ['role' => 'user', 'content' => [['text' => 'hello']]],
        ];

        $normalizedA = $client->normalizeBedrockConversation($inputLeadingAssistant);
        $this->assertEquals('user', $normalizedA[0]['role']);
        $this->assertEquals('old customer reply', $normalizedA[0]['content'][0]['text']);
        $this->assertCount(3, $normalizedA);

        // B & C. Consecutive users merged
        $inputConsecutiveUsers = [
            ['role' => 'user', 'content' => [['text' => 'first']]],
            ['role' => 'user', 'content' => [['text' => 'second']]],
        ];
        $normalizedB = $client->normalizeBedrockConversation($inputConsecutiveUsers);
        $this->assertCount(1, $normalizedB);
        $this->assertEquals('user', $normalizedB[0]['role']);
        $this->assertCount(2, $normalizedB[0]['content']);
        $this->assertEquals('first', $normalizedB[0]['content'][0]['text']);
        $this->assertEquals('second', $normalizedB[0]['content'][1]['text']);

        // D. Consecutive assistants merged
        $inputConsecutiveAssistants = [
            ['role' => 'user', 'content' => [['text' => 'hi']]],
            ['role' => 'assistant', 'content' => [['text' => 'part 1']]],
            ['role' => 'assistant', 'content' => [['text' => 'part 2']]],
        ];
        $normalizedD = $client->normalizeBedrockConversation($inputConsecutiveAssistants);
        $this->assertCount(2, $normalizedD);
        $this->assertEquals('user', $normalizedD[0]['role']);
        $this->assertEquals('assistant', $normalizedD[1]['role']);
        $this->assertCount(2, $normalizedD[1]['content']);

        // E. Tool sequence preserved
        $inputToolSequence = [
            ['role' => 'user', 'content' => [['text' => 'Find biryani']]],
            ['role' => 'assistant', 'content' => [['toolUse' => ['toolUseId' => 'tool_abc', 'name' => 'Search', 'input' => []]]]],
            ['role' => 'user', 'content' => [['toolResult' => ['toolUseId' => 'tool_abc', 'content' => [['json' => ['found' => true]]]]]]],
            ['role' => 'assistant', 'content' => [['text' => 'Here is biryani']]],
        ];
        $normalizedE = $client->normalizeBedrockConversation($inputToolSequence);
        $this->assertCount(4, $normalizedE);
        $this->assertEquals('user', $normalizedE[0]['role']);
        $this->assertEquals('assistant', $normalizedE[1]['role']);
        $this->assertEquals('tool_abc', $normalizedE[1]['content'][0]['toolUse']['toolUseId']);
        $this->assertEquals('user', $normalizedE[2]['role']);
        $this->assertEquals('tool_abc', $normalizedE[2]['content'][0]['toolResult']['toolUseId']);
        $this->assertEquals('assistant', $normalizedE[3]['role']);

        // F. Empty / no-user defense
        $inputNoUser = [
            ['role' => 'assistant', 'content' => [['text' => 'bot only']]],
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bedrock conversation contains no valid user message.');
        $client->normalizeBedrockConversation($inputNoUser);
    }

    /** Test G: Integration test - Truncated history starting with assistant is normalized to user start in real AgentRuntime loop. */
    public function test_bedrock_integration_converts_truncated_history_starting_with_assistant_to_valid_user_start(): void
    {
        $business = Business::create(['name' => 'Truncated History Biz', 'slug' => 'trunc-biz-' . uniqid(), 'phone' => '+923009990044', 'currency' => 'PKR']);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->once())
            ->method('converse')
            ->with($this->callback(function (array $params) {
                $messages = $params['messages'] ?? [];
                $this->assertNotEmpty($messages);
                $this->assertEquals('user', $messages[0]['role']);
                $this->assertEquals('What is on your menu?', $messages[0]['content'][0]['text']);
                $this->assertEquals('assistant', $messages[1]['role']);
                $this->assertEquals('user', $messages[2]['role']);
                $this->assertEquals('Send 1 biryani', $messages[2]['content'][0]['text']);

                return true;
            }))
            ->willReturn([
                '@metadata' => ['statusCode' => 200],
                'stopReason' => 'end_turn',
                'output' => [
                    'message' => [
                        'role' => 'assistant',
                        'content' => [['text' => 'Here is your biryani order request, please confirm.']],
                    ],
                ],
            ]);

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);
        $runtime = new AgentRuntime($router, new AiToolRegistry());

        $truncatedHistory = [
            ['role' => 'assistant', 'text' => 'Welcome to restaurant! How can I help you?'], // Truncated start (leading assistant)
            ['role' => 'user', 'text' => 'What is on your menu?'],
            ['role' => 'assistant', 'text' => 'We have Biryani and Pulao.'],
        ];

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: $truncatedHistory,
            incomingText: 'Send 1 biryani',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0')
        );

        $this->assertEquals('Here is your biryani order request, please confirm.', $result['reply']);
        $this->assertEquals('bedrock', $result['provider']);
    }
}


