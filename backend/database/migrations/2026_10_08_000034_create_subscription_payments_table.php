<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->uuid('id')->primary(); $table->uuid('business_id'); $table->unsignedBigInteger('amount_minor'); $table->string('currency', 3); $table->string('payment_method'); $table->string('external_reference', 160)->nullable(); $table->string('status');
            $table->timestamp('submitted_at'); $table->string('submitted_by_type'); $table->string('submitted_by_id', 64)->nullable(); $table->timestamp('verified_at')->nullable(); $table->string('verified_by_type')->nullable(); $table->string('verified_by_id', 64)->nullable(); $table->timestamp('rejected_at')->nullable(); $table->string('rejected_by_type')->nullable(); $table->string('rejected_by_id', 64)->nullable(); $table->string('rejection_reason', 500)->nullable(); $table->timestamp('reversed_at')->nullable(); $table->string('reversed_by_type')->nullable(); $table->string('reversed_by_id', 64)->nullable(); $table->string('reversal_reason', 500)->nullable(); $table->string('idempotency_key', 160)->nullable(); $table->string('notes', 500)->nullable(); $table->timestamps();
            $table->unique(['business_id', 'idempotency_key']); $table->index(['business_id', 'status']);
            $table->foreign('business_id')->references('id')->on('businesses')->restrictOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('subscription_payments'); }
};
