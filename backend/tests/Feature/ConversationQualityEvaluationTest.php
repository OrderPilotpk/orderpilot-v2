<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Tools\AiToolInterface;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationQualityEvaluationTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Royal Kebab Station',
            'slug' => 'royal-kebab-'.uniqid(),
            'type' => 'restaurant',
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Kebabs',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Seekh Kebab',
            'price' => 350.00,
            'is_available' => true,
        ]);
    }

    public function test_calibrated_confidence_and_provenance_on_tool_grounded_reply(): void
    {
        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('fake-local-model');
        $client->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(null, [new AiToolCallDTO('Search_Catalog', ['query' => 'Seekh Kebab'], 'call_1')], null, 'gemini', 'gemini-2.0-flash'),
            new AiLlmResponse('Seekh Kebab is available for PKR 350.', [], null, 'gemini', 'gemini-2.0-flash')
        );

        $registry = new AiToolRegistry();
        $toolMock = $this->createMock(AiToolInterface::class);
        $toolMock->method('getName')->willReturn('Search_Catalog');
        $toolMock->method('execute')->willReturn([
            'items' => [['id' => 'kebab-1', 'name' => 'Seekh Kebab', 'price' => 350.00, 'is_available' => true]],
        ]);
        $registry->register($toolMock);

        $runtime = new AgentRuntime($client, $registry);

        $context = [
            'business_id' => (string) $this->business->id,
            'business_name' => $this->business->name,
            'timezone' => 'Asia/Karachi',
            'currency' => 'PKR',
        ];

        $result = $runtime->run(
            'System instructions',
            [],
            'Seekh Kebab kitne ka hai?',
            $context,
            ['Search_Catalog']
        );

        $this->assertEquals(0.95, $result['confidence'], 'Tool-grounded response must have high calibrated confidence');
        $this->assertEquals('heuristic_calibrated', $result['confidence_type']);
        $this->assertTrue($result['provenance']['grounded']);
        $this->assertEquals(1, $result['provenance']['tool_count']);
        $this->assertEquals('verified', $result['provenance']['factual_validation_status']);
    }

    public function test_calibrated_confidence_reduced_on_factual_violation(): void
    {
        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('fake-local-model');
        $client->method('generateContent')->willReturn(
            new AiLlmResponse('Zinger Supreme Rs 650 ka hai aur available hai.', [], null, 'gemini', 'gemini-2.0-flash')
        );

        $registry = new AiToolRegistry();
        $runtime = new AgentRuntime($client, $registry);

        $context = [
            'business_id' => (string) $this->business->id,
            'business_name' => $this->business->name,
            'timezone' => 'Asia/Karachi',
            'currency' => 'PKR',
        ];

        $result = $runtime->run(
            'System instructions',
            [],
            'Zinger Supreme kitne ka hai?',
            $context,
            []
        );

        $this->assertLessThanOrEqual(0.40, $result['confidence'], 'Fabricated price claim must reduce confidence to <= 0.40');
        $this->assertEquals('heuristic_calibrated', $result['confidence_type']);
        $this->assertFalse($result['provenance']['grounded']);
        $this->assertNotEmpty($result['factual_violations']);
    }

    public function test_amenities_query_bypasses_validation_with_grounded_provenance(): void
    {
        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('fake-local-model');
        $client->method('generateContent')->willReturn(
            new AiLlmResponse('Hamare paas free high-speed WiFi available hai.', [], null, 'gemini', 'gemini-2.0-flash')
        );

        $registry = new AiToolRegistry();
        $runtime = new AgentRuntime($client, $registry);

        $context = [
            'business_id' => (string) $this->business->id,
            'business_name' => $this->business->name,
            'timezone' => 'Asia/Karachi',
            'currency' => 'PKR',
        ];

        $result = $runtime->run(
            'System instructions',
            [],
            'WiFi password kya hai?',
            $context,
            []
        );

        $this->assertEquals(0.88, $result['confidence'], 'Bypassed non-menu amenity inquiry must have calibrated 0.88 confidence');
        $this->assertTrue($result['provenance']['grounded']);
        $this->assertEquals('bypassed_non_menu', $result['provenance']['factual_validation_status']);
    }
}
