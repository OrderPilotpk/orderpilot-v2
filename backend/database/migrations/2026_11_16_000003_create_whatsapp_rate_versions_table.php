<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5 (plan §6.1): Meta's price per DELIVERED message, by recipient market (international calling code) and pricing
 * category, effective from a time. Entered by a SuperAdmin from Meta's published rate card, with the source recorded. Never
 * hard-coded. Append-only: a new rate is a new row with a later effective_from.
 *
 * Used only to ESTIMATE Meta cost from captured billing evidence. It is not an invoice and never charges anyone.
 *
 * Additive; rollback drops this table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_rate_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('market', 4);
            $table->string('category', 32);
            $table->char('currency', 3);
            $table->decimal('rate', 24, 12);
            $table->timestamp('effective_from');
            $table->string('source_reference', 255);
            $table->text('notes')->nullable();
            $table->string('recorded_by_id', 64);
            $table->timestamp('created_at');

            $table->unique(['market', 'category', 'effective_from'], 'wa_rate_market_category_effective_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_rate_versions');
    }
};
