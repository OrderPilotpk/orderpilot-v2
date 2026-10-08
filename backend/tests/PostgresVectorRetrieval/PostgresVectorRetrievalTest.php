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
        $business = $this->business('vector-a', 'business_api');
        $otherBusiness = $this->business('vector-b', 'business_api');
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
            $business = $this->business('byok-compatible', 'business_api');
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

    public function test_dimension_guard_and_routing_integrity_for_pgvector(): void
    {
        $managedBiz = $this->business('dim-guard-managed', 'managed');
        $byokBiz = $this->business('dim-guard-byok', 'business_api');
        $genManaged = (string) Str::uuid();
        $genByok = (string) Str::uuid();

        $sourceManaged = KnowledgeSource::create([
            'business_id' => $managedBiz->id,
            'name' => 'Dimension Guard Managed Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genManaged,
        ]);
        $sourceByok = KnowledgeSource::create([
            'business_id' => $byokBiz->id,
            'name' => 'Dimension Guard BYOK Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genByok,
        ]);

        $vec768 = $this->unitVector(0, 768);
        $vec1024 = $this->unitVector(0, 1024);

        $this->insertChunk($byokBiz->id, $sourceByok->id, $genByok, 'Gemini 768 chunk', $vec768, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);
        $this->insertChunk($managedBiz->id, $sourceManaged->id, $genManaged, 'Titan 1024 chunk', $vec1024, 'bedrock', 'amazon.titan-embed-text-v2:0');

        $vectorService = app(VectorSearchService::class);

        // 1. 768 vector on BYOK business -> valid Gemini retrieval
        $res768 = $vectorService->search(
            (string) $byokBiz->id,
            'test',
            5,
            new \App\Domain\AI\DTOs\AiEmbeddingResult($vec768, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL, 768)
        );
        $this->assertCount(1, $res768);
        $this->assertSame('Gemini 768 chunk', $res768[0]['content']);

        // 2. 1024 vector on Managed business -> valid Titan retrieval
        $res1024 = $vectorService->search(
            (string) $managedBiz->id,
            'test',
            5,
            new \App\Domain\AI\DTOs\AiEmbeddingResult($vec1024, 'bedrock', 'amazon.titan-embed-text-v2:0', 1024)
        );
        $this->assertCount(1, $res1024);
        $this->assertSame('Titan 1024 chunk', $res1024[0]['content']);

        // 3. Unsupported dimensions (767, 512, 1536) rejected before DB query
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'knowledge_chunks')) {
                $queries[] = $query;
            }
        });

        foreach ([512, 767, 1536] as $badDim) {
            $badVec = array_fill(0, $badDim, 0.1);
            $resBad = $vectorService->search(
                (string) $managedBiz->id,
                'unsupported',
                5,
                new \App\Domain\AI\DTOs\AiEmbeddingResult($badVec, 'test-provider', 'test-model', $badDim)
            );
            $this->assertSame([], $resBad);
        }

        $this->assertCount(0, $queries, 'Unsupported dimensions must never route to DB queries.');
    }

    public function test_business_target_embedding_space_enforcement(): void
    {
        $managedBiz = $this->business('managed-target-biz', 'managed');
        $byokBiz = $this->business('byok-target-biz', 'business_api');

        $genManaged = (string) Str::uuid();
        $genByok = (string) Str::uuid();

        $sourceManaged = KnowledgeSource::create([
            'business_id' => $managedBiz->id,
            'name' => 'Managed Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genManaged,
        ]);
        $sourceByok = KnowledgeSource::create([
            'business_id' => $byokBiz->id,
            'name' => 'BYOK Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genByok,
        ]);

        $vec768 = $this->unitVector(0, 768);
        $vec1024 = $this->unitVector(0, 1024);

        $this->insertChunk($managedBiz->id, $sourceManaged->id, $genManaged, 'Managed Titan chunk', $vec1024, 'bedrock', 'amazon.titan-embed-text-v2:0');
        $this->insertChunk($managedBiz->id, $sourceManaged->id, $genManaged, 'Managed Gemini chunk', $vec768, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);
        $this->insertChunk($managedBiz->id, $sourceManaged->id, $genManaged, 'Managed Local chunk', $vec768, 'local_semantic', 'semantic_ngram_768');

        $this->insertChunk($byokBiz->id, $sourceByok->id, $genByok, 'BYOK Gemini chunk', $vec768, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL);
        $this->insertChunk($byokBiz->id, $sourceByok->id, $genByok, 'BYOK Titan chunk', $vec1024, 'bedrock', 'amazon.titan-embed-text-v2:0');
        $this->insertChunk($byokBiz->id, $sourceByok->id, $genByok, 'BYOK Local chunk', $vec768, 'local_semantic', 'semantic_ngram_768');

        $vectorService = app(VectorSearchService::class);

        $titanResult = new \App\Domain\AI\DTOs\AiEmbeddingResult($vec1024, 'bedrock', 'amazon.titan-embed-text-v2:0', 1024);
        $geminiResult = new \App\Domain\AI\DTOs\AiEmbeddingResult($vec768, 'gemini', GeminiEmbeddingClient::DEFAULT_MODEL, 768);
        $localResult = new \App\Domain\AI\DTOs\AiEmbeddingResult($vec768, 'local_semantic', 'semantic_ngram_768', 768);

        // Track DB queries
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'knowledge_chunks')) {
                $queries[] = $query;
            }
        });

        // 1. Managed + Titan 1024 = allowed
        $resM1 = $vectorService->search((string) $managedBiz->id, 'test', 5, $titanResult);
        $this->assertCount(1, $resM1);
        $this->assertSame('Managed Titan chunk', $resM1[0]['content']);

        // 2. Managed + Gemini 768 = rejected before DB
        $queryCountBefore = count($queries);
        $resM2 = $vectorService->search((string) $managedBiz->id, 'test', 5, $geminiResult);
        $this->assertSame([], $resM2);
        $this->assertCount($queryCountBefore, $queries, 'Managed + Gemini query must be rejected before DB execution.');

        // 3. Managed + local_semantic 768 = rejected before DB
        $queryCountBefore = count($queries);
        $resM3 = $vectorService->search((string) $managedBiz->id, 'test', 5, $localResult);
        $this->assertSame([], $resM3);
        $this->assertCount($queryCountBefore, $queries, 'Managed + local_semantic query must be rejected before DB execution.');

        // 4. BYOK + Gemini 768 = allowed
        $resB1 = $vectorService->search((string) $byokBiz->id, 'test', 5, $geminiResult);
        $this->assertCount(1, $resB1);
        $this->assertSame('BYOK Gemini chunk', $resB1[0]['content']);

        // 5. BYOK + Titan 1024 = rejected before DB
        $queryCountBefore = count($queries);
        $resB2 = $vectorService->search((string) $byokBiz->id, 'test', 5, $titanResult);
        $this->assertSame([], $resB2);
        $this->assertCount($queryCountBefore, $queries, 'BYOK + Titan query must be rejected before DB execution.');

        // 6. BYOK + local_semantic = rejected before DB
        $queryCountBefore = count($queries);
        $resB3 = $vectorService->search((string) $byokBiz->id, 'test', 5, $localResult);
        $this->assertSame([], $resB3);
        $this->assertCount($queryCountBefore, $queries, 'BYOK + local_semantic query must be rejected before DB execution.');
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

    private function insertChunk(string $businessId, string $sourceId, string $generationId, string $content, array $vector, string $provider, string $model): void
    {
        $dimension = count($vector);
        $column = $dimension === 1024 ? 'embedding_vector_1024' : 'embedding_vector';
        $cast = $dimension === 1024 ? 'vector(1024)' : 'vector(768)';

        DB::statement(
            "INSERT INTO knowledge_chunks (id, business_id, source_id, generation_id, embedding_provider, embedding_model, embedding_dimension, content, chunk_index, metadata, embedding, {$column}, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, CAST(? AS {$cast}), NOW(), NOW())",
            [
                (string) Str::uuid(),
                $businessId,
                $sourceId,
                $generationId,
                $provider,
                $model,
                $dimension,
                $content,
                json_encode([]),
                json_encode($vector),
                VectorSearchService::toPgVectorLiteral($vector, $dimension),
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
