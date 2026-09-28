<?php

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const BACKFILL_BATCH_SIZE = 100;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $extensionExists = (bool) (DB::selectOne("SELECT EXISTS(SELECT 1 FROM pg_extension WHERE extname = 'vector') as exists")?->exists ?? false);

        if (! $extensionExists) {
            try {
                DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Pgvector extension creation notice: ' . $e->getMessage());
            }
        }

        if (! Schema::hasColumn('knowledge_chunks', 'embedding_vector')) {
            DB::statement('ALTER TABLE knowledge_chunks ADD COLUMN embedding_vector vector(768) NULL');
        }

        $this->backfillCompatibleVectors();

        DB::statement('CREATE INDEX IF NOT EXISTS knowledge_chunks_retrieval_filter_idx
            ON knowledge_chunks (business_id, generation_id, embedding_provider, embedding_model)
            WHERE embedding_vector IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS knowledge_chunks_embedding_vector_hnsw_idx
            ON knowledge_chunks USING hnsw (embedding_vector vector_cosine_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS knowledge_sources_retrieval_generation_idx
            ON knowledge_sources (business_id, current_generation_id, type, status)');
        DB::statement("CREATE INDEX IF NOT EXISTS knowledge_faqs_simple_fts_gin_idx
            ON knowledge_faqs USING gin (to_tsvector('simple', coalesce(question, '') || ' ' || coalesce(answer, '')))");
    }

    private function backfillCompatibleVectors(): void
    {
        $lastId = null;

        while (true) {
            $query = DB::table('knowledge_chunks as chunks')
                ->join('knowledge_sources as sources', 'chunks.source_id', '=', 'sources.id')
                ->whereNull('chunks.embedding_vector')
                ->where('chunks.embedding_provider', 'gemini')
                ->where('chunks.embedding_model', GeminiEmbeddingClient::DEFAULT_MODEL)
                ->whereNotNull('chunks.generation_id')
                ->whereColumn('chunks.generation_id', 'sources.current_generation_id')
                ->whereColumn('chunks.business_id', 'sources.business_id')
                ->whereNotIn('sources.type', ['document'])
                ->when($lastId !== null, fn ($builder) => $builder->where('chunks.id', '>', $lastId))
                ->orderBy('chunks.id');

            $rows = $query->limit(self::BACKFILL_BATCH_SIZE)->get(['chunks.id', 'chunks.embedding']);

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $vector = $this->decodeCompatibleVector($row->embedding);
                if ($vector === null) {
                    continue;
                }

                DB::update(
                    'UPDATE knowledge_chunks SET embedding_vector = CAST(? AS vector) WHERE id = ? AND embedding_vector IS NULL',
                    [$this->toVectorLiteral($vector), $row->id]
                );
            }

            $lastId = $rows->last()->id;
        }
    }

    private function decodeCompatibleVector(mixed $raw): ?array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($decoded) || count($decoded) !== GeminiEmbeddingClient::VECTOR_DIMENSION) {
            return null;
        }

        foreach ($decoded as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                return null;
            }
        }

        return array_map(static fn ($value): float => (float) $value, $decoded);
    }

    private function toVectorLiteral(array $vector): string
    {
        return '[' . implode(',', array_map(static fn (float $value): string => sprintf('%.17g', $value), $vector)) . ']';
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS knowledge_faqs_simple_fts_gin_idx');
        DB::statement('DROP INDEX IF EXISTS knowledge_sources_retrieval_generation_idx');
        DB::statement('DROP INDEX IF EXISTS knowledge_chunks_embedding_vector_hnsw_idx');
        DB::statement('DROP INDEX IF EXISTS knowledge_chunks_retrieval_filter_idx');

        if (Schema::hasColumn('knowledge_chunks', 'embedding_vector')) {
            DB::statement('ALTER TABLE knowledge_chunks DROP COLUMN embedding_vector');
        }
    }
};
