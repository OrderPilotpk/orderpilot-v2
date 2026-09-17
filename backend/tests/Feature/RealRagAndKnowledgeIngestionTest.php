<?php

namespace Tests\Feature;

use App\Domain\AI\Services\AiToolTokenService;
use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RealRagAndKnowledgeIngestionTest extends TestCase
{
    use RefreshDatabase;

    private Business $restaurantA;
    private Business $restaurantB;
    private Conversation $convA;
    private Conversation $convB;
    private AiToolTokenService $tokenService;
    private VectorSearchService $vectorService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tokenService = app(AiToolTokenService::class);
        $this->vectorService = app(VectorSearchService::class);

        // Restaurant A
        $this->restaurantA = Business::create([
            'name' => 'Burger House Hyd',
            'slug' => 'burger-house-hyd',
            'type' => 'restaurant',
            'phone' => '+923001234567',
        ]);

        $custA = Customer::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Ali Raza',
            'phone' => '+923001112233',
        ]);

        $this->convA = Conversation::create([
            'business_id' => $this->restaurantA->id,
            'customer_id' => $custA->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        // Menu item: Zinger Burger = PKR 650
        $catA = MenuCategory::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Fast Food',
        ]);

        MenuItem::create([
            'business_id' => $this->restaurantA->id,
            'category_id' => $catA->id,
            'name' => 'Zinger Burger',
            'description' => 'Crispy fried chicken burger',
            'price' => 650.00,
            'is_available' => true,
        ]);

        // Restaurant B
        $this->restaurantB = Business::create([
            'name' => 'Biryani King',
            'slug' => 'biryani-king',
            'type' => 'restaurant',
            'phone' => '+923009876543',
        ]);

        $custB = Customer::create([
            'business_id' => $this->restaurantB->id,
            'name' => 'Usman Tariq',
            'phone' => '+923009998877',
        ]);

        $this->convB = Conversation::create([
            'business_id' => $this->restaurantB->id,
            'customer_id' => $custB->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);
    }

    public function test_knowledge_source_indexing_generates_768_dim_vector_embeddings(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Delivery Policies',
            'type' => 'document',
            'config' => [
                'content' => 'Delivery is available in Qasimabad and Latifabad. Typical delivery time is 30 to 45 minutes.',
            ],
            'status' => 'pending',
        ]);

        /** @var KnowledgeIndexer $indexer */
        $indexer = app(KnowledgeIndexer::class);
        $res = $indexer->index($source);

        $this->assertEquals('completed', $res['status']);
        $this->assertEquals(1, $res['chunks_indexed']);

        $chunk = KnowledgeChunk::where('source_id', $source->id)->first();
        $this->assertNotNull($chunk);
        $this->assertEquals($this->restaurantA->id, $chunk->business_id);
        $this->assertIsArray($chunk->embedding);
        $this->assertCount(768, $chunk->embedding);
    }

    public function test_n8n_knowledge_index_result_callback_persists_chunks(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Branch Timings Document',
            'type' => 'document',
            'status' => 'indexing',
        ]);

        $dummyEmbedding = array_fill(0, 768, 0.035);

        $payload = [
            'source_id' => $source->id,
            'chunks' => [
                [
                    'chunk_index' => 0,
                    'content' => 'Our Autobahn branch opens at 1:00 PM and closes at 1:00 AM daily.',
                    'embedding' => $dummyEmbedding,
                    'metadata' => ['title' => 'Operating Hours'],
                ],
            ],
        ];

        $response = $this->postJson('/api/internal/v1/knowledge/index-result', $payload);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('chunks_indexed', 1);

        $source->refresh();
        $this->assertEquals('ready', $source->status);

        $this->assertDatabaseHas('knowledge_chunks', [
            'source_id' => $source->id,
            'business_id' => $this->restaurantA->id,
            'content' => 'Our Autobahn branch opens at 1:00 PM and closes at 1:00 AM daily.',
        ]);
    }

    public function test_real_rag_similarity_search_retrieves_semantically_similar_knowledge(): void
    {
        // 1. Ingest knowledge into Restaurant A
        $source = KnowledgeSource::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Delivery Coverage',
            'type' => 'document',
            'config' => [
                'content' => 'Delivery is available in Qasimabad and Latifabad. Typical delivery time is 30 to 45 minutes.',
            ],
        ]);
        app(KnowledgeIndexer::class)->index($source);

        // 2. Query with natural variation: "Qasimabad side delivery hojati hai?"
        $tokenA = $this->tokenService->generateToken($this->restaurantA->id, $this->convA->id);

        $response = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->postJson('/api/internal/v1/ai/tools/knowledge/search', [
                'query' => 'Qasimabad side delivery hojati hai?',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('results.0.source_type', 'vector_chunk');

        $result = $response->json('results.0');
        $this->assertStringContainsString('Qasimabad and Latifabad', $result['content']);
        $this->assertGreaterThan(0.20, $result['score']);
    }

    public function test_cross_tenant_rag_isolation_restaurant_b_never_sees_restaurant_a_knowledge(): void
    {
        // Ingest into Restaurant A
        $sourceA = KnowledgeSource::create([
            'business_id' => $this->restaurantA->id,
            'name' => 'Delivery Coverage',
            'type' => 'document',
            'config' => [
                'content' => 'Delivery is available in Qasimabad and Latifabad.',
            ],
        ]);
        app(KnowledgeIndexer::class)->index($sourceA);

        // Restaurant B asks the exact same question
        $tokenB = $this->tokenService->generateToken($this->restaurantB->id, $this->convB->id);

        $response = $this->withHeader('Authorization', "Bearer {$tokenB}")
            ->postJson('/api/internal/v1/ai/tools/knowledge/search', [
                'query' => 'Qasimabad side delivery hojati hai?',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('count', 0); // Must be zero results!
    }

    public function test_structured_catalog_search_returns_exact_database_price_not_rag(): void
    {
        $tokenA = $this->tokenService->generateToken($this->restaurantA->id, $this->convA->id);

        $response = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->postJson('/api/internal/v1/ai/tools/catalog/search', [
                'query' => 'zinger',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('items.0.name', 'Zinger Burger')
            ->assertJsonPath('items.0.price', 650);
    }
}
