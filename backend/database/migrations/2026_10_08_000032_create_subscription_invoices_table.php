<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('subscription_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary(); $table->uuid('business_id'); $table->uuid('subscription_id'); $table->string('invoice_number')->unique(); $table->uuid('plan_version_id');
            $table->timestamp('period_start'); $table->timestamp('period_end'); $table->bigInteger('amount_minor'); $table->bigInteger('adjustments_minor')->default(0); $table->bigInteger('final_payable_minor'); $table->bigInteger('settled_minor')->default(0); $table->bigInteger('outstanding_minor'); $table->string('currency', 3); $table->string('invoice_status')->default('finalized'); $table->string('collection_status')->default('unpaid');
            $table->timestamp('issued_at'); $table->timestamp('due_at'); $table->timestamp('finalized_at'); $table->json('plan_snapshot'); $table->json('receiving_accounts_snapshot'); $table->timestamps();
            $table->unique(['subscription_id', 'period_start', 'period_end']); $table->index(['business_id', 'due_at']);
            $table->foreign('business_id')->references('id')->on('businesses')->restrictOnDelete(); $table->foreign('subscription_id')->references('id')->on('business_subscriptions')->restrictOnDelete(); $table->foreign('plan_version_id')->references('id')->on('subscription_plan_versions')->restrictOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('subscription_invoices'); }
};
