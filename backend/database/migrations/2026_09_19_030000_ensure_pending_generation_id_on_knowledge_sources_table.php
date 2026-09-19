<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Forward-safe migration to ensure knowledge_sources.pending_generation_id
     * exists on existing deployed databases where 210200 was migrated.
     */
    public function up(): void
    {
        if (Schema::hasTable('knowledge_sources')) {
            Schema::table('knowledge_sources', function (Blueprint $table) {
                if (!Schema::hasColumn('knowledge_sources', 'pending_generation_id')) {
                    $table->uuid('pending_generation_id')->nullable()->after('current_generation_id');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('knowledge_sources')) {
            Schema::table('knowledge_sources', function (Blueprint $table) {
                if (Schema::hasColumn('knowledge_sources', 'pending_generation_id')) {
                    $table->dropColumn('pending_generation_id');
                }
            });
        }
    }
};
