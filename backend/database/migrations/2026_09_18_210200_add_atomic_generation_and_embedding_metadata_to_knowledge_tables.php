<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_sources', function (Blueprint $table) {
            if (!Schema::hasColumn('knowledge_sources', 'current_generation_id')) {
                $table->uuid('current_generation_id')->nullable()->after('status');
            }
            if (!Schema::hasColumn('knowledge_sources', 'pending_generation_id')) {
                $table->uuid('pending_generation_id')->nullable()->after('current_generation_id');
            }
        });

        Schema::table('knowledge_chunks', function (Blueprint $table) {
            if (!Schema::hasColumn('knowledge_chunks', 'generation_id')) {
                $table->uuid('generation_id')->nullable()->after('source_id');
            }
            if (!Schema::hasColumn('knowledge_chunks', 'embedding_provider')) {
                $table->string('embedding_provider')->default('local_semantic')->after('chunk_index');
            }
            if (!Schema::hasColumn('knowledge_chunks', 'embedding_model')) {
                $table->string('embedding_model')->default('local-768')->after('embedding_provider');
            }
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_chunks', function (Blueprint $table) {
            if (Schema::hasColumn('knowledge_chunks', 'embedding_model')) {
                $table->dropColumn('embedding_model');
            }
            if (Schema::hasColumn('knowledge_chunks', 'embedding_provider')) {
                $table->dropColumn('embedding_provider');
            }
            if (Schema::hasColumn('knowledge_chunks', 'generation_id')) {
                $table->dropColumn('generation_id');
            }
        });

        Schema::table('knowledge_sources', function (Blueprint $table) {
            if (Schema::hasColumn('knowledge_sources', 'current_generation_id')) {
                $table->dropColumn('current_generation_id');
            }
        });
    }
};
