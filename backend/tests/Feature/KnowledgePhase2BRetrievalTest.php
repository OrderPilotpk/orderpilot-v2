<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Domain\AI\Tools\SearchKnowledgeTool;
use App\Domain\Knowledge\Services\FaqSearchService;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Models\Business;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class KnowledgePhase2BRetrievalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.gemini.api_key' => null]);
        GeminiEmbeddingClient::enableTestSemanticFallback(true);
    }

    protected function tearDown(): void
    {
        GeminiEmbeddingClient::enableTestSemanticFallback(null);
        parent::tearDown();
    }

    public function test_sqlite_vector_fallback_keeps_failed_current_generation_searchable_and_filters_scope(): void
    {
        $this->assertSame('sqlite', app('db')->connection()->getDriverName());

        $business = $this->business('phase2b-a', 'business_api');
        $otherBusiness = $this->business('phase2b-b', 'business_api');
        $queryVector = $this->unitVector();

        $failedSource = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Current but failed replacement',
            'type' => 'manual',
            'status' => 'failed',
            'current_generation_id' => (string) Str::uuid(),
        ]);
        KnowledgeChunk::create([
            'business_id' => $business->id,
            'source_id' => $failedSource->id,
            'generation_id' => $failedSource->current_generation_id,
            'embedding_provider' => 'gemini',
            'embedding_model' => GeminiEmbeddingClient::DEFAULT_MODEL,
            'embedding_dimension' => 768,
            'content' => 'Current generation remains serviceable after a failed replacement.',
            'embedding' => $queryVector,
        ]);

        $staleSource = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Stale generation',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => (string) Str::uuid(),
        ]);
        KnowledgeChunk::create([
            'business_id' => $business->id,
            'source_id' => $staleSource->id,
            'generation_id' => (string) Str::uuid(),
            'embedding_provider' => 'gemini',
            'embedding_model' => GeminiEmbeddingClient::DEFAULT_MODEL,
            'embedding_dimension' => 768,
            'content' => 'Stale generation must not be returned.',
            'embedding' => $queryVector,
        ]);

        $otherSource = KnowledgeSource::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other tenant',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => (string) Str::uuid(),
        ]);
        KnowledgeChunk::create([
            'business_id' => $otherBusiness->id,
            'source_id' => $otherSource->id,
            'generation_id' => $otherSource->current_generation_id,
            'embedding_provider' => 'gemini',
            'embedding_model' => GeminiEmbeddingClient::DEFAULT_MODEL,
            'embedding_dimension' => 768,
            'content' => 'Other tenant must not be returned.',
            'embedding' => $queryVector,
        ]);

        $results = app(VectorSearchService::class)->search(
            (string) $business->id,
            'current generation',
            20,
            new \App\Domain\AI\DTOs\AiEmbeddingResult($queryVector, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL, 768),
        );

        $this->assertCount(1, $results);
        $this->assertStringContainsString('remains serviceable', $results[0]['content']);
    }

    public function test_faq_lane_is_lexical_bounded_and_tenant_safe_on_sqlite(): void
    {
        $business = $this->business('faq-a');
        $otherBusiness = $this->business('faq-b');
        $source = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'FAQ source',
            'type' => 'website',
            'status' => 'failed',
        ]);
        $otherSource = KnowledgeSource::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other FAQ source',
            'type' => 'website',
            'status' => 'ready',
        ]);

        for ($i = 0; $i < 5; $i++) {
            KnowledgeFaq::create([
                'business_id' => $business->id,
                'source_id' => $source->id,
                'question' => "Which delivery zones are covered {$i}?",
                'answer' => 'We deliver across Karachi and nearby areas.',
                'is_active' => true,
            ]);
        }
        KnowledgeFaq::create([
            'business_id' => $otherBusiness->id,
            'source_id' => $otherSource->id,
            'question' => 'Which delivery zones are covered elsewhere?',
            'answer' => 'Other tenant private answer.',
            'is_active' => true,
        ]);

        $results = app(FaqSearchService::class)->search((string) $business->id, 'delivery zones Karachi', 8);

        $this->assertCount(3, $results);
        $this->assertNotEmpty($results);
        $this->assertTrue(collect($results)->every(fn (array $result) => str_contains($result['content'], 'Karachi')));
        $this->assertFalse(collect($results)->contains(fn (array $result) => str_contains($result['content'], 'private')));
    }

    public function test_faq_lane_fails_closed_for_punctuation_only_queries(): void
    {
        $business = $this->business('faq-empty-query');

        $this->assertSame([], app(FaqSearchService::class)->search((string) $business->id, '?!,,, ...', 8));
    }

    public function test_hybrid_rrf_deduplicates_content_and_marks_provenance(): void
    {
        $tool = app(SearchKnowledgeTool::class);
        $method = new \ReflectionMethod($tool, 'mergeEvidence');
        $method->setAccessible(true);

        $shared = [
            'id' => 'chunk-1',
            'source_id' => 'source-1',
            'origin' => 'knowledge_chunk',
            'title' => 'Delivery policy',
            'content' => 'Delivery is available in Karachi.',
            'score' => 0.91,
            'lane_score' => 0.91,
        ];
        $faq = [
            'id' => 'faq-1',
            'source_id' => 'source-1',
            'origin' => 'faq',
            'title' => 'Where do you deliver?',
            'content' => '  delivery IS available in   karachi. ',
            'score' => 0.95,
            'lane_score' => 0.95,
        ];

        $results = $method->invoke($tool, [$shared], [$faq]);

        $this->assertCount(1, $results);
        $this->assertSame('hybrid', $results[0]['source']);
        $this->assertSame(['knowledge_chunk', 'faq'], $results[0]['provenance']);
        $this->assertGreaterThan(0, $results[0]['fusion_score']);
    }

    public function test_vector_literal_rejects_wrong_dimension_and_nonnumeric_values(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VectorSearchService::toPgVectorLiteral(array_fill(0, 767, 0.0));
    }

    public function test_vector_literal_rejects_nonnumeric_values(): void
    {
        $vector = $this->unitVector();
        $vector[10] = 'not-a-number';

        $this->expectException(\InvalidArgumentException::class);
        VectorSearchService::toPgVectorLiteral($vector);
    }

    private function business(string $slug, string $mode = 'managed'): Business
    {
        $business = Business::create([
            'name' => $slug,
            'slug' => $slug,
            'type' => 'restaurant',
            'phone' => '+92300'.random_int(1000000, 9999999),
        ]);

        if ($mode === 'business_api') {
            \App\Models\BusinessAiSetting::create([
                'business_id' => $business->id,
                'provider_mode' => \App\Models\BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
            ]);
            \App\Models\BusinessAiCredential::create([
                'business_id' => $business->id,
                'provider' => 'gemini',
                'encrypted_secret' => 'test_key',
                'status' => 'valid',
            ]);
        }

        return $business;
    }

    private function unitVector(int $dimension = 768): array
    {
        $vector = array_fill(0, $dimension, 0.0);
        $vector[0] = 1.0;

        return $vector;
    }
}
