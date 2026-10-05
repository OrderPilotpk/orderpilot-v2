<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Clients\ModeAwareAiLlmClient;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\AiResponseSanitizer;
use App\Domain\AI\Services\SystemPromptComposer;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\BusinessInfoTool;
use App\Domain\AI\Tools\SearchKnowledgeTool;
use App\Domain\Knowledge\Services\FaqSearchService;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Models\Business;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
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

    /** 1. Bedrock thinking block removal */
    public function test_bedrock_thinking_block_removal(): void
    {
        $input = "<thinking>\nAnalyzing user query about delivery area...\nUser is in Latifabad.\n</thinking>\n\nOur delivery area includes Latifabad.";
        $sanitized = AiResponseSanitizer::sanitize($input);

        $this->assertEquals("Our delivery area includes Latifabad.", $sanitized);
        $this->assertStringNotContainsString('<thinking>', $sanitized);
        $this->assertStringNotContainsString('Analyzing user query', $sanitized);
    }

    /** 2. Multiple / multiline thinking blocks */
    public function test_multiple_multiline_thinking_and_analysis_blocks(): void
    {
        $input = "<thinking>Step 1: Check hours</thinking>\nHello!\n<analysis>Step 2: Check menu items\nLine 2</analysis>\nHow can I help you today?";
        $sanitized = AiResponseSanitizer::sanitize($input);

        $this->assertEquals("Hello!\n\nHow can I help you today?", $sanitized);
        $this->assertStringNotContainsString('<thinking>', $sanitized);
        $this->assertStringNotContainsString('<analysis>', $sanitized);
    }

    /** 3. Reasoning-only response fail-closed */
    public function test_reasoning_only_response_fails_closed(): void
    {
        $business = Business::create(['name' => 'Reasoning Only Biz', 'slug' => 'reasoning-only-' . uniqid(), 'phone' => '+923001234567', 'currency' => 'PKR']);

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
                            ['text' => '<thinking>Internal thinking only with no final answer</thinking>'],
                        ],
                    ],
                ],
            ]);

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bedrock returned no usable response text.');

        $bedrockClient->generateContent([AiMessage::user('Hi')], [], null, $context);
    }

    /** 4. Normal Bedrock text unchanged */
    public function test_normal_text_without_thinking_blocks_remains_unchanged(): void
    {
        $input = "Welcome to OrderPilot! Our delivery fee for Latifabad is PKR 100.";
        $sanitized = AiResponseSanitizer::sanitize($input);

        $this->assertEquals($input, $sanitized);
    }

    /** 5. Tool calls still work after sanitizer */
    public function test_tool_calls_work_and_text_is_sanitized(): void
    {
        $business = Business::create(['name' => 'Tool Sanitizer Biz', 'slug' => 'tool-sanitizer-' . uniqid(), 'phone' => '+923007654321', 'currency' => 'PKR']);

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
                            ['text' => '<thinking>User asked for business info. Call Business_Info tool.</thinking>'],
                            [
                                'toolUse' => [
                                    'toolUseId' => 'tool_info_1',
                                    'name' => 'Business_Info',
                                    'input' => (object) [],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

        $bedrockClient = new BedrockLlmClient(bedrockClient: $mockBedrockClient);
        $context = new AiProviderCallContext($business->id, null, null, 'managed', 1, null, 'apac.amazon.nova-lite-v1:0');

        $response = $bedrockClient->generateContent([AiMessage::user('What are your hours?')], [], null, $context);

        $this->assertCount(1, $response->toolCalls);
        $this->assertEquals('Business_Info', $response->toolCalls[0]->name);
        // Text is null because reasoning block was removed
        $this->assertNull($response->text);
    }

    /** 6. Business_Info description contract specifies no ETA */
    public function test_business_info_tool_description_contract_specifies_no_eta(): void
    {
        $tool = new BusinessInfoTool();
        $desc = $tool->getDescription();

        $this->assertStringContainsString('NOTE: Business_Info provides delivery coverage and fees only', $desc);
        $this->assertStringContainsString('does NOT provide delivery duration or ETA estimates', $desc);
    }

    /** 7. System prompt composer forbids ETA invention and reasoning leakage */
    public function test_system_prompt_composer_includes_reasoning_and_eta_grounding_rules(): void
    {
        $composer = new SystemPromptComposer();
        $coreText = $composer->buildUniversalCore();

        $this->assertStringContainsString('Internal Reasoning & Deliberation Prohibition', $coreText);
        $this->assertStringContainsString('<thinking>', $coreText);
        $this->assertStringContainsString('Delivery Duration / ETA Grounding', $coreText);
        $this->assertStringContainsString('NEVER estimate or invent delivery duration or time ranges', $coreText);
    }

    /** 8. Search_Knowledge stale delivery coverage cannot override structured zones */
    public function test_search_knowledge_stale_delivery_coverage_overridden_by_structured_zones(): void
    {
        $business = Business::create([
            'name' => 'Delivery Reconciliation Biz',
            'slug' => 'del-recon-' . uniqid(),
            'phone' => '+923001112233',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_zones' => [
                    [
                        'id' => 'z1',
                        'name' => 'Latifabad',
                        'fee' => 100,
                        'keywords' => ['latifabad'],
                    ],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            [
                'id' => 'chunk_1',
                'title' => 'Delivery Info',
                'content' => 'We deliver to Qasimabad and Latifabad within 30-45 minutes.',
                'score' => 0.95,
                'origin' => 'knowledge_chunk',
            ],
        ]);

        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $result = $tool->execute(['query' => 'delivery areas'], ['business_id' => $business->id]);

        $this->assertGreaterThan(0, $result['count']);
        $firstResult = $result['results'][0];

        $this->assertStringContainsString('CANONICAL DELIVERY COVERAGE OVERRIDE', $firstResult['content']);
        $this->assertStringContainsString('Active configured delivery zones: Latifabad', $firstResult['content']);
        $this->assertNotEmpty($result['structured_warnings']);
    }

    /** 9. Reverse test: structured configuration confirms an area, answer remains allowed */
    public function test_search_knowledge_confirmed_zone_included_in_reconciliation_override(): void
    {
        $business = Business::create([
            'name' => 'Confirmed Zone Biz',
            'slug' => 'conf-zone-' . uniqid(),
            'phone' => '+923002223344',
            'currency' => 'PKR',
            'metadata' => [
                'delivery_zones' => [
                    ['id' => 'z1', 'name' => 'Latifabad', 'fee' => 100, 'keywords' => ['latifabad']],
                    ['id' => 'z2', 'name' => 'Qasimabad', 'fee' => 150, 'keywords' => ['qasimabad']],
                ],
            ],
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            [
                'id' => 'chunk_1',
                'title' => 'Delivery Info',
                'content' => 'We deliver in Latifabad and Qasimabad.',
                'score' => 0.95,
                'origin' => 'knowledge_chunk',
            ],
        ]);

        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $result = $tool->execute(['query' => 'delivery areas'], ['business_id' => $business->id]);

        $firstResult = $result['results'][0];
        $this->assertStringContainsString('Latifabad, Qasimabad', $firstResult['content']);
    }

    /** 10. Existing payment/hours/pricing precedence still works */
    public function test_existing_payment_hours_pricing_precedence_in_search_knowledge(): void
    {
        $business = Business::create([
            'name' => 'Precedence Biz',
            'slug' => 'prec-biz-' . uniqid(),
            'phone' => '+923003334455',
            'currency' => 'PKR',
        ]);

        $mockVector = $this->createMock(VectorSearchService::class);
        $mockVector->method('search')->willReturn([
            [
                'id' => 'chunk_1',
                'title' => 'Info',
                'content' => 'We accept bank transfer. Open timing 9 AM to 10 PM. Price is 500 PKR.',
                'score' => 0.90,
                'origin' => 'knowledge_chunk',
            ],
        ]);

        $mockFaq = $this->createMock(FaqSearchService::class);
        $mockFaq->method('search')->willReturn([]);

        $tool = new SearchKnowledgeTool($mockVector, $mockFaq);
        $result = $tool->execute(['query' => 'info'], ['business_id' => $business->id]);

        $content = $result['results'][0]['content'];
        $this->assertStringContainsString('CANONICAL PAYMENT OVERRIDE', $content);
        $this->assertStringContainsString('CANONICAL OPERATING HOURS OVERRIDE', $content);
        $this->assertStringContainsString('CANONICAL PRICING OVERRIDE', $content);
    }
}
