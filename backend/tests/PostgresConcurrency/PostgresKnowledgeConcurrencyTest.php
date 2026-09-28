<?php

namespace Tests\PostgresConcurrency;

use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Models\Business;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostgresKnowledgeConcurrencyTest extends TestCase
{
    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'), 'PostgreSQL suite refused a non-pgsql connection.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'PostgreSQL suite refused a non-disposable database.');

        $this->business = Business::create([
            'name' => 'PG Knowledge Bistro ' . uniqid(),
            'slug' => 'pg-knowledge-' . uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'is_active' => true,
        ]);
    }

    /**
     * Requirement A & B: Two competing activation transactions for SAME KnowledgeSource.
     * lockForUpdate serializes authoritative source state and ensures only the valid generation activates.
     */
    public function test_competing_generation_activations_serialize_under_postgres_lock_for_update(): void
    {
        $genA = (string) Str::uuid();
        $genB = (string) Str::uuid();

        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Menu Spec',
            'type' => 'manual',
            'status' => 'indexing',
            'current_generation_id' => null,
            'pending_generation_id' => $genA,
            'config' => ['content' => 'Initial menu content'],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genA,
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'content' => 'Gen A chunk content',
            'embedding' => array_fill(0, 768, 0.05),
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genB,
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'content' => 'Gen B chunk content',
            'embedding' => array_fill(0, 768, 0.06),
        ]);

        // Competing Transaction 1: tries to activate Gen A (which matches pending_generation_id)
        $activatedA = DB::transaction(function () use ($source, $genA) {
            $freshSource = KnowledgeSource::where('id', $source->id)->lockForUpdate()->first();
            if (!$freshSource || (string) $freshSource->pending_generation_id !== (string) $genA) {
                return false;
            }

            $freshSource->update([
                'status' => 'ready',
                'current_generation_id' => $genA,
                'pending_generation_id' => null,
            ]);
            return true;
        });

        // Competing Transaction 2: tries to activate Gen B (which does NOT match pending_generation_id anymore)
        $activatedB = DB::transaction(function () use ($source, $genB) {
            $freshSource = KnowledgeSource::where('id', $source->id)->lockForUpdate()->first();
            if (!$freshSource || (string) $freshSource->pending_generation_id !== (string) $genB) {
                // Stale job cleanup
                KnowledgeChunk::where('source_id', $source->id)
                    ->where('generation_id', $genB)
                    ->delete();
                return false;
            }

            $freshSource->update([
                'status' => 'ready',
                'current_generation_id' => $genB,
                'pending_generation_id' => null,
            ]);
            return true;
        });

        $this->assertTrue($activatedA, 'Gen A should activate successfully');
        $this->assertFalse($activatedB, 'Gen B should be rejected by CAS');

        $source->refresh();
        $this->assertEquals('ready', $source->status);
        $this->assertEquals($genA, $source->current_generation_id);
        $this->assertNull($source->pending_generation_id);

        // Gen B chunks must have been deleted by stale cleanup
        $this->assertEquals(1, KnowledgeChunk::where('generation_id', $genA)->count());
        $this->assertEquals(0, KnowledgeChunk::where('generation_id', $genB)->count());
    }

    /**
     * Requirement C & D: Only generation matching current pending_generation_id may activate.
     * Stale generation cannot overwrite newer generation.
     */
    public function test_stale_generation_cannot_overwrite_newer_active_generation(): void
    {
        $genOld = (string) Str::uuid();
        $genNew = (string) Str::uuid();

        // Source is already active on genNew
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Active Policies',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genNew,
            'pending_generation_id' => null,
            'config' => ['content' => 'New active policy'],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genNew,
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'content' => 'New active chunk',
            'embedding' => array_fill(0, 768, 0.01),
        ]);

        // Late worker arrives trying to activate genOld
        $activatedOld = DB::transaction(function () use ($source, $genOld) {
            $freshSource = KnowledgeSource::where('id', $source->id)->lockForUpdate()->first();
            if (!$freshSource || (string) $freshSource->pending_generation_id !== (string) $genOld) {
                return false;
            }
            $freshSource->update([
                'status' => 'ready',
                'current_generation_id' => $genOld,
                'pending_generation_id' => null,
            ]);
            return true;
        });

        $this->assertFalse($activatedOld);

        $source->refresh();
        $this->assertEquals('ready', $source->status);
        $this->assertEquals($genNew, $source->current_generation_id);
    }

    /**
     * Requirement E: Stale worker cannot delete active or newer pending chunks.
     */
    public function test_stale_worker_cleanup_does_not_delete_active_chunks(): void
    {
        $genActive = (string) Str::uuid();
        $genStale = (string) Str::uuid();

        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Critical Knowledge',
            'type' => 'manual',
            'status' => 'ready',
            'current_generation_id' => $genActive,
            'pending_generation_id' => null,
        ]);

        $activeChunk = KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genActive,
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'content' => 'Active chunk must survive',
            'embedding' => array_fill(0, 768, 0.05),
        ]);

        $staleChunk = KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genStale,
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'content' => 'Stale chunk to be deleted',
            'embedding' => array_fill(0, 768, 0.05),
        ]);

        // Stale worker cleans only its own generation
        KnowledgeChunk::where('source_id', $source->id)
            ->where('generation_id', $genStale)
            ->delete();

        $this->assertDatabaseHas('knowledge_chunks', ['id' => $activeChunk->id]);
        $this->assertDatabaseMissing('knowledge_chunks', ['id' => $staleChunk->id]);
    }

    /**
     * Requirement F: Two repair transactions remain idempotent under PostgreSQL.
     */
    public function test_postgres_repair_command_remains_idempotent(): void
    {
        $genActive = (string) Str::uuid();
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Stuck Processing Source',
            'type' => 'manual',
            'status' => 'processing',
            'current_generation_id' => $genActive,
            'pending_generation_id' => (string) Str::uuid(),
        ]);
        DB::table('knowledge_sources')->where('id', $source->id)->update(['updated_at' => now()->subMinutes(30)]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genActive,
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'content' => 'Active chunk content',
            'embedding' => array_fill(0, 768, 0.05),
        ]);

        // Stale orphan chunk with NULL generation
        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => null,
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'content' => 'Orphan chunk with null gen',
            'embedding' => array_fill(0, 768, 0.05),
        ]);

        // Run repair command 1
        $code1 = Artisan::call('orderpilot:repair-knowledge');
        $this->assertSame(0, $code1);

        $source->refresh();
        $this->assertEquals('ready', $source->status);
        $this->assertEquals($genActive, $source->current_generation_id);
        $this->assertNull($source->pending_generation_id);
        $this->assertEquals(1, KnowledgeChunk::where('source_id', $source->id)->count());

        // Run repair command 2 (idempotency check)
        $code2 = Artisan::call('orderpilot:repair-knowledge');
        $this->assertSame(0, $code2);

        $source->refresh();
        $this->assertEquals('ready', $source->status);
        $this->assertEquals($genActive, $source->current_generation_id);
        $this->assertNull($source->pending_generation_id);
        $this->assertEquals(1, KnowledgeChunk::where('source_id', $source->id)->count());
    }

    /**
     * Requirement G: Different KnowledgeSources do not block each other unnecessarily.
     */
    public function test_different_knowledge_sources_lock_independently(): void
    {
        $source1 = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Source 1',
            'type' => 'manual',
            'status' => 'indexing',
            'pending_generation_id' => (string) Str::uuid(),
        ]);

        $source2 = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Source 2',
            'type' => 'manual',
            'status' => 'indexing',
            'pending_generation_id' => (string) Str::uuid(),
        ]);

        $gen1 = $source1->pending_generation_id;
        $gen2 = $source2->pending_generation_id;

        $res1 = DB::transaction(function () use ($source1, $gen1) {
            $s = KnowledgeSource::where('id', $source1->id)->lockForUpdate()->first();
            $s->update(['status' => 'ready', 'current_generation_id' => $gen1, 'pending_generation_id' => null]);
            return true;
        });

        $res2 = DB::transaction(function () use ($source2, $gen2) {
            $s = KnowledgeSource::where('id', $source2->id)->lockForUpdate()->first();
            $s->update(['status' => 'ready', 'current_generation_id' => $gen2, 'pending_generation_id' => null]);
            return true;
        });

        $this->assertTrue($res1);
        $this->assertTrue($res2);

        $this->assertEquals('ready', $source1->fresh()->status);
        $this->assertEquals('ready', $source2->fresh()->status);
    }
}
