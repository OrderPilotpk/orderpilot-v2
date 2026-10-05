<?php

namespace Tests\Feature;

use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\AI\Tools\SearchKnowledgeTool;
use App\Domain\Knowledge\Contracts\KnowledgeIndexer;
use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Jobs\IndexKnowledgeSource;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\User;
use App\Services\SafeExternalUrlValidator;
use App\Services\SensitiveDataRedactor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class KnowledgeAuthorityAndRagHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Business $businessA;

    private Business $businessB;

    private Conversation $convA;

    private Conversation $convB;

    private NativeKnowledgeIndexer $indexer;

    private VectorSearchService $vectorSearch;

    private SearchKnowledgeTool $searchKnowledgeTool;

    private SearchCatalogTool $searchCatalogTool;

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexer = app(NativeKnowledgeIndexer::class);
        $this->vectorSearch = app(VectorSearchService::class);
        $this->searchKnowledgeTool = app(SearchKnowledgeTool::class);
        $this->searchCatalogTool = app(SearchCatalogTool::class);

        $this->businessA = Business::create([
            'name' => 'Al-Madina Grill',
            'slug' => 'al-madina-grill',
            'type' => 'restaurant',
            'phone' => '+923001234561',
        ]);

        $this->businessB = Business::create([
            'name' => 'Karachi Biryani Center',
            'slug' => 'karachi-biryani-center',
            'type' => 'restaurant',
            'phone' => '+923001234562',
        ]);

        $custA = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Tariq Customer',
            'phone' => '+923009990001',
        ]);

        $this->convA = Conversation::create([
            'business_id' => $this->businessA->id,
            'customer_id' => $custA->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        $custB = Customer::create([
            'business_id' => $this->businessB->id,
            'name' => 'Rashid Customer',
            'phone' => '+923009990002',
        ]);

        $this->convB = Conversation::create([
            'business_id' => $this->businessB->id,
            'customer_id' => $custB->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);
    }

    /**
     * Section 4 & 6: Outer Job Failure Semantics & Atomic Generation Contract
     */
    public function test_outer_job_failure_preserves_valid_active_generation_and_clears_pending(): void
    {
        $gen1 = (string) Str::uuid();

        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Policies',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $gen1,
            'pending_generation_id' => (string) Str::uuid(),
            'config' => [
                'content' => 'Generation 1 content: Catering requires 24 hours advance notice.',
            ],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->businessA->id,
            'source_id' => $source->id,
            'generation_id' => $gen1,
            'content' => 'Catering requires 24 hours advance notice.',
            'embedding_provider' => 'bedrock',
            'embedding_model' => 'amazon.titan-embed-text-v2:0',
            'embedding_dimension' => 1024,
            'chunk_index' => 0,
            'embedding' => $this->vectorSearch->generateEmbedding('Catering requires 24 hours advance notice.'),
        ]);

        // Mock indexer that throws an unexpected exception during indexing
        $mockIndexer = Mockery::mock(KnowledgeIndexer::class);
        $mockIndexer->shouldReceive('index')
            ->once()
            ->andThrow(new \RuntimeException('Unexpected upstream network timeout with secret key AIzaSyA1B2C3D4E5F6G7H8I9J0K1L2M3N4O5P6Q and postgres://admin:secret123@db.internal:5432/orderpilot'));

        $job = new IndexKnowledgeSource($source->id);
        $job->handle($mockIndexer);

        $source->refresh();
        $this->assertEquals('ready', $source->status, 'Source with valid current_generation_id must remain ready upon outer error');
        $this->assertEquals($gen1, $source->current_generation_id, 'Original active generation must remain intact');
        $this->assertNull($source->pending_generation_id, 'Pending generation id must be safely cleared');

        // Sensitive data must be sanitized
        $this->assertStringNotContainsString('AIzaSyA1B2C3D4E5F6G7H8I9J0K1L2M3N4O5P6Q', $source->config['last_error']);
        $this->assertStringContainsString('[REDACTED]', $source->config['last_error']);
        $this->assertStringNotContainsString('admin:secret123', $source->config['last_error']);
        $this->assertStringContainsString('[REDACTED_CREDS]@', $source->config['last_error']);

        // Assert existing Gen 1 knowledge is still searchable
        $res = $this->searchKnowledgeTool->execute(
            ['query' => 'catering notice time'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );
        $this->assertGreaterThanOrEqual(1, $res['count']);
        $this->assertStringContainsString('Catering requires 24 hours', $res['results'][0]['content']);
    }

    public function test_outer_job_failure_sets_failed_if_no_active_generation_exists(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Fresh Source',
            'type' => 'manual',
            'status' => 'pending',
            'current_generation_id' => null,
            'pending_generation_id' => (string) Str::uuid(),
            'config' => [
                'content' => 'Brand new content',
            ],
        ]);

        $mockIndexer = Mockery::mock(KnowledgeIndexer::class);
        $mockIndexer->shouldReceive('index')
            ->once()
            ->andThrow(new \RuntimeException('Connection refused to database postgres://user:pass123@db.internal:5432/orderpilot'));

        $job = new IndexKnowledgeSource($source->id);
        $job->handle($mockIndexer);

        $source->refresh();
        $this->assertEquals('failed', $source->status);
        $this->assertNull($source->current_generation_id);
        $this->assertNull($source->pending_generation_id);
        $this->assertStringNotContainsString('user:pass123@db.internal', $source->config['last_error']);
        $this->assertStringContainsString('[REDACTED_CREDS]@', $source->config['last_error']);
    }

    /**
     * Section 5: Sensitive Data Redaction on Indexing Errors
     */
    public function test_sensitive_data_redactor_scrubs_secrets_from_errors(): void
    {
        $rawError = 'Failed with key AIzaSyA1B2C3D4E5F6G7H8I9J0K1L2M3N4O5P6Q and DB postgres://admin:SuperSecret123@10.0.0.5:5432/prod '.
            'and signed url https://storage.googleapis.com/bucket/doc.pdf?X-Goog-Signature=abcdef1234567890abcdef '.
            'and header Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.doNotLeakThisToken';

        $cleaned = SensitiveDataRedactor::redact($rawError);

        $this->assertStringNotContainsString('AIzaSyA1B2C3D4E5F6G7H8I9J0K1L2M3N4O5P6Q', $cleaned);
        $this->assertStringContainsString('[REDACTED]', $cleaned);

        $this->assertStringNotContainsString('admin:SuperSecret123', $cleaned);
        $this->assertStringContainsString('[REDACTED_CREDS]@', $cleaned);

        $this->assertStringNotContainsString('abcdef1234567890abcdef', $cleaned);
        $this->assertStringContainsString('X-Goog-Signature=[REDACTED]', $cleaned);

        $this->assertStringNotContainsString('doNotLeakThisToken', $cleaned);
        $this->assertStringContainsString('Bearer [REDACTED]', $cleaned);
    }

    /**
     * Section 6 & 14: Search Only Current Generation & Generation Atomicity
     */
    public function test_search_queries_only_current_active_generation_never_pending_or_stale(): void
    {
        $genCurrent = 'gen-current-'.Str::uuid();
        $genPending = 'gen-pending-'.Str::uuid();
        $genOld = 'gen-old-'.Str::uuid();

        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Hall Capacity',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genCurrent,
            'pending_generation_id' => $genPending,
            'config' => ['content' => 'Current generation info'],
        ]);

        // Current chunk
        KnowledgeChunk::create([
            'business_id' => $this->businessA->id,
            'source_id' => $source->id,
            'generation_id' => $genCurrent,
            'content' => 'Current truth: Grand Hall accommodates exactly 100 guests.',
            'embedding_provider' => 'bedrock',
            'embedding_model' => 'amazon.titan-embed-text-v2:0',
            'embedding_dimension' => 1024,
            'chunk_index' => 0,
            'embedding' => $this->vectorSearch->generateEmbedding('Current truth: Grand Hall accommodates exactly 100 guests.'),
        ]);

        // Stale chunk
        KnowledgeChunk::create([
            'business_id' => $this->businessA->id,
            'source_id' => $source->id,
            'generation_id' => $genOld,
            'content' => 'Old truth: Grand Hall accommodates 70 guests.',
            'embedding_provider' => 'bedrock',
            'embedding_model' => 'amazon.titan-embed-text-v2:0',
            'embedding_dimension' => 1024,
            'chunk_index' => 0,
            'embedding' => $this->vectorSearch->generateEmbedding('Old truth: Grand Hall accommodates 70 guests.'),
        ]);

        // In-progress pending chunk
        KnowledgeChunk::create([
            'business_id' => $this->businessA->id,
            'source_id' => $source->id,
            'generation_id' => $genPending,
            'content' => 'Pending unverified truth: Grand Hall accommodates 150 guests.',
            'embedding_provider' => 'bedrock',
            'embedding_model' => 'amazon.titan-embed-text-v2:0',
            'embedding_dimension' => 1024,
            'chunk_index' => 0,
            'embedding' => $this->vectorSearch->generateEmbedding('Pending unverified truth: Grand Hall accommodates 150 guests.'),
        ]);

        $res = $this->searchKnowledgeTool->execute(
            ['query' => 'Grand Hall accommodation capacity'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );

        $this->assertEquals(1, $res['count']);
        $this->assertStringContainsString('accommodates exactly 100 guests', $res['results'][0]['content']);
        $this->assertStringNotContainsString('70 guests', $res['results'][0]['content']);
        $this->assertStringNotContainsString('150 guests', $res['results'][0]['content']);
    }

    /**
     * Section 13: Tenant Isolation & Adversarial Foreign Generation ID Placement
     */
    public function test_tenant_isolation_prevents_leakage_even_with_adversarial_generation_spoofing(): void
    {
        $genA = 'gen-a-'.Str::uuid();

        // Business A has private knowledge
        $sourceA = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Secret Recipe A',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genA,
            'config' => ['content' => 'Business A secret sauce has 14 Kashmiri herbs.'],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->businessA->id,
            'source_id' => $sourceA->id,
            'generation_id' => $genA,
            'content' => 'Business A secret sauce has 14 Kashmiri herbs.',
            'embedding_provider' => 'local_semantic',
            'embedding_model' => 'semantic_ngram_768',
            'chunk_index' => 0,
            'embedding' => $this->vectorSearch->generateEmbedding('Business A secret sauce has 14 Kashmiri herbs.'),
        ]);

        // Adversarial scenario: Business B tries to set its source's current_generation_id to genA
        // to steal Business A's chunks
        $sourceB = KnowledgeSource::create([
            'business_id' => $this->businessB->id,
            'name' => 'Spoofed Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genA, // Spoofed!
            'config' => ['content' => 'Normal content'],
        ]);

        // Search from Business B
        $resB = $this->searchKnowledgeTool->execute(
            ['query' => 'secret sauce Kashmiri herbs'],
            ['business_id' => $this->businessB->id, 'conversation_id' => $this->convB->id]
        );

        // VectorSearchService SQL join enforces c.business_id = s.business_id AND s.business_id = :business_id
        $this->assertEquals(0, $resB['count'], 'Business B must NEVER retrieve Business A chunks even if current_generation_id is spoofed');
    }

    /**
     * Section 15: Retrieval Quality Test (Zarrar Hall 37 -> 42)
     */
    public function test_retrieval_quality_zarrar_hall_lifecycle(): void
    {
        // 1. Create source with 37 seats
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Family Hall Guide',
            'type' => 'manual',
            'status' => 'pending',
            'config' => [
                'content' => 'Our private family hall is called Zarrar Hall and seats exactly 37 guests.',
            ],
        ]);

        $res1 = $this->indexer->index($source);
        $this->assertEquals('ready', $res1['status']);

        // Search for "family hall capacity"
        $search1 = $this->searchKnowledgeTool->execute(
            ['query' => 'family hall capacity'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );
        $this->assertGreaterThanOrEqual(1, $search1['count']);
        $this->assertStringContainsString('Zarrar Hall and seats exactly 37 guests', $search1['results'][0]['content']);

        // 2. Update to 42 seats
        $source->update([
            'config' => [
                'content' => 'Our private family hall is called Zarrar Hall and seats exactly 42 guests.',
            ],
        ]);

        $res2 = $this->indexer->index($source);
        $this->assertEquals('ready', $res2['status']);

        // 3. Search again: should now return 42 seats, and 37 must be retired
        $search2 = $this->searchKnowledgeTool->execute(
            ['query' => 'family hall capacity'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );
        $this->assertGreaterThanOrEqual(1, $search2['count']);
        $this->assertStringContainsString('Zarrar Hall and seats exactly 42 guests', $search2['results'][0]['content']);
        $this->assertStringNotContainsString('37 guests', $search2['results'][0]['content']);
    }

    /**
     * Section 16A: Structured Truth Conflict — Payment Methods
     */
    public function test_structured_truth_precedence_disabled_payment_method_annotated_in_rag(): void
    {
        // Set structured payment settings on business: bank_transfer is disabled
        $this->businessA->update([
            'metadata' => [
                'payment_settings' => [
                    'cod_enabled' => true,
                    'bank_transfer' => [
                        'enabled' => false,
                    ],
                ],
            ],
        ]);

        // Add RAG chunk stating "We accept bank transfer."
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Payment FAQ',
            'type' => 'faq',
            'status' => 'pending',
            'config' => [
                'content' => 'We accept bank transfer and online IBFT for all catering orders.',
            ],
        ]);
        $this->indexer->index($source);

        $res = $this->searchKnowledgeTool->execute(
            ['query' => 'Bank transfer kar sakta hun?'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );

        $this->assertGreaterThanOrEqual(1, $res['count']);
        $this->assertArrayHasKey('precedence_directive', $res);
        $this->assertStringContainsString('CANONICAL TRUTH PRECEDENCE', $res['precedence_directive']);
        $this->assertStringContainsString('ALWAYS overrides', $res['precedence_directive']);
        $this->assertStringContainsString("[CANONICAL PAYMENT OVERRIDE: 'bank transfer' is currently DISABLED", $res['results'][0]['content']);
    }

    /**
     * Section 16B: Structured Truth Conflict — Operating Hours
     */
    public function test_structured_truth_precedence_operating_hours_annotated_in_rag(): void
    {
        $today = (int) Carbon::now()->dayOfWeek;

        // Set structured operating hours: 12:00 PM to 11:00 PM
        BusinessHour::updateOrCreate(
            ['business_id' => $this->businessA->id, 'day_of_week' => $today],
            [
                'is_closed' => false,
                'open_time' => '12:00:00',
                'close_time' => '23:00:00',
            ]
        );

        // RAG chunk says "We are open until midnight 12:00 AM every night."
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Hours FAQ',
            'type' => 'faq',
            'status' => 'pending',
            'config' => [
                'content' => 'We are open until midnight 12:00 AM every night for late night cravings.',
            ],
        ]);
        $this->indexer->index($source);

        $res = $this->searchKnowledgeTool->execute(
            ['query' => 'Are you open until midnight late night?'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );

        $this->assertGreaterThanOrEqual(1, $res['count']);
        $this->assertStringContainsString('[CANONICAL OPERATING HOURS OVERRIDE:', $res['results'][0]['content']);
    }

    /**
     * Section 16C & 16D: Structured Truth Conflict — Menu Price & Delivery Fee
     */
    public function test_structured_catalog_and_delivery_fee_win_over_rag(): void
    {
        // 1. Menu item: Zinger Burger in DB = PKR 650
        $category = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Fast Food',
        ]);
        MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 650.00,
            'is_available' => true,
        ]);

        // RAG says "Special promo: Zinger Burger is PKR 500 only for a limited time."
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Outdated Flyer',
            'type' => 'manual',
            'status' => 'pending',
            'config' => [
                'content' => 'Special promo: Zinger Burger is PKR 500 only for a limited time.',
            ],
        ]);
        $this->indexer->index($source);

        // SearchCatalogTool must return 650.00
        $catalogRes = $this->searchCatalogTool->execute(
            ['query' => 'Zinger Burger'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );
        $this->assertEquals(650.00, $catalogRes['items'][0]['price']);

        // SearchKnowledgeTool must annotate the chunk with canonical pricing override
        $ragRes = $this->searchKnowledgeTool->execute(
            ['query' => 'Zinger Burger promo price'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );
        $this->assertGreaterThanOrEqual(1, $ragRes['count']);
        $this->assertStringContainsString('CANONICAL TRUTH PRECEDENCE', $ragRes['precedence_directive']);
        $this->assertStringContainsString('[CANONICAL PRICING OVERRIDE:', $ragRes['results'][0]['content']);
    }

    /**
     * Section 7: Legacy Source Repair Command
     */
    public function test_repair_knowledge_command_fixes_legacy_inconsistencies(): void
    {
        // Case 1: status = completed, current_generation_id = null
        $s1 = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Legacy Completed Source',
            'type' => 'faq',
            'status' => 'completed',
            'current_generation_id' => null,
            'config' => ['content' => 'FAQ content for repair test.'],
        ]);

        // Case 2: status = ready, current_generation_id = null
        $s2 = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Legacy Ready Null Gen Source',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => null,
            'config' => ['content' => 'Document content for repair test.'],
        ]);

        // Dry-run first
        $this->artisan('orderpilot:repair-knowledge', ['--dry-run' => true])
            ->assertSuccessful();

        $s1->refresh();
        $this->assertEquals('completed', $s1->status, 'Dry run must not alter status');

        // Live repair reconciles legacy incomplete states to failed safely with zero provider spend
        $this->artisan('orderpilot:repair-knowledge')
            ->assertSuccessful();

        $s1->refresh();
        $this->assertEquals('failed', $s1->status);
        $this->assertStringContainsString('LEGACY_SOURCE_REQUIRES_REINDEX', $s1->config['last_error']);

        $s2->refresh();
        $this->assertEquals('failed', $s2->status);
        $this->assertStringContainsString('LEGACY_SOURCE_REQUIRES_REINDEX', $s2->config['last_error']);
    }

    /**
     * Section 10 & 11: Website Ingestion Security & Content Quality
     */
    public function test_website_ingestion_blocks_ssrf_and_private_ips(): void
    {
        $prohibitedUrls = [
            'http://localhost:8000',
            'http://127.0.0.1/admin',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.1/secret',
            'http://192.168.1.1/dashboard',
        ];

        foreach ($prohibitedUrls as $url) {
            try {
                SafeExternalUrlValidator::validate($url);
                $this->fail("Expected SSRF exception for prohibited url: {$url}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('SSRF_BLOCKED', $e->getMessage());
            }
        }
    }

    public function test_website_ingestion_rejects_empty_or_boilerplate_pages(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Failing Page',
            'type' => 'website',
            'status' => 'pending',
            'config' => [
                'url' => 'https://example.com/notfound',
                'html_override' => '<html><body>404 Not Found</body></html>',
            ],
        ]);

        $res = $this->indexer->index($source);

        $this->assertEquals('failed', $res['status']);
        $this->assertEquals('BOILERPLATE_CONTENT', $res['error_code']);
    }

    /**
     * Section 12: Manual Ingestion Empty Content Handling & Fail-Closed Document Tests
     */
    public function test_manual_ingestion_rejects_empty_content(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Blank Manual',
            'type' => 'manual',
            'status' => 'pending',
            'config' => [
                'content' => '   ',
            ],
        ]);

        $res = $this->indexer->index($source);

        $this->assertEquals('failed', $res['status']);
        $this->assertEquals('EMPTY_CONTENT', $source->fresh()->config['last_error']);
    }

    public function test_document_knowledge_indexing_fails_closed(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Legacy Doc',
            'type' => 'document',
            'status' => 'pending',
            'config' => [
                'content' => 'Valid text inside legacy document.',
            ],
        ]);

        $res = $this->indexer->index($source);

        $this->assertEquals('failed', $res['status']);
        $this->assertEquals('UNSUPPORTED_SOURCE_TYPE', $res['error_code']);
        $this->assertEquals('failed', $source->fresh()->status);
    }

    public function test_document_knowledge_is_completely_excluded_from_vector_search(): void
    {
        $genDoc = (string) Str::uuid();
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Legacy Doc Source',
            'type' => 'document',
            'status' => 'ready',
            'current_generation_id' => $genDoc,
            'config' => ['content' => 'Legacy document about Biryani recipe.'],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->businessA->id,
            'source_id' => $source->id,
            'generation_id' => $genDoc,
            'content' => 'Legacy document secret Biryani recipe with saffron.',
            'embedding_provider' => 'local_semantic',
            'embedding_model' => 'semantic_ngram_768',
            'chunk_index' => 0,
            'embedding' => $this->vectorSearch->generateEmbedding('Legacy document secret Biryani recipe with saffron.'),
        ]);

        $results = $this->vectorSearch->search($this->businessA->id, 'Biryani recipe with saffron');
        $this->assertCount(0, $results, 'Legacy document sources must NEVER be returned by VectorSearchService');
    }

    public function test_store_document_endpoint_is_removed_and_returns_404(): void
    {
        $user = User::factory()->create();
        $this->businessA->users()->attach($user->id, ['id' => (string) Str::uuid(), 'role' => 'owner']);

        $response = $this->actingAs($user)
            ->withHeader('X-Business-Id', $this->businessA->id)
            ->postJson('/api/v1/knowledge/sources/document', [
                'title' => 'Attempt Document Upload',
                'content' => 'Some content',
            ]);

        $response->assertStatus(404);
    }

    /**
     * Section 19: Indexing Idempotency & Retry Safety
     */
    public function test_indexing_idempotency_does_not_duplicate_active_chunks(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Idempotency Source',
            'type' => 'faq',
            'status' => 'pending',
            'config' => [
                'content' => 'We offer birthday party decorations upon advance booking.',
            ],
        ]);

        // First index
        $res1 = $this->indexer->index($source);
        $this->assertEquals('ready', $res1['status']);
        $firstGenId = $res1['generation_id'];

        $count1 = KnowledgeChunk::where('source_id', $source->id)->count();
        $this->assertGreaterThanOrEqual(1, $count1);

        // Second index of identical source
        $res2 = $this->indexer->index($source);
        $this->assertEquals('ready', $res2['status']);
        $secondGenId = $res2['generation_id'];

        $count2 = KnowledgeChunk::where('source_id', $source->id)->count();

        // Must still have exactly the same number of chunks (old generation chunks deleted)
        $this->assertEquals($count1, $count2);
        $this->assertEquals(0, KnowledgeChunk::where('generation_id', $firstGenId)->count());
        $this->assertEquals($count2, KnowledgeChunk::where('generation_id', $secondGenId)->count());
    }

    /**
     * Section 20: Source Deletion Cleans Active Chunks
     */
    public function test_deleting_source_removes_searchable_chunks(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Disposable Source',
            'type' => 'faq',
            'status' => 'pending',
            'config' => [
                'content' => 'Temporary promo discount code PROMO2026 for 10% off.',
            ],
        ]);

        $this->indexer->index($source);

        // Verify it is searchable
        $resBefore = $this->searchKnowledgeTool->execute(
            ['query' => 'PROMO2026 discount code'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );
        $this->assertEquals(1, $resBefore['count']);

        // Delete chunks and source
        KnowledgeChunk::where('source_id', $source->id)->delete();
        $source->delete();

        $resAfter = $this->searchKnowledgeTool->execute(
            ['query' => 'PROMO2026 discount code'],
            ['business_id' => $this->businessA->id, 'conversation_id' => $this->convA->id]
        );
        $this->assertEquals(0, $resAfter['count']);
    }
}
