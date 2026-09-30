<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_configuration_audits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->nullable()->constrained('businesses')->nullOnDelete();
            $table->string('action', 80);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });

        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->index(['business_id', 'provider_mode', 'created_at'], 'ai_calls_business_mode_created_idx');
            $table->index(['actual_model', 'status', 'created_at'], 'ai_calls_model_status_created_idx');
            $table->index(['metering_state', 'financial_status', 'created_at'], 'ai_calls_metering_financial_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->dropIndex('ai_calls_business_mode_created_idx');
            $table->dropIndex('ai_calls_model_status_created_idx');
            $table->dropIndex('ai_calls_metering_financial_created_idx');
        });
        Schema::dropIfExists('ai_configuration_audits');
    }
};
