<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('subscription_payment_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary(); $table->uuid('subscription_payment_id'); $table->uuid('subscription_invoice_id'); $table->uuid('business_id'); $table->unsignedBigInteger('amount_minor'); $table->timestamp('created_at')->useCurrent();
            $table->unique(['subscription_payment_id', 'subscription_invoice_id']); $table->index(['business_id', 'subscription_invoice_id']);
            $table->foreign('subscription_payment_id')->references('id')->on('subscription_payments')->restrictOnDelete(); $table->foreign('subscription_invoice_id')->references('id')->on('subscription_invoices')->restrictOnDelete(); $table->foreign('business_id')->references('id')->on('businesses')->restrictOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('subscription_payment_allocations'); }
};
