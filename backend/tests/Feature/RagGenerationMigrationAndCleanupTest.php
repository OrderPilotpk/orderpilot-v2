<?php

namespace Tests\Feature;

use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Models\Business;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class RagGenerationMigrationAndCleanupTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private KnowledgeSource $source;
    private NativeKnowledgeIndexer $indexer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->indexer = app(NativeKnowledgeIndexer::class);

        $this->business = Business::create([
            'name' => 'Knowledge Test Restaurant',
            'slug' => 'knowledge-test-restaurant',
            'type' => 'restaurant',
            'phone' => '+923001119988',
        ]);

        $this->source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'FAQ Source',
            'type' => 'faq',
            'status' => 'ready',
            'current_generation_id' => (string) Str::uuid(),
            'config' => [
                'content' => 'We are open from 11am to 11pm every day.',
            ],
        ]);
    }

    public function test_migration_ensures_column_exists_on_fresh_db(): void
    {
        $this->assertTrue(
            Schema::hasColumn('knowledge_sources', 'pending_generation_id'),
            'knowledge_sources must have pending_generation_id column'
        );
    }

    public function test_forward_migration_idempotent_repair_on_existing_db(): void
    {
        // Simulate existing database where column is absent
        Schema::table('knowledge_sources', function (Blueprint $table) {
            $table->dropColumn('pending_generation_id');
        });

        $this->assertFalse(Schema::hasColumn('knowledge_sources', 'pending_generation_id'));

        // Run forward repair migration
        $migration = require database_path('migrations/2026_09_19_030000_ensure_pending_generation_id_on_knowledge_sources_table.php');
        $migration->up();

        $this->assertTrue(
            Schema::hasColumn('knowledge_sources', 'pending_generation_id'),
            'pending_generation_id column must be restored safely by forward migration'
        );

        // Run it second time to verify idempotency
        $migration->up();
        $this->assertTrue(Schema::hasColumn('knowledge_sources', 'pending_generation_id'));
    }

    public function test_native_indexing_successful_activation_clears_pending_and_sets_ready(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Hours Source',
            'type' => 'document',
            'status' => 'pending',
            'config' => [
                'content' => 'We are open from 11am to 11pm every day for dine-in and takeaway.',
            ],
        ]);

        $res = $this->indexer->index($source);

        $this->assertEquals('ready', $res['status']);
        $source->refresh();
        $this->assertEquals('ready', $source->status);
        $this->assertEquals($res['generation_id'], $source->current_generation_id);
        $this->assertNull($source->pending_generation_id, 'pending_generation_id must be null on success');

        $this->assertDatabaseHas('knowledge_chunks', [
            'source_id' => $source->id,
            'generation_id' => $res['generation_id'],
        ]);
    }

    public function test_native_indexing_failed_generation_preserves_current_generation_and_clears_pending(): void
    {
        $previousGenId = (string) Str::uuid();

        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Failing Source',
            'type' => 'document',
            'status' => 'ready',
            'current_generation_id' => $previousGenId,
            'config' => [
                'content' => '   ', // Empty content triggers failure
            ],
        ]);

        $res = $this->indexer->index($source);

        $this->assertEquals('failed', $res['status']);
        $source->refresh();
        // Preserves previous current generation and ready state
        $this->assertEquals($previousGenId, $source->current_generation_id);
        $this->assertEquals('ready', $source->status);
        $this->assertNull($source->pending_generation_id, 'pending_generation_id must be cleared on failure');
        $this->assertEquals('EMPTY_CONTENT', $source->config['last_error'] ?? null);
    }

    public function test_native_indexing_retires_old_generation_chunks_only_after_new_generation_succeeds(): void
    {
        $genA = 'gen-A-' . Str::uuid();

        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Branch Info',
            'type' => 'document',
            'status' => 'ready',
            'current_generation_id' => $genA,
            'config' => [
                'content' => 'Generation A: Original branch content for testing.',
            ],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genA,
            'content' => 'Generation A content',
            'embedding_provider' => 'local_semantic',
            'embedding_model' => 'semantic_ngram_768',
            'chunk_index' => 0,
            'embedding' => array_fill(0, 768, 0.01),
        ]);

        $this->assertEquals(1, KnowledgeChunk::where('generation_id', $genA)->count());

        // Update content and re-index to create Generation B
        $source->update([
            'config' => [
                'content' => 'Generation B: Newly updated branch timing and policies.',
            ],
        ]);

        $res = $this->indexer->index($source);

        $this->assertEquals('ready', $res['status']);
        $newGenId = $res['generation_id'];
        $this->assertNotEquals($genA, $newGenId);

        $source->refresh();
        $this->assertEquals($newGenId, $source->current_generation_id);
        $this->assertNull($source->pending_generation_id);

        // Old Gen A chunks must be deleted
        $this->assertEquals(0, KnowledgeChunk::where('generation_id', $genA)->count());
        // New Gen B chunks must exist
        $this->assertGreaterThan(0, KnowledgeChunk::where('generation_id', $newGenId)->count());
    }

    public function test_native_indexing_failed_new_generation_preserves_old_generation_chunks(): void
    {
        $genA = 'gen-A-' . Str::uuid();

        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Menu Guide',
            'type' => 'document',
            'status' => 'ready',
            'current_generation_id' => $genA,
            'config' => [
                'content' => 'Generation A: Menu guide content.',
            ],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genA,
            'content' => 'Generation A menu guide',
            'embedding_provider' => 'local_semantic',
            'embedding_model' => 'semantic_ngram_768',
            'chunk_index' => 0,
            'embedding' => array_fill(0, 768, 0.01),
        ]);

        // Attempt to re-index with invalid empty content
        $source->update([
            'config' => [
                'content' => '',
            ],
        ]);

        $res = $this->indexer->index($source);
        $this->assertEquals('failed', $res['status']);

        $source->refresh();
        // Gen A is still current
        $this->assertEquals($genA, $source->current_generation_id);
        $this->assertEquals('ready', $source->status);
        $this->assertNull($source->pending_generation_id);

        // Gen A chunks remain untouched!
        $this->assertEquals(1, KnowledgeChunk::where('generation_id', $genA)->count());
    }
}
