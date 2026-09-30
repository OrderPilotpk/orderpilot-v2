<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_billing_pricing_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('billing_model', 40);
            $table->unsignedInteger('rate_basis_points');
            $table->unsignedBigInteger('minimum_fee_minor')->nullable();
            $table->unsignedBigInteger('maximum_fee_minor')->nullable();
            $table->json('billable_sources');
            $table->json('eligible_value_components');
            $table->string('discount_treatment', 32);
            $table->string('charge_trigger', 32)->default('completed');
            $table->string('billing_cycle', 32)->default('per_order');
            $table->string('currency', 3);
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->unsignedInteger('version');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'version']);
            $table->index(['business_id', 'effective_from', 'effective_until']);
        });

        Schema::create('order_billing_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('restaurant_order_id')->constrained('restaurant_orders')->cascadeOnDelete();
            $table->string('order_number_snapshot', 64);
            $table->string('source_snapshot', 40);
            $table->foreignUuid('pricing_version_id')->nullable()->constrained('business_billing_pricing_versions')->nullOnDelete();
            $table->unsignedBigInteger('order_value_minor')->default(0);
            $table->unsignedBigInteger('eligible_value_minor')->default(0);
            $table->string('billing_model_snapshot', 40)->nullable();
            $table->unsignedInteger('rate_snapshot_basis_points')->nullable();
            $table->unsignedBigInteger('fee_amount_minor')->default(0);
            $table->string('currency', 3);
            $table->string('billing_status', 24);
            $table->string('exclusion_reason', 80)->nullable();
            $table->json('calculation_breakdown')->nullable();
            $table->timestamp('calculated_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'restaurant_order_id']);
            $table->index(['business_id', 'billing_status', 'created_at']);
            $table->index(['business_id', 'exclusion_reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_billing_entries');
        Schema::dropIfExists('business_billing_pricing_versions');
    }
};
