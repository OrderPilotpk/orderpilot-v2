<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            $extensionExists = (bool) (DB::selectOne("SELECT EXISTS(SELECT 1 FROM pg_extension WHERE extname = 'vector') as exists")?->exists ?? false);
            if (! $extensionExists) {
                try {
                    DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Pgvector extension creation notice: '.$e->getMessage());
                }
            }

            if (! Schema::hasColumn('knowledge_chunks', 'embedding_dimension')) {
                DB::statement('ALTER TABLE knowledge_chunks ADD COLUMN embedding_dimension INTEGER NULL');
            }

            if (! Schema::hasColumn('knowledge_chunks', 'embedding_vector_1024')) {
                DB::statement('ALTER TABLE knowledge_chunks ADD COLUMN embedding_vector_1024 vector(1024) NULL');
            }

            // Backfill existing compatible 768 rows with embedding_dimension = 768
            DB::statement("UPDATE knowledge_chunks SET embedding_dimension = 768 WHERE embedding_dimension IS NULL AND (embedding_vector IS NOT NULL OR embedding_provider = 'gemini' OR embedding_provider = 'local_semantic')");

            DB::statement('CREATE INDEX IF NOT EXISTS knowledge_chunks_retrieval_1024_filter_idx
                ON knowledge_chunks (business_id, generation_id, embedding_provider, embedding_model, embedding_dimension)
                WHERE embedding_vector_1024 IS NOT NULL');

            DB::statement('CREATE INDEX IF NOT EXISTS knowledge_chunks_embedding_vector_1024_hnsw_idx
                ON knowledge_chunks USING hnsw (embedding_vector_1024 vector_cosine_ops)');
        } else {
            Schema::table('knowledge_chunks', function (Blueprint $table) {
                if (! Schema::hasColumn('knowledge_chunks', 'embedding_dimension')) {
                    $table->integer('embedding_dimension')->nullable();
                }
                if (! Schema::hasColumn('knowledge_chunks', 'embedding_vector_1024')) {
                    $table->text('embedding_vector_1024')->nullable();
                }
            });

            DB::statement("UPDATE knowledge_chunks SET embedding_dimension = 768 WHERE embedding_dimension IS NULL AND (embedding_provider = 'gemini' OR embedding_provider = 'local_semantic' OR embedding_provider IS NULL)");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS knowledge_chunks_embedding_vector_1024_hnsw_idx');
            DB::statement('DROP INDEX IF EXISTS knowledge_chunks_retrieval_1024_filter_idx');

            if (Schema::hasColumn('knowledge_chunks', 'embedding_vector_1024')) {
                DB::statement('ALTER TABLE knowledge_chunks DROP COLUMN embedding_vector_1024');
            }
            if (Schema::hasColumn('knowledge_chunks', 'embedding_dimension')) {
                DB::statement('ALTER TABLE knowledge_chunks DROP COLUMN embedding_dimension');
            }
        } else {
            Schema::table('knowledge_chunks', function (Blueprint $table) {
                if (Schema::hasColumn('knowledge_chunks', 'embedding_vector_1024')) {
                    $table->dropColumn('embedding_vector_1024');
                }
                if (Schema::hasColumn('knowledge_chunks', 'embedding_dimension')) {
                    $table->dropColumn('embedding_dimension');
                }
            });
        }
    }
};
