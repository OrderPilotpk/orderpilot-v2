<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_provider_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('ai_run_id')->nullable()->constrained('ai_runs')->nullOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider')->default('gemini');
            $table->string('call_type')->default('generate_content');
            $table->string('provider_mode')->nullable();
            $table->string('requested_model');
            $table->string('actual_model')->nullable();
            $table->string('response_id')->nullable();
            $table->unsignedInteger('turn_index')->nullable();
            $table->unsignedInteger('attempt_index')->nullable();
            $table->string('status');
            $table->unsignedInteger('http_status')->nullable();
            $table->string('provider_error_code')->nullable();
            $table->text('provider_error_message')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->unsignedBigInteger('thinking_tokens')->nullable();
            $table->unsignedBigInteger('cached_input_tokens')->nullable();
            $table->unsignedBigInteger('tool_use_prompt_tokens')->nullable();
            $table->unsignedBigInteger('audio_input_tokens')->nullable();
            $table->unsignedBigInteger('audio_output_tokens')->nullable();
            $table->unsignedBigInteger('total_tokens')->nullable();
            $table->json('raw_usage_metadata')->nullable();
            $table->json('raw_response_metadata')->nullable();
            $table->foreignUuid('pricing_version_id')->nullable()->constrained('ai_model_pricing_versions')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'created_at']);
            $table->index(['ai_run_id', 'turn_index', 'attempt_index']);
            $table->index(['provider', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_provider_calls');
    }
};
