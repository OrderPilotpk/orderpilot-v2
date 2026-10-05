<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Clients\ModeAwareAiLlmClient;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\AiResponseSanitizer;
use App\Domain\AI\Services\SystemPromptComposer;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\BusinessInfoTool;
use App\Domain\AI\Tools\SearchKnowledgeTool;
use App\Domain\Knowledge\Services\FaqSearchService;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

use Tests\TestCase;

class BedrockManagedGroundingHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createBedrockClientMock()
    {
        return $this->getMockBuilder(\Aws\BedrockRuntime\BedrockRuntimeClient::class)
            ->disableOriginalConstructor()
            ->addMethods(['converse'])
            ->getMock();
    }

    /** 1A: DeliveryZoneService semantics - default fee set, unlisted area is NOT labelled disabled */
    public function test_delivery_reconciliation_with_default_fee_does_not_label_unlisted_area_disabled(): void
    {
        $business = Business::create([
            'name' => 'Default Fee Biz',
            'slug' => 'def-fee-' . uniqid(),
            'phone' => '+923001110000',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 200,
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'Delivery', 'content' => 'We deliver to Qasimabad and Latifabad.', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $res = $tool->execute(['query' => 'Qasimabad delivery'], ['business_id' => $business->id]);

        $content = $res['results'][0]['content'];
        $this->assertStringContainsString('Default delivery fee for all other areas: PKR 200', $content);
        $this->assertStringNotContainsString('UNSUPPORTED', $content);
        $this->assertStringNotContainsString('DISABLED', $content);
    }

    /** 1B: DeliveryZoneService semantics - keyword alias matches zone */
    public function test_delivery_reconciliation_respects_keyword_alias(): void
    {
        $business = Business::create([
            'name' => 'Keyword Zone Biz',
            'slug' => 'kw-zone-' . uniqid(),
            'phone' => '+923001110001',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100, 'keywords' => ['unit 7', 'unit 8']],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'Delivery', 'content' => 'We deliver to Unit 7.', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $res = $tool->execute(['query' => 'Unit 7 delivery'], ['business_id' => $business->id]);

        $content = $res['results'][0]['content'];
        $this->assertStringContainsString('Latifabad (PKR 100)', $content);
    }

    /** 1C: DeliveryZoneService semantics - no default fee, unlisted area is non-authoritative & unsupported */
    public function test_delivery_reconciliation_without_default_fee_labels_unlisted_areas_unsupported(): void
    {
        $business = Business::create([
            'name' => 'No Default Fee Biz',
            'slug' => 'nodef-fee-' . uniqid(),
            'phone' => '+923001110002',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'Delivery', 'content' => 'We deliver to Qasimabad.', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $res = $tool->execute(['query' => 'Qasimabad delivery'], ['business_id' => $business->id]);

        $content = $res['results'][0]['content'];
        $this->assertStringContainsString('Unlisted areas have NO configured delivery zone and NO default fee', $content);
        $this->assertStringContainsString('NON-AUTHORITATIVE and UNSUPPORTED', $content);
    }

    /** 2: Stale RAG must be deterministically non-authoritative */
    public function test_stale_rag_delivery_coverage_cannot_override_structured_latifabad_only(): void
    {
        $business = Business::create([
            'name' => 'Pizza Maz Staging Test',
            'slug' => 'pizza-maz-' . uniqid(),
            'phone' => '+923001110003',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'FAQ', 'content' => 'Pizza Maz delivers in Qasimabad and Latifabad.', 'score' => 0.95, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $toolRes = $tool->execute(['query' => 'Do you deliver in Qasimabad?'], ['business_id' => $business->id]);

        $toolContent = $toolRes['results'][0]['content'];
        $this->assertStringContainsString('CANONICAL DELIVERY COVERAGE & FEE TRUTH', $toolContent);
        $this->assertStringContainsString('Unlisted areas have NO configured delivery zone', $toolContent);
    }

    /** 3: Reasoning sanitizer block-boundary cases, stray tags, uppercase tags */
    public function test_reasoning_sanitizer_block_boundary_cases(): void
    {
        // A. Split across blocks
        $block1 = "<THINKING>\ninternal part one\n";
        $block2 = "internal part two</THINKING>\nCustomer answer text.";
        $combined = AiResponseSanitizer::sanitize($block1 . $block2);
        $this->assertEquals("Customer answer text.", $combined);
        $this->assertStringNotContainsString('<THINKING>', $combined);
        $this->assertStringNotContainsString('internal part', $combined);

        // B. Stray closing tag
        $strayClose = "Some text </thinking> Customer answer.";
        $cleanStray = AiResponseSanitizer::sanitize($strayClose);
        $this->assertEquals("Customer answer.", $cleanStray);

        // C. Uppercase tags
        $uppercase = "<ANALYSIS>Analyze user</ANALYSIS>Hello customer!";
        $cleanUpper = AiResponseSanitizer::sanitize($uppercase);
        $this->assertEquals("Hello customer!", $cleanUpper);

        // D. Multiline and multiple blocks
        $multi = "<thinking>\nLine 1\nLine 2\n</thinking>\nPart 1\n<thought>Step 2</thought>\nPart 2";
        $cleanMulti = AiResponseSanitizer::sanitize($multi);
        $this->assertEquals("Part 1\n\nPart 2", $cleanMulti);
    }

    /** 4: Provider metering preserved on reasoning-only HTTP 200 response */
    public function test_provider_metering_preserved_when_reasoning_only_response_fails_closed(): void
    {
        $business = Business::create(['name' => 'Metering Biz', 'slug' => 'met-biz-' . uniqid(), 'phone' => '+923001110004', 'currency' => 'PKR']);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->once())
            ->method('converse')
            ->willReturn([
                '@metadata' => [
                    'statusCode' => 200,
                    'headers' => ['x-amzn-requestid' => 'req-metering-999'],
                ],
                'stopReason' => 'end_turn',
                'usage' => ['inputTokens' => 45, 'outputTokens' => 30, 'totalTokens' => 75],
                'output' => [
                    'message' => [
                        'role' => 'assistant',
                        'content' => [
                            ['text' => '<thinking>Internal reasoning only without final text</thinking>'],
                        ],
                    ],
                ],
            ]);

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bedrock returned no usable response text.');

        try {
            $bedrockClient->generateContent([AiMessage::user('Test query')], [], null, $context);
        } finally {
            // Assert that despite the runtime exception, the provider call DB record was successfully saved with STATUS_SUCCESS and token usage
            $call = AiProviderCall::where('business_id', $business->id)->first();
            $this->assertNotNull($call);
            $this->assertEquals('bedrock', $call->provider);
            $this->assertEquals(200, $call->http_status);
            $this->assertEquals('success', $call->status);
            $this->assertEquals('finalized', $call->metering_state);
            $this->assertEquals(45, $call->input_tokens);
            $this->assertEquals(30, $call->output_tokens);
            $this->assertEquals(75, $call->total_tokens);
            $this->assertEquals('req-metering-999', $call->response_id);
        }
    }

    /** 5: BYOK Gemini behavior remains intact and identical */
    public function test_byok_gemini_behavior_remains_intact(): void
    {
        $business = Business::create(['name' => 'BYOK Integrity Biz', 'slug' => 'byok-int-' . uniqid(), 'phone' => '+923001110005', 'currency' => 'PKR']);
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'api_key' => 'test_byok_key_123',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'Hello from BYOK Gemini!'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $resolverMock = $this->createMock(\App\Domain\AI\Runtime\BusinessAiCredentialResolver::class);
        $resolverMock->method('resolve')->willReturn('test_byok_key_123');
        $this->app->instance(\App\Domain\AI\Runtime\BusinessAiCredentialResolver::class, $resolverMock);

        $geminiClient = new GeminiLlmClient('test_byok_key_123', credentialResolver: $resolverMock);
        $context = new AiProviderCallContext($business->id, null, null, 'business_api', 1, null, 'gemini-3.6-flash');

        $response = $geminiClient->generateContent([AiMessage::user('Hi')], [], null, $context);

        $this->assertEquals('Hello from BYOK Gemini!', $response->text);
        $this->assertEquals('gemini', $response->provider);
        $this->assertEquals('gemini-3.6-flash', $response->model);
    }

    /** 6A: Structured delivery fee wins over conflicting RAG */
    public function test_structured_delivery_fee_wins_over_conflicting_rag(): void
    {
        $business = Business::create([
            'name' => 'Fee Winner Biz',
            'slug' => 'fee-win-' . uniqid(),
            'phone' => '+923001110006',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150,
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'Old FAQ', 'content' => 'Delivery fee is 50 PKR.', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $res = $tool->execute(['query' => 'delivery fee'], ['business_id' => $business->id]);

        $content = $res['results'][0]['content'];
        $this->assertStringContainsString('CANONICAL DELIVERY FEE OVERRIDE', $content);
        $this->assertStringContainsString('Configured base delivery fee is PKR 150', $content);
    }

    /** 6B: No invented ETA when Business_Info has no ETA */
    public function test_no_invented_eta_in_business_info_contract(): void
    {
        $tool = new BusinessInfoTool();
        $this->assertStringContainsString('NOTE: Business_Info provides delivery coverage and fees only; it does NOT provide delivery duration or ETA estimates.', $tool->getDescription());
    }

    /** 6C: Managed Nova tool runtime behavior after sanitization */
    public function test_managed_nova_tool_runtime_behavior_after_sanitization(): void
    {
        $business = Business::create(['name' => 'Nova Runtime Biz', 'slug' => 'nova-rt-' . uniqid(), 'phone' => '+923001110007', 'currency' => 'PKR']);

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->once())
            ->method('converse')
            ->willReturn([
                '@metadata' => ['statusCode' => 200],
                'stopReason' => 'end_turn',
                'output' => [
                    'message' => [
                        'role' => 'assistant',
                        'content' => [
                            ['text' => "<thinking>Synthesizing response for customer</thinking>\nOur delivery area is Latifabad."],
                        ],
                    ],
                ],
            ]);

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);
        $registry = new AiToolRegistry();

        $runtime = new AgentRuntime($router, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'What is your delivery area?',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0')
        );

        $this->assertEquals('Our delivery area is Latifabad.', $result['reply']);
        $this->assertStringNotContainsString('<thinking>', $result['reply']);
        $this->assertEquals('bedrock', $result['provider']);
    }

    /** 6D: Titan provider/model/dimension guarantees remain 1024 for Managed */
    public function test_titan_embedding_managed_guarantees_remain_1024(): void
    {
        $business = Business::create(['name' => 'Titan Guarantee Biz', 'slug' => 'titan-g-' . uniqid(), 'phone' => '+923001110008', 'currency' => 'PKR']);
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'bedrock',
            'provider_mode' => 'managed',
        ]);

        $resolver = new \App\Domain\AI\Runtime\BusinessEmbeddingSpecResolver();
        $spec = $resolver->resolveSpec($business->id);

        $this->assertEquals('bedrock', $spec['provider']);
        $this->assertEquals('amazon.titan-embed-text-v2:0', $spec['model']);
        $this->assertEquals(1024, $spec['dimension']);
    }
}
