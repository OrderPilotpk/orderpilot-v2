<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 of a menu image import: after the items are read, a text-only AI call suggests the "details for the assistant" of each item.
 * Progress (enriched of total) and its own notice, kept apart from error_code so a failed enrichment never looks like a failed read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_image_imports', function (Blueprint $table) {
            $table->unsignedInteger('enrich_total')->default(0)->after('categories_count');
            $table->unsignedInteger('enriched_count')->default(0)->after('enrich_total');
            $table->string('enrich_error_code', 40)->nullable()->after('enriched_count');   // enrich_failed | enrich_partial
        });
    }

    public function down(): void
    {
        Schema::table('menu_image_imports', function (Blueprint $table) {
            $table->dropColumn(['enrich_total', 'enriched_count', 'enrich_error_code']);
        });
    }
};
