<?php

namespace Tests\PostgresVectorRetrieval;

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Domain\Knowledge\Services\FaqSearchService;
use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Models\Business;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class PostgresVectorRetrievalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', config('database.default'), 'Vector suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_phase2b_test', config('database.connections.pgsql.database'), 'Vector suite refused a non-disposable database.');
        $this->assertTrue(Schema::hasTable('knowledge_chunks'));
        $this->assertTrue(Schema::hasColumn('knowledge_chunks', 'embedding_vector'));
        $this->assertSame(1, (int) DB::table('pg_extension')->where('extname', 'vector')->count());
    }

    public function test_postgres_vector_search_is_bounded_and_filters_tenant_generation_provider_model_and_source(): void
    {
        $business = $this->business('vector-a');
        $otherBusiness = $this->business('vector-b');
        $currentGeneration = (string) Str::uuid();
        $source = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Current failed replacement',
            'type' => 'manual',
            'status' => 'failed',
            'current_generation_id' => $currentGeneration,
        ]);
        $otherSource = KnowledgeSource::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other tenant',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => (string) Str::uuid(),
        ]);
        $staleSource = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Stale generation',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => (string) Str::uuid(),
        ]);
        $documentSource = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Document source',
            'type' => 'document',
            'status' => 'ready',
            'current_generation_id' => (string) Str::uuid(),
        ]);
        $pendingGeneration = (string) Str::uuid();
        $source->update(['pending_generation_id' => $pendingGeneration]);

        $near = $this->unitVector();
        $far = $this->unitVector(1);
        for ($i = 0; $i < 30; $i++) {
            $this->insertChunk($business->id, $source->id, $currentGeneration, "near {$i}", $near, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);
        }
        $this->insertChunk($business->id, $source->id, $currentGeneration, 'wrong provider', $near, 'other-provider', GeminiEmbeddingClient::DEFAULT_MODEL);
        $this->insertChunk($business->id, $source->id, $currentGeneration, 'wrong model', $near, 'gemini', 'other-model');
        $this->insertChunk($business->id, $staleSource->id, (string) Str::uuid(), 'stale', $near, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);
        $this->insertChunk($business->id, $documentSource->id, $documentSource->current_generation_id, 'document', $near, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);
        $this->insertChunk($otherBusiness->id, $otherSource->id, $otherSource->current_generation_id, 'other tenant', $near, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);
        $this->insertChunk($business->id, $source->id, $pendingGeneration, 'pending replacement', $near, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);
        $this->insertChunk($business->id, $source->id, $currentGeneration, 'far', $far, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'knowledge_chunks')) {
                $queries[] = $query;
            }
        });

        $results = app(VectorSearchService::class)->search(
            (string) $business->id,
            'nearest',
            20,
            new \App\Domain\AI\DTOs\AiEmbeddingResult($near, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL, 768),
        );

        $this->assertCount(4, $results);
        $this->assertStringContainsString('near', $results[0]['content']);
        $this->assertTrue(collect($results)->every(fn (array $result): bool => str_contains($result['content'], 'near')));
        $candidateLimit = (int) config('knowledge.retrieval.vector_candidate_limit');
        $finalLimit = (int) config('knowledge.retrieval.vector_final_limit');
        $vectorQuery = collect($queries)->first(function ($query) use ($candidateLimit): bool {
            $sql = preg_replace('/\s+/u', ' ', strtolower((string) $query->sql)) ?? strtolower((string) $query->sql);

            return str_contains($sql, 'knowledge_chunks')
                && str_contains($sql, 'embedding_vector')
                && str_contains($sql, '<=>')
                && preg_match('/\blimit\s+'.preg_quote((string) $candidateLimit, '/').'\b/i', $sql) === 1;
        });
        $this->assertNotNull($vectorQuery, 'Vector retrieval must apply the configured bounded candidate LIMIT in SQL.');
        $this->assertLessThanOrEqual($finalLimit, count($results));
    }

    public function test_postgres_retrieval_accepts_gemini_rows_without_a_global_managed_key(): void
    {
        $originalKey = config('ai.gemini.api_key');
        $originalFallback = GeminiEmbeddingClient::isTestSemanticFallbackEnabled();
        config(['ai.gemini.api_key' => null]);
        GeminiEmbeddingClient::enableTestSemanticFallback(false);

        try {
            $business = $this->business('byok-compatible');
            $generation = (string) Str::uuid();
            $source = KnowledgeSource::create([
                'business_id' => $business->id,
                'name' => 'BYOK-compatible source',
                'type' => 'manual',
                'status' => 'ready',
                'current_generation_id' => $generation,
            ]);
            $vector = $this->unitVector();
            $this->insertChunk($business->id, $source->id, $generation, 'BYOK-compatible evidence', $vector, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);

            $results = app(VectorSearchService::class)->search(
                (string) $business->id,
                'byok',
                4,
                new \App\Domain\AI\DTOs\AiEmbeddingResult($vector, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL, 768)
            );

            $this->assertCount(1, $results);
            $this->assertSame('BYOK-compatible evidence', $results[0]['content']);
        } finally {
            config(['ai.gemini.api_key' => $originalKey]);
            GeminiEmbeddingClient::enableTestSemanticFallback($originalFallback);
        }
    }

    public function test_invalid_query_vectors_fail_closed_before_the_postgres_query(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'knowledge_chunks')) {
                $queries[] = $query;
            }
        });

        $results = app(VectorSearchService::class)->search(
            (string) $this->business('invalid-vector')->id,
            'invalid',
            4,
            new \App\Domain\AI\DTOs\AiEmbeddingResult(array_fill(0, 767, 0.0), 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL, 767),
        );

        $this->assertSame([], $results);
        $this->assertCount(0, $queries);
    }

    public function test_incompatible_legacy_current_generation_is_unavailable_to_vector_retrieval(): void
    {
        $business = $this->business('legacy-incompatible');
        $generation = (string) Str::uuid();
        $source = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Legacy incompatible source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $generation,
        ]);
        $vector = $this->unitVector();
        $this->insertChunk($business->id, $source->id, $generation, 'legacy provider', $vector, 'local_semantic', 'semantic_ngram_768');

        $this->assertSame([], app(VectorSearchService::class)->search(
            (string) $business->id,
            'legacy',
            4,
            new \App\Domain\AI\DTOs\AiEmbeddingResult($vector, 'local_semantic', 'semantic_ngram_768', 768)
        ));
    }

    public function test_vector_serialization_failure_preserves_previous_generation_and_prevents_activation(): void
    {
        foreach ([array_fill(0, 767, 0.0), $this->nonnumericVector()] as $invalidVector) {
            $business = $this->business('serialization-failure-'.Str::lower(Str::random(5)));
            $currentGeneration = (string) Str::uuid();
            $source = KnowledgeSource::create([
                'business_id' => $business->id,
                'name' => 'Serialization failure source',
                'type' => 'manual',
                'status' => 'ready',
                'current_generation_id' => $currentGeneration,
                'config' => ['content' => 'A replacement that must not activate.'],
            ]);

            $embeddingClient = Mockery::mock(GeminiEmbeddingClient::class);
            $embeddingClient->shouldReceive('batchEmbedResults')->once()->andReturn([[
                'vector' => $invalidVector,
                'provider' => 'gemini',
                'model' => GeminiEmbeddingClient::DEFAULT_MODEL,
                'dimension' => GeminiEmbeddingClient::VECTOR_DIMENSION,
            ]]);
            $indexer = new NativeKnowledgeIndexer(app(VectorSearchService::class), $embeddingClient);

            $result = $indexer->index($source);

            $this->assertSame('failed', $result['status']);
            $fresh = $source->fresh();
            $this->assertSame($currentGeneration, $fresh->current_generation_id);
            $this->assertNull($fresh->pending_generation_id);
            $this->assertStringContainsString('vector', strtolower((string) ($fresh->config['last_error'] ?? '')));
        }
    }

    public function test_postgres_faq_search_uses_simple_fts_and_returns_bounded_results(): void
    {
        $business = $this->business('faq-pg');
        $source = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'FAQ source',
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

        $results = app(FaqSearchService::class)->search((string) $business->id, 'delivery zones Karachi', 8);

        $this->assertCount(3, $results);
        $this->assertSame('faq', $results[0]['origin']);
        $this->assertSame(1, (int) DB::table('pg_indexes')->where('indexname', 'knowledge_faqs_simple_fts_gin_idx')->count());
    }

    private function business(string $slug): Business
    {
        return Business::create([
            'name' => $slug,
            'slug' => $slug,
            'type' => 'restaurant',
            'phone' => '+92300'.random_int(1000000, 9999999),
        ]);
    }

    private function insertChunk(string $businessId, string $sourceId, string $generationId, string $content, array $vector, string $provider, string $model): void
    {
        DB::statement(
            'INSERT INTO knowledge_chunks (id, business_id, source_id, generation_id, embedding_provider, embedding_model, content, chunk_index, metadata, embedding, embedding_vector, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, CAST(? AS vector), NOW(), NOW())',
            [
                (string) Str::uuid(),
                $businessId,
                $sourceId,
                $generationId,
                $provider,
                $model,
                $content,
                json_encode([]),
                json_encode($vector),
                VectorSearchService::toPgVectorLiteral($vector),
            ]
        );
    }

    private function unitVector(int $axis = 0, int $dimension = 768): array
    {
        $vector = array_fill(0, $dimension, 0.0);
        $vector[$axis] = 1.0;

        return $vector;
    }

    private function nonnumericVector(): array
    {
        $vector = $this->unitVector();
        $vector[10] = 'not-a-number';

        return $vector;
    }
}
