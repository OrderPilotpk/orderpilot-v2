<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_ai_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('provider')->default('gemini');
            $table->string('provider_mode')->default('managed');
            $table->foreignUuid('selected_model_id')->nullable()->constrained('ai_models')->nullOnDelete();
            $table->string('configured_by_type')->default('system');
            $table->foreignUuid('configured_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('connection_status')->default('unverified');
            $table->timestamp('last_verified_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('business_id');
            $table->index(['provider', 'provider_mode']);
            $table->index(['selected_model_id']);
        });

        Schema::create('business_ai_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('provider')->default('gemini');
            $table->string('credential_type')->default('api_key');
            $table->text('encrypted_secret');
            $table->string('key_last_four', 4)->nullable();
            $table->string('status')->default('unverified');
            $table->timestamp('verified_at')->nullable();
            $table->string('configured_by_type')->default('owner');
            $table->foreignUuid('configured_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamps();

            $table->unique('business_id');
            $table->index(['provider', 'status']);
        });

        Schema::create('business_ai_billing_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('billing_type')->default('prepaid');
            $table->string('currency', 3)->default('PKR');
            $table->unsignedBigInteger('postpaid_spend_limit_minor')->nullable();
            $table->boolean('hard_stop_enabled')->default(true);
            $table->json('alert_thresholds')->nullable();
            $table->string('managed_fee_mode')->default('global');
            $table->decimal('managed_fee_percent', 7, 3)->nullable();
            $table->unsignedTinyInteger('billing_cycle_anchor')->nullable();
            $table->timestamps();

            $table->unique('business_id');
            $table->index(['billing_type', 'currency']);
        });

        Schema::create('business_ai_budget_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('entry_type');
            $table->bigInteger('amount_minor');
            $table->string('currency', 3)->default('PKR');
            $table->text('notes')->nullable();
            $table->string('created_by_type')->default('super_admin');
            $table->foreignUuid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'created_at']);
            $table->index(['business_id', 'entry_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_ai_budget_entries');
        Schema::dropIfExists('business_ai_billing_settings');
        Schema::dropIfExists('business_ai_credentials');
        Schema::dropIfExists('business_ai_settings');
    }
};
