<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_billing_statements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('statement_number', 100)->unique();
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->unsignedInteger('billable_orders')->default(0);
            $table->unsignedBigInteger('eligible_order_value_minor')->default(0);
            $table->unsignedBigInteger('gross_fee_minor')->default(0);
            $table->bigInteger('adjustments_minor')->default(0);
            $table->unsignedBigInteger('final_payable_minor')->default(0);
            $table->unsignedBigInteger('settled_minor')->default(0);
            $table->unsignedBigInteger('outstanding_minor')->default(0);
            $table->string('currency', 3);
            $table->string('statement_status', 24)->default('open');
            $table->string('collection_status', 24)->default('unpaid');
            $table->json('entry_snapshot')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->string('finalized_by_type', 40)->nullable();
            $table->string('finalized_by_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'period_start', 'period_end']);
            $table->index(['business_id', 'statement_status', 'period_start']);
        });

        Schema::create('billing_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('order_billing_entry_id')->nullable()->constrained('order_billing_entries')->nullOnDelete();
            $table->foreignUuid('business_billing_statement_id')->nullable()->constrained('business_billing_statements')->nullOnDelete();
            // Self-references are validated inside the append-only service; keep the UUID indexed
            // so PostgreSQL can create this table without a circular FK-definition dependency.
            $table->uuid('reversal_of_id')->nullable();
            $table->string('adjustment_type', 32);
            $table->bigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('reason', 500);
            $table->string('reference', 120)->nullable();
            $table->string('recorded_by_type', 40)->nullable();
            $table->string('recorded_by_id', 64)->nullable();
            $table->string('idempotency_key', 160)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'business_billing_statement_id']);
            $table->index(['business_id', 'order_billing_entry_id']);
            $table->index('reversal_of_id');
        });

        Schema::create('commercial_billing_collections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('business_billing_statement_id')->constrained('business_billing_statements')->cascadeOnDelete();
            // Reversal records are append-only events and are validated by the collection service.
            $table->uuid('reversal_of_id')->nullable();
            $table->bigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('status', 24)->default('recorded');
            $table->timestamp('collected_at');
            $table->string('reference', 160)->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('recorded_by_type', 40)->nullable();
            $table->string('recorded_by_id', 64)->nullable();
            $table->string('idempotency_key', 160)->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'business_billing_statement_id', 'status']);
            $table->index('reversal_of_id');
        });

        Schema::create('commercial_audit_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('action', 80);
            $table->string('auditable_type', 120);
            $table->string('auditable_id', 64);
            $table->string('actor_type', 40)->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('reference', 160)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('idempotency_key', 160)->nullable();
            $table->timestamps();

            $table->index(['business_id', 'action', 'created_at']);
            $table->index(['business_id', 'auditable_type', 'auditable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_audit_records');
        Schema::dropIfExists('commercial_billing_collections');
        Schema::dropIfExists('billing_adjustments');
        Schema::dropIfExists('business_billing_statements');
    }
};
