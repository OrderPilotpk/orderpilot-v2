<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('payment_method', 32);
            $table->string('external_reference', 160)->nullable();
            $table->string('status', 32);
            $table->timestamp('submitted_at');
            $table->string('submitted_by_type', 40);
            $table->string('submitted_by_id', 64)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('verified_by_type', 40)->nullable();
            $table->string('verified_by_id', 64)->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejected_by_type', 40)->nullable();
            $table->string('rejected_by_id', 64)->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversed_by_type', 40)->nullable();
            $table->string('reversed_by_id', 64)->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->string('idempotency_key', 160)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'status', 'submitted_at']);
            $table->index(['status', 'submitted_at']);
            $table->index(['payment_method', 'submitted_at']);
            $table->index('external_reference');
        });

        Schema::create('commercial_payment_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('commercial_payment_id')->constrained('commercial_payments')->restrictOnDelete();
            $table->foreignUuid('business_billing_statement_id')->constrained('business_billing_statements')->restrictOnDelete();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('created_at');

            $table->unique(['commercial_payment_id', 'business_billing_statement_id'], 'commercial_payment_statement_unique');
            $table->index(['business_billing_statement_id', 'created_at'], 'commercial_allocations_statement_created_index');
            $table->index(['business_id', 'created_at'], 'commercial_allocations_business_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_payment_allocations');
        Schema::dropIfExists('commercial_payments');
    }
};
