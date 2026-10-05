<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\TitanEmbeddingClient;
use App\Domain\AI\Contracts\AiEmbeddingClient;
use App\Domain\AI\DTOs\AiEmbeddingResult;
use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\TestCase;

class BedrockTitanEmbeddingsPhase3ATest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        \App\Models\AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-2.5-flash',
            'display_name' => 'Gemini 2.5 Flash',
            'tier' => 'flash',
            'status' => 'active',
            'enabled_for_businesses' => true,
            'is_default' => true,
        ]);
    }

    private function createBusiness(string $slug = 'test-titan-biz'): Business
    {
        return Business::query()->create([
            'name' => 'Titan Test Business',
            'slug' => $slug.'-'.uniqid(),
            'type' => 'restaurant',
            'is_active' => true,
            'ai_enabled' => true,
        ]);
    }

    public function test_reindex_embeddings_command_dry_run_and_execution(): void
    {
        $business = $this->createBusiness('reindex-cmd');
        $source = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Menu Info',
            'type' => 'manual',
            'status' => 'ready',
            'config' => ['content' => 'Wood fired margherita pizza and garlic bread.'],
        ]);

        // Dry run without --execute
        $exitDry = Artisan::call('knowledge:reindex-embeddings', [
            '--business' => $business->id,
        ]);
        $this->assertEquals(0, $exitDry);
        $outputDry = Artisan::output();
        $this->assertStringContainsString('DRY RUN ONLY', $outputDry);
        $this->assertStringContainsString('Menu Info', $outputDry);

        // Mock indexer for --execute
        $mockResult = new AiEmbeddingResult(
            vector: array_fill(0, 1024, 0.05),
            provider: 'bedrock',
            model: 'amazon.titan-embed-text-v2:0',
            dimension: 1024,
        );

        $mockEmbeddingClient = Mockery::mock(AiEmbeddingClient::class);
        $mockEmbeddingClient->shouldReceive('batchEmbedResults')
            ->once()
            ->andReturn([$mockResult]);

        $this->app->instance(AiEmbeddingClient::class, $mockEmbeddingClient);

        $exitExec = Artisan::call('knowledge:reindex-embeddings', [
            '--business' => $business->id,
            '--execute' => true,
        ]);
        $this->assertEquals(0, $exitExec);
        $outputExec = Artisan::output();
        $this->assertStringContainsString('Reindex Complete: 1 succeeded', $outputExec);

        $chunk = KnowledgeChunk::where('source_id', $source->id)->first();
        $this->assertNotNull($chunk);
        $this->assertEquals('bedrock', $chunk->embedding_provider);
        $this->assertEquals('amazon.titan-embed-text-v2:0', $chunk->embedding_model);
        $this->assertEquals(1024, $chunk->embedding_dimension);
    }

    public function test_768_and_1024_embedding_isolation_in_vector_search(): void
    {
        $managedBiz = $this->createBusiness('isolation-managed');
        $byokBiz = $this->createBusiness('isolation-byok');
        \App\Models\BusinessAiSetting::create([
            'business_id' => $byokBiz->id,
            'provider_mode' => \App\Models\BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
        ]);
        \App\Models\BusinessAiCredential::create([
            'business_id' => $byokBiz->id,
            'provider' => 'gemini',
            'encrypted_secret' => 'test_key',
            'status' => 'valid',
        ]);

        $sourceManaged = KnowledgeSource::create([
            'business_id' => $managedBiz->id,
            'name' => 'Isolation Managed Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => 'gen-100',
            'config' => ['content' => 'Pizza menu details.'],
        ]);
        $sourceByok = KnowledgeSource::create([
            'business_id' => $byokBiz->id,
            'name' => 'Isolation BYOK Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => 'gen-100',
            'config' => ['content' => 'Pizza menu details.'],
        ]);

        // Create 768-dim Gemini chunk on BYOK business
        $chunk768 = KnowledgeChunk::create([
            'business_id' => $byokBiz->id,
            'source_id' => $sourceByok->id,
            'generation_id' => 'gen-100',
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'embedding_dimension' => 768,
            'content' => 'Gemini 768 pizza info',
            'chunk_index' => 0,
            'embedding' => array_fill(0, 768, 0.1),
        ]);

        // Create 1024-dim Titan chunk on Managed business
        $chunk1024 = KnowledgeChunk::create([
            'business_id' => $managedBiz->id,
            'source_id' => $sourceManaged->id,
            'generation_id' => 'gen-100',
            'embedding_provider' => 'bedrock',
            'embedding_model' => 'amazon.titan-embed-text-v2:0',
            'embedding_dimension' => 1024,
            'content' => 'Titan 1024 pizza info',
            'chunk_index' => 1,
            'embedding' => array_fill(0, 1024, 0.2),
        ]);

        $mockEmbeddingClient = Mockery::mock(AiEmbeddingClient::class);

        // 1. Titan 1024 query result
        $titanQueryResult = new AiEmbeddingResult(
            vector: array_fill(0, 1024, 0.2),
            provider: 'bedrock',
            model: 'amazon.titan-embed-text-v2:0',
            dimension: 1024,
        );

        // 2. Gemini 768 query result
        $geminiQueryResult = new AiEmbeddingResult(
            vector: array_fill(0, 768, 0.1),
            provider: 'gemini',
            model: 'gemini-embedding-001',
            dimension: 768,
        );

        $mockEmbeddingClient->shouldReceive('embedResult')
            ->with('pizza', $managedBiz->id, 'RETRIEVAL_QUERY')
            ->andReturn($titanQueryResult);

        $service = new VectorSearchService(embeddingClient: $mockEmbeddingClient);
        $titanResults = $service->search($managedBiz->id, 'pizza');

        $this->assertCount(1, $titanResults);
        $this->assertEquals('Titan 1024 pizza info', $titanResults[0]['content']);

        // Now test Gemini query sees only 768-dim chunk on BYOK business
        $mockEmbeddingClient2 = Mockery::mock(AiEmbeddingClient::class);
        $mockEmbeddingClient2->shouldReceive('embedResult')
            ->with('pizza', $byokBiz->id, 'RETRIEVAL_QUERY')
            ->andReturn($geminiQueryResult);

        $service2 = new VectorSearchService(embeddingClient: $mockEmbeddingClient2);
        $geminiResults = $service2->search($byokBiz->id, 'pizza');

        $this->assertCount(1, $geminiResults);
        $this->assertEquals('Gemini 768 pizza info', $geminiResults[0]['content']);
    }

    public function test_titan_indexing_failure_preserves_old_generation_and_cleans_partial_chunks(): void
    {
        $business = $this->createBusiness('generation-safety');
        $source = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Old Gen Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => 'old-gen-uuid',
            'config' => ['content' => 'Old valid content'],
        ]);

        KnowledgeChunk::create([
            'business_id' => $business->id,
            'source_id' => $source->id,
            'generation_id' => 'old-gen-uuid',
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'embedding_dimension' => 768,
            'content' => 'Old valid content chunk',
            'chunk_index' => 0,
            'embedding' => array_fill(0, 768, 0.1),
        ]);

        $mockEmbeddingClient = Mockery::mock(AiEmbeddingClient::class);
        $mockEmbeddingClient->shouldReceive('batchEmbedResults')
            ->once()
            ->andThrow(new \RuntimeException('Titan API Rate Limit Exceeded'));

        $indexer = new NativeKnowledgeIndexer(app(VectorSearchService::class), $mockEmbeddingClient);
        $res = $indexer->index($source);

        $this->assertEquals('failed', $res['status']);
        $this->assertEquals('old-gen-uuid', $source->fresh()->current_generation_id);

        // Old chunk remains intact
        $remaining = KnowledgeChunk::where('source_id', $source->id)->get();
        $this->assertCount(1, $remaining);
        $this->assertEquals('old-gen-uuid', $remaining[0]->generation_id);
    }

    public function test_provider_mode_switch_flags_incompatible_knowledge_sources_and_recovers_when_restored(): void
    {
        $business = $this->createBusiness('provider-switch-biz');
        $source = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Gemini Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => 'gen-gemini-1',
            'config' => ['content' => 'Gemini pasta recipe info.'],
        ]);

        KnowledgeChunk::create([
            'business_id' => $business->id,
            'source_id' => $source->id,
            'generation_id' => 'gen-gemini-1',
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'embedding_dimension' => 768,
            'content' => 'Gemini pasta recipe chunk',
            'chunk_index' => 0,
            'embedding' => array_fill(0, 768, 0.1),
        ]);

        $billingApi = app(\App\Domain\AI\Api\AiBillingApiService::class);

        $user = \App\Models\User::factory()->create();

        // 1. Switch from BYOK to Managed mode
        $setting = $billingApi->updateProvider($business, [
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_MANAGED,
        ], 'owner', (string) $user->id);

        $freshSource = $source->fresh();
        $this->assertEquals('reindex_required', $freshSource->status);
        $this->assertTrue($freshSource->config['reindex_required']);
        $this->assertEquals('bedrock', $freshSource->config['incompatible_target']['provider']);

        // Vector search fails safely (returns 0 results because source status is reindex_required)
        $titanResult = new AiEmbeddingResult(
            vector: array_fill(0, 1024, 0.1),
            provider: 'bedrock',
            model: 'amazon.titan-embed-text-v2:0',
            dimension: 1024,
        );
        $vectorService = app(VectorSearchService::class);
        $searchRes = $vectorService->search($business->id, 'pasta', 5, $titanResult);
        $this->assertEmpty($searchRes);

        // 2. Add BYOK key and switch back to BYOK (Gemini 768)
        \App\Models\BusinessAiCredential::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'encrypted_secret' => 'test_key',
            'status' => 'valid',
        ]);

        $billingApi->updateProvider($business, [
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
        ], 'owner', (string) $user->id);

        $restoredSource = $source->fresh();
        $this->assertEquals('ready', $restoredSource->status);
        $this->assertArrayNotHasKey('reindex_required', $restoredSource->config ?? []);
    }

    public function test_unprovenanced_raw_array_precomputed_query_embedding_throws_invalid_argument_exception(): void
    {
        $business = $this->createBusiness('provenance-check');
        $vectorService = app(VectorSearchService::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Precomputed query array embeddings require explicit provider, model, and dimension provenance.');

        // Pass raw array without explicit provider/model/dimension
        $vectorService->search($business->id, 'query text', 5, array_fill(0, 768, 0.05));
    }

    public function test_reindex_command_returns_failure_when_specified_source_does_not_exist(): void
    {
        $business = $this->createBusiness('invalid-source-cmd');

        $exitCode = Artisan::call('knowledge:reindex-embeddings', [
            '--business' => $business->id,
            '--source' => 'non-existent-source-uuid-12345',
        ]);

        $this->assertEquals(1, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('Error: Specified source ID non-existent-source-uuid-12345 does not exist', $output);
    }

    public function test_knowledge_source_serving_status_matrix_for_managed_and_byok_modes(): void
    {
        $business = $this->createBusiness('serving-status-matrix');
        $user = \App\Models\User::factory()->create();
        \App\Models\BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        $this->actingAs($user);

        // 1. Managed mode: Titan 1024 source
        $titanSource = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Titan Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => 'gen-titan',
        ]);
        KnowledgeChunk::create([
            'business_id' => $business->id,
            'source_id' => $titanSource->id,
            'generation_id' => 'gen-titan',
            'embedding_provider' => 'bedrock',
            'embedding_model' => 'amazon.titan-embed-text-v2:0',
            'embedding_dimension' => 1024,
            'content' => 'Titan content chunk',
            'chunk_index' => 0,
            'embedding' => array_fill(0, 1024, 0.1),
        ]);

        // 2. Managed mode: Gemini 768 source
        $geminiSource = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Gemini Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => 'gen-gemini',
        ]);
        KnowledgeChunk::create([
            'business_id' => $business->id,
            'source_id' => $geminiSource->id,
            'generation_id' => 'gen-gemini',
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'embedding_dimension' => 768,
            'content' => 'Gemini content chunk',
            'chunk_index' => 0,
            'embedding' => array_fill(0, 768, 0.1),
        ]);

        // In Managed Mode (Titan 1024 target):
        // Titan 1024 source => serving_status ready
        // Gemini 768 source => serving_status unavailable
        $controller = new \App\Http\Controllers\Api\V1\KnowledgeController();
        $responseManaged = $controller->sources();
        $dataManaged = json_decode($responseManaged->getContent(), true)['data'];

        $titanMetaManaged = collect($dataManaged)->firstWhere('id', $titanSource->id);
        $geminiMetaManaged = collect($dataManaged)->firstWhere('id', $geminiSource->id);

        $this->assertEquals('ready', $titanMetaManaged['serving_status']);
        $this->assertEquals(1, $titanMetaManaged['compatible_searchable_chunk_count']);

        $this->assertEquals('unavailable', $geminiMetaManaged['serving_status']);
        $this->assertEquals(0, $geminiMetaManaged['compatible_searchable_chunk_count']);

        // Switch business to BYOK Mode (Gemini 768 target)
        \App\Models\BusinessAiCredential::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'encrypted_secret' => 'test_secret',
            'status' => 'valid',
        ]);
        $billingApi = app(\App\Domain\AI\Api\AiBillingApiService::class);
        $billingApi->updateProvider($business, [
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
        ], 'owner', (string) $user->id);

        // In BYOK Mode (Gemini 768 target):
        // Gemini 768 source => serving_status ready
        // Titan 1024 source => serving_status unavailable
        $responseByok = $controller->sources();
        $dataByok = json_decode($responseByok->getContent(), true)['data'];

        $titanMetaByok = collect($dataByok)->firstWhere('id', $titanSource->id);
        $geminiMetaByok = collect($dataByok)->firstWhere('id', $geminiSource->id);

        $this->assertEquals('unavailable', $titanMetaByok['serving_status']);
        $this->assertEquals(0, $titanMetaByok['compatible_searchable_chunk_count']);

        $this->assertEquals('ready', $geminiMetaByok['serving_status']);
        $this->assertEquals(1, $geminiMetaByok['compatible_searchable_chunk_count']);
    }

    public function test_provider_switch_with_zero_chunks_current_generation_marks_reindex_required(): void
    {
        $business = $this->createBusiness('zero-chunks-switch');
        $user = \App\Models\User::factory()->create();

        // Source with current_generation_id but ZERO chunks in database
        $source = KnowledgeSource::create([
            'business_id' => $business->id,
            'name' => 'Empty Generation Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => 'gen-empty-100',
        ]);

        $billingApi = app(\App\Domain\AI\Api\AiBillingApiService::class);
        $billingApi->updateProvider($business, [
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_MANAGED,
        ], 'owner', (string) $user->id);

        $freshSource = $source->fresh();
        $this->assertEquals('reindex_required', $freshSource->status);
        $this->assertTrue($freshSource->config['reindex_required']);
    }
}
