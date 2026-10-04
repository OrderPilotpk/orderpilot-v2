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
}
