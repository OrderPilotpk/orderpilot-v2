<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('subscription_payment_proofs', function (Blueprint $table) {
            $table->uuid('id')->primary(); $table->uuid('subscription_payment_id')->unique(); $table->uuid('business_id'); $table->string('storage_disk'); $table->string('file_path'); $table->string('original_name')->nullable(); $table->string('mime_type', 100); $table->unsignedBigInteger('file_size_bytes'); $table->string('sha256', 64); $table->timestamp('uploaded_at'); $table->string('uploaded_by_type'); $table->string('uploaded_by_id', 64)->nullable(); $table->timestamp('created_at')->useCurrent();
            $table->foreign('subscription_payment_id')->references('id')->on('subscription_payments')->restrictOnDelete(); $table->foreign('business_id')->references('id')->on('businesses')->restrictOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('subscription_payment_proofs'); }
};
