<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_ai_statement_sequences', function (Blueprint $table) {
            $table->string('period_key', 6)->primary();
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();
        });

        Schema::create('business_ai_billing_statements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('statement_number')->unique();
            $table->string('billing_type');
            $table->string('statement_type');
            $table->string('currency', 3)->default('PKR');
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->string('statement_status')->default('draft');
            $table->string('collection_status')->default('not_applicable');
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                $table->string('provider_cost_pkr', 30);
                $table->string('managed_service_fee_pkr', 30);
                $table->string('billable_ai_total_pkr', 30);
            } else {
                $table->decimal('provider_cost_pkr', 24, 12);
                $table->decimal('managed_service_fee_pkr', 24, 12);
                $table->decimal('billable_ai_total_pkr', 24, 12);
            }
            $table->bigInteger('settled_amount_minor')->default(0);
            $table->bigInteger('final_payable_amount_minor')->default(0);
            $table->bigInteger('outstanding_amount_minor')->default(0);
            $table->json('usage_summary');
            $table->json('financial_snapshot');
            $table->json('diagnostics')->nullable();
            $table->string('active_period_key')->nullable()->unique();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamp('waived_at')->nullable();
            $table->string('waived_by_type')->nullable();
            $table->foreignUuid('waived_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('waiver_reason')->nullable();
            $table->string('voided_by_type')->nullable();
            $table->foreignUuid('voided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->text('notes')->nullable();
            $table->string('created_by_type')->default('system');
            $table->foreignUuid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_id', 'period_start', 'period_end']);
            $table->index(['business_id', 'statement_status']);
            $table->index(['business_id', 'collection_status']);
        });

        Schema::create('business_ai_statement_collections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('billing_statement_id')->constrained('business_ai_billing_statements')->cascadeOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('currency', 3)->default('PKR');
            $table->string('payment_method')->nullable();
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('collected_at');
            $table->string('recorded_by_type')->default('super_admin');
            $table->foreignUuid('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('recorded');
            $table->timestamp('reversed_at')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();

            $table->index(['billing_statement_id', 'status']);
            $table->index('collected_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_ai_statement_collections');
        Schema::dropIfExists('business_ai_billing_statements');
        Schema::dropIfExists('business_ai_statement_sequences');
    }
};
