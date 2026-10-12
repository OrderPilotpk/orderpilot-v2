<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_models', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider')->default('gemini');
            $table->string('provider_model_id');
            $table->string('display_name');
            $table->string('tier')->nullable();
            $table->string('status')->default('active');
            $table->boolean('enabled_for_businesses')->default(true);
            $table->boolean('is_default')->default(false);
            $table->json('capabilities')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_model_id']);
            $table->index(['provider', 'status']);
        });

        Schema::create('ai_model_pricing_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ai_model_id')->constrained('ai_models')->restrictOnDelete();
            $table->string('version');
            $table->string('currency', 3)->default('USD');
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->string('status')->default('active');
            $table->json('pricing_data');
            $table->string('source_url')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['ai_model_id', 'version']);
            $table->index(['ai_model_id', 'effective_from']);
            $table->index(['status', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_model_pricing_versions');
        Schema::dropIfExists('ai_models');
    }
};
