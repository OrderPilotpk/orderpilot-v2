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

    /** 1A: DeliveryZoneService semantics - default fee set, complete canonical_delivery payload */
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
        $this->assertStringNotContainsString('UNSUPPORTED', $content);
        $this->assertStringNotContainsString('DISABLED', $content);
        $this->assertNotNull($res['canonical_delivery']);
        $this->assertEquals(200, $res['canonical_delivery']['default_fee']);
        $this->assertTrue($res['canonical_delivery']['has_configured_zones']);
        $this->assertEquals('Latifabad', $res['canonical_delivery']['configured_zones'][0]['name']);
        $this->assertEquals(100, $res['canonical_delivery']['configured_zones'][0]['fee']);
    }

    /** 1B: DeliveryZoneService semantics - explicit area parameter matches zone in complete payload */
    public function test_delivery_reconciliation_respects_explicit_area_parameter(): void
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
        $res = $tool->execute(['query' => 'Unit 7 delivery', 'area' => 'Unit 7'], ['business_id' => $business->id]);

        $this->assertNotNull($res['canonical_delivery']);
        $this->assertEquals(['unit 7', 'unit 8'], $res['canonical_delivery']['configured_zones'][0]['keywords']);
        $this->assertEquals('Unit 7', $res['canonical_delivery']['queried_area']);
        $this->assertEquals('zone_match', $res['canonical_delivery']['queried_area_quote']['status']);
        $this->assertEquals('Latifabad', $res['canonical_delivery']['queried_area_quote']['matched_zone_name']);
        $this->assertEquals(100, $res['canonical_delivery']['queried_area_quote']['fee']);
    }

    /** 1C: Raw query string MUST NOT infer queried_area_quote */
    public function test_query_does_not_infer_area_quote_from_natural_language_string(): void
    {
        $business = Business::create([
            'name' => 'Multi Area Query Biz',
            'slug' => 'multi-query-' . uniqid(),
            'phone' => '+923001110099',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $res = $tool->execute(['query' => 'Do you deliver in Latifabad or Qasimabad?'], ['business_id' => $business->id]);

        $this->assertNotNull($res['canonical_delivery']);
        $this->assertNull($res['canonical_delivery']['queried_area']);
        $this->assertNull($res['canonical_delivery']['queried_area_quote']);
    }

    /** 1D: DeliveryZoneService semantics - no default fee, unlisted area is non-authoritative & unsupported */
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
            ['id' => 'c1', 'title' => 'Delivery', 'content' => 'Pizza Maz delivers in Qasimabad and Latifabad.', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $res = $tool->execute(['query' => 'Qasimabad delivery'], ['business_id' => $business->id]);

        $content = $res['results'][0]['content'];
        $this->assertStringNotContainsString('Qasimabad', $content); // Deterministically sanitized!
        $this->assertStringContainsString('Latifabad', $content);
        $this->assertNotNull($res['canonical_delivery']);
        $this->assertFalse($res['canonical_delivery']['has_default_fee']);
    }

    /** 1E: Strict ETA extraction must never reintroduce coverage/location text */
    public function test_safe_eta_extraction_does_not_reintroduce_location_text(): void
    {
        $business = Business::create([
            'name' => 'ETA Biz',
            'slug' => 'eta-biz-' . uniqid(),
            'phone' => '+923001110088',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100],
                ],
            ],
        ]);

        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        // Case A: "Delivery takes 30 minutes in Qasimabad."
        $mockVectorA = $this->createMock(VectorSearchService::class);
        $mockVectorA->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'ETA', 'content' => 'Delivery takes 30 minutes in Qasimabad.', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
        ]);
        $toolA = new SearchKnowledgeTool($mockVectorA, $mockFaq);
        $resA = $toolA->execute(['query' => 'delivery time'], ['business_id' => $business->id]);
        $contentA = $resA['results'][0]['content'];
        $this->assertStringContainsString('30 minutes', $contentA);
        $this->assertStringNotContainsString('Qasimabad', $contentA);

        // Case B: "Delivery takes 30-45 minutes. Thermal packaging is used."
        $mockVectorB = $this->createMock(VectorSearchService::class);
        $mockVectorB->method('search')->willReturn([
            ['id' => 'c2', 'title' => 'ETA Packaging', 'content' => 'Delivery takes 30-45 minutes. Thermal packaging is used.', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
        ]);
        $toolB = new SearchKnowledgeTool($mockVectorB, $mockFaq);
        $resB = $toolB->execute(['query' => 'delivery time'], ['business_id' => $business->id]);
        $contentB = $resB['results'][0]['content'];
        $this->assertStringContainsString('30-45 minutes', $contentB);
        $this->assertStringContainsString('Thermal packaging is used', $contentB);
        $this->assertStringNotContainsString('Qasimabad', $contentB);

        // Case C: Multilingual "ڈیلیوری کا وقت قاسم آباد میں 30 منٹ ہے۔"
        $mockVectorC = $this->createMock(VectorSearchService::class);
        $mockVectorC->method('search')->willReturn([
            ['id' => 'c3', 'title' => 'Urdu ETA', 'content' => 'ڈیلیوری کا وقت قاسم آباد میں 30 منٹ ہے۔', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
        ]);
        $toolC = new SearchKnowledgeTool($mockVectorC, $mockFaq);
        $resC = $toolC->execute(['query' => 'delivery time'], ['business_id' => $business->id]);
        $contentC = $resC['results'][0]['content'];
        $this->assertStringContainsString('30 منٹ', $contentC);
        $this->assertStringNotContainsString('قاسم آباد', $contentC);
    }

    /** 1F: Null zone-fee summary semantics (3 cases) */
    public function test_null_zone_fee_summary_semantics_three_cases(): void
    {
        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);
        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);

        // Case 1: zone fee = 100, default fee = 150
        $biz1 = Business::create([
            'name' => 'Biz 1',
            'slug' => 'b1-' . uniqid(),
            'phone' => '+923001110077',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150,
                'delivery_zones' => [['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100]],
            ],
        ]);
        $res1 = $tool->execute(['query' => 'delivery'], ['business_id' => $biz1->id]);
        $this->assertStringContainsString('Latifabad (Fee: PKR 100)', $res1['canonical_delivery']['summary']);
        $this->assertEquals('PKR 100', $res1['canonical_delivery']['configured_zones'][0]['fee_display']);

        // Case 2: zone fee = null, default fee = 150
        $biz2 = Business::create([
            'name' => 'Biz 2',
            'slug' => 'b2-' . uniqid(),
            'phone' => '+923001110076',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150,
                'delivery_zones' => [['id' => 'z1', 'name' => 'Latifabad']],
            ],
        ]);
        $res2 = $tool->execute(['query' => 'delivery'], ['business_id' => $biz2->id]);
        $this->assertEquals('Uses default fee: PKR 150', $res2['canonical_delivery']['configured_zones'][0]['fee_display']);
        $this->assertStringContainsString('Latifabad (Fee: Uses default fee: PKR 150)', $res2['canonical_delivery']['summary']);

        // Case 3: zone fee = null, default fee = null
        $biz3 = Business::create([
            'name' => 'Biz 3',
            'slug' => 'b3-' . uniqid(),
            'phone' => '+923001110075',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_zones' => [['id' => 'z1', 'name' => 'Latifabad']],
            ],
        ]);
        $res3 = $tool->execute(['query' => 'delivery'], ['business_id' => $biz3->id]);
        $this->assertEquals('Fee not configured', $res3['canonical_delivery']['configured_zones'][0]['fee_display']);
        $this->assertStringContainsString('Latifabad (Fee: Fee not configured)', $res3['canonical_delivery']['summary']);
    }

    /** 1G: Tool description and precedence directive authority boundary clarity */
    public function test_tool_description_and_precedence_directive_clarity(): void
    {
        $mockVector = $this->createMock(VectorSearchService::class);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);

        $this->assertStringContainsString('canonical ONLY through structured backend configuration', $tool->getDescription());

        $business = Business::create(['name' => 'Desc Biz', 'slug' => 'desc-' . uniqid(), 'phone' => '+923001110074', 'currency' => 'PKR']);
        $mockVector->method('search')->willReturn([]);
        $mockFaq->method('search')->willReturn([]);
        $res = $tool->execute(['query' => 'test'], ['business_id' => $business->id]);

        $this->assertStringContainsString('delivery coverage', $res['precedence_directive']);
    }

    /** 1H: Delivery sanitizer avoids false positives for non-delivery areas, costs, services, and charges */
    public function test_delivery_sanitizer_avoids_false_positives_for_non_delivery_knowledge(): void
    {
        $business = Business::create([
            'name' => 'False Positive Test Biz',
            'slug' => 'fp-biz-' . uniqid(),
            'phone' => '+923001110090',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150,
                'delivery_zones' => [['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100]],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'Kids Area', 'content' => 'Kids area is available upstairs.', 'score' => 0.9, 'origin' => 'knowledge_chunk'],
            ['id' => 'c2', 'title' => 'Catering', 'content' => 'Catering cost is 500 PKR.', 'score' => 0.88, 'origin' => 'knowledge_chunk'],
            ['id' => 'c3', 'title' => 'Events', 'content' => 'Private event service charges are available on request.', 'score' => 0.85, 'origin' => 'knowledge_chunk'],
            ['id' => 'c4', 'title' => 'Urdu Catering', 'content' => 'ہم کیٹرنگ سروس فراہم کرتے ہیں۔', 'score' => 0.82, 'origin' => 'knowledge_chunk'],
            ['id' => 'c5', 'title' => 'Delivery Claim', 'content' => 'Delivery fee is 50 PKR. We deliver in Qasimabad.', 'score' => 0.80, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $res = $tool->execute(['query' => 'services and areas'], ['business_id' => $business->id]);

        $r1 = $res['results'][0]['content'];
        $r2 = $res['results'][1]['content'];
        $r3 = $res['results'][2]['content'];
        $r4 = $res['results'][3]['content'];
        $r5 = $res['results'][4]['content'];

        // Assert non-delivery statements are preserved 100%
        $this->assertStringContainsString('Kids area is available upstairs', $r1);
        $this->assertStringContainsString('Catering cost is 500 PKR', $r2);
        $this->assertStringContainsString('Private event service charges are available on request', $r3);
        $this->assertStringContainsString('ہم کیٹرنگ سروس فراہم کرتے ہیں۔', $r4);

        // Assert actual delivery claims are still redacted
        $this->assertStringNotContainsString('50 PKR', $r5);
        $this->assertStringNotContainsString('Qasimabad', $r5);
    }

    /** 2: Stale RAG fee sanitization and safe knowledge preservation */
    public function test_stale_rag_delivery_fee_sanitized_and_safe_knowledge_preserved(): void
    {
        $business = Business::create([
            'name' => 'Fee Redaction Biz',
            'slug' => 'fee-red-' . uniqid(),
            'phone' => '+923001110003',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150,
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'FAQ', 'content' => 'Delivery fee is 50 PKR. We use thermal bags to keep food hot.', 'score' => 0.95, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $res = $tool->execute(['query' => 'delivery fee'], ['business_id' => $business->id]);

        $content = $res['results'][0]['content'];
        $this->assertStringNotContainsString('50 PKR', $content);
        $this->assertStringContainsString('We use thermal bags to keep food hot', $content);
        $this->assertEquals(150, $res['canonical_delivery']['default_fee']);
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

    /** 4: Provider metering preserved on reasoning-only HTTP 200 response without "Bedrock API request failed" prefix */
    public function test_provider_metering_preserved_and_application_exception_is_not_prefixed_as_aws_failure(): void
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

        try {
            $bedrockClient->generateContent([AiMessage::user('Test query')], [], null, $context);
            $this->fail('Expected RuntimeException on reasoning-only response');
        } catch (\RuntimeException $e) {
            $this->assertEquals('Bedrock returned no usable response text.', $e->getMessage());
            $this->assertStringNotContainsString('Bedrock API request failed', $e->getMessage());
        }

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

    /** 6: Managed Nova multi-turn tool-loop runtime test inspecting ACTUAL toolResult sent to Nova */
    public function test_managed_nova_multi_turn_tool_loop_runtime_inspects_actual_tool_result_sent_to_nova(): void
    {
        $business = Business::create([
            'name' => 'Pizza Maz Grounding Runtime',
            'slug' => 'pm-grounding-' . uniqid(),
            'phone' => '+923001110007',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150,
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'FAQ', 'content' => 'Pizza Maz delivers in Qasimabad and Latifabad. Delivery fee is 50 PKR. Thermal insulated packaging used.', 'score' => 0.95, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $searchTool = new SearchKnowledgeTool($mockVector, $mockFaq);

        $registry = new AiToolRegistry();
        $registry->register($searchTool);

        $capturedTurn2ToolResult = null;
        $callCount = 0;

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->exactly(2))
            ->method('converse')
            ->will($this->returnCallback(function ($params) use (&$callCount, &$capturedTurn2ToolResult) {
                $callCount++;
                if ($callCount === 1) {
                    return [
                        '@metadata' => ['statusCode' => 200],
                        'stopReason' => 'tool_use',
                        'usage' => ['inputTokens' => 25, 'outputTokens' => 15, 'totalTokens' => 40],
                        'output' => [
                            'message' => [
                                'role' => 'assistant',
                                'content' => [
                                    ['text' => '<thinking>Searching knowledge base for delivery policy</thinking>'],
                                    [
                                        'toolUse' => [
                                            'toolUseId' => 'tool_search_1',
                                            'name' => 'Search_Knowledge',
                                            'input' => ['query' => 'delivery area and fee'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }

                // Turn 2: Capture exact toolResult sent to Nova
                $messages = $params['messages'] ?? [];
                foreach ($messages as $msg) {
                    if (($msg['role'] ?? '') === 'user') {
                        foreach ($msg['content'] ?? [] as $block) {
                            if (isset($block['toolResult'])) {
                                $capturedTurn2ToolResult = json_encode($block['toolResult']);
                            }
                        }
                    }
                }

                return [
                    '@metadata' => ['statusCode' => 200],
                    'stopReason' => 'end_turn',
                    'usage' => ['inputTokens' => 60, 'outputTokens' => 20, 'totalTokens' => 80],
                    'output' => [
                        'message' => [
                            'role' => 'assistant',
                            'content' => [
                                ['text' => "<thinking>Synthesizing grounded answer</thinking>\nPizza Maz delivers in Latifabad. The delivery fee is PKR 150."],
                            ],
                        ],
                    ],
                ];
            }));

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);

        $runtime = new AgentRuntime($router, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'Do you deliver in Qasimabad and what is the fee?',
            context: ['business_id' => $business->id],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0')
        );

        // Assert payload sent to Nova on Turn 2
        $this->assertNotNull($capturedTurn2ToolResult);
        $this->assertStringNotContainsString('Qasimabad', $capturedTurn2ToolResult);
        $this->assertStringNotContainsString('50 PKR', $capturedTurn2ToolResult);
        $this->assertStringContainsString('canonical_delivery', $capturedTurn2ToolResult);
        $this->assertStringContainsString('Latifabad', $capturedTurn2ToolResult);
        $this->assertStringContainsString('Thermal insulated packaging used', $capturedTurn2ToolResult);

        // Assert final customer reply
        $reply = $result['reply'];
        $this->assertStringNotContainsString('<thinking>', $reply);
        $this->assertStringNotContainsString('Qasimabad', $reply);
        $this->assertStringNotContainsString('50 PKR', $reply);
        $this->assertStringContainsString('Latifabad', $reply);
        $this->assertStringContainsString('150', $reply);
    }

    /** 7: Multilingual safety - Urdu and Sindhi stale coverage text redacted from toolResult context */
    public function test_managed_nova_multi_turn_tool_loop_runtime_multilingual_urdu_sindhi_stale_coverage_redacted(): void
    {
        $business = Business::create([
            'name' => 'Multilingual Biz',
            'slug' => 'multi-biz-' . uniqid(),
            'phone' => '+923001110009',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_fee' => 150,
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            ['id' => 'c1', 'title' => 'Urdu Knowledge', 'content' => 'پیزا ماز قاسم آباد اور لطیف آباد میں ڈیلیوری کرتا ہے۔ ڈیلیوری فیس 50 روپے ہے۔', 'score' => 0.95, 'origin' => 'knowledge_chunk'],
            ['id' => 'c2', 'title' => 'Sindhi Knowledge', 'content' => 'پيزا ماز قاسم آباد ۽ لطيف آباد ۾ ڊليوري ڪري ٿو.', 'score' => 0.90, 'origin' => 'knowledge_chunk'],
        ]);
        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $searchTool = new SearchKnowledgeTool($mockVector, $mockFaq);

        $registry = new AiToolRegistry();
        $registry->register($searchTool);

        $capturedTurn2ToolResult = null;
        $callCount = 0;

        $mockBedrockClient = $this->createBedrockClientMock();
        $mockBedrockClient->expects($this->exactly(2))
            ->method('converse')
            ->will($this->returnCallback(function ($params) use (&$callCount, &$capturedTurn2ToolResult) {
                $callCount++;
                if ($callCount === 1) {
                    return [
                        '@metadata' => ['statusCode' => 200],
                        'stopReason' => 'tool_use',
                        'usage' => ['inputTokens' => 25, 'outputTokens' => 15, 'totalTokens' => 40],
                        'output' => [
                            'message' => [
                                'role' => 'assistant',
                                'content' => [
                                    ['text' => '<thinking>Search knowledge in Urdu</thinking>'],
                                    [
                                        'toolUse' => [
                                            'toolUseId' => 'tool_search_urdu',
                                            'name' => 'Search_Knowledge',
                                            'input' => ['query' => 'ڈیلیوری'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }

                $messages = $params['messages'] ?? [];
                foreach ($messages as $msg) {
                    if (($msg['role'] ?? '') === 'user') {
                        foreach ($msg['content'] ?? [] as $block) {
                            if (isset($block['toolResult'])) {
                                $capturedTurn2ToolResult = json_encode($block['toolResult'], JSON_UNESCAPED_UNICODE);
                            }
                        }
                    }
                }

                return [
                    '@metadata' => ['statusCode' => 200],
                    'stopReason' => 'end_turn',
                    'usage' => ['inputTokens' => 60, 'outputTokens' => 20, 'totalTokens' => 80],
                    'output' => [
                        'message' => [
                            'role' => 'assistant',
                            'content' => [
                                ['text' => "ہم صرف لطیف آباد میں ڈیلیوری کرتے ہیں۔"],
                            ],
                        ],
                    ],
                ];
            }));

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $geminiClient = new GeminiLlmClient('dummy_key');
        $router = new ModeAwareAiLlmClient($bedrockClient, $geminiClient);

        $runtime = new AgentRuntime($router, $registry);

        $result = $runtime->run(
            systemInstruction: 'Assistant',
            history: [],
            incomingText: 'کیا آپ قاسم آباد میں ڈیلیوری کرتے ہیں؟',
            context: ['business_id' => $business->id, 'target_language' => 'urdu'],
            meteringContext: new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0')
        );

        // Assert toolResult payload sent to Nova does NOT contain Urdu/Sindhi Qasimabad
        $this->assertNotNull($capturedTurn2ToolResult);
        $this->assertStringNotContainsString('قاسم آباد', $capturedTurn2ToolResult);
        $this->assertStringNotContainsString('50 روپے', $capturedTurn2ToolResult);
        $this->assertStringNotContainsString('50 PKR', $capturedTurn2ToolResult);
        $this->assertStringContainsString('canonical_delivery', $capturedTurn2ToolResult);
        $this->assertStringContainsString('Latifabad', $capturedTurn2ToolResult);
    }

    /** 8: Titan managed embedding spec resolver contract assertion */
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
