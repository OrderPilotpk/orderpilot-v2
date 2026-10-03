<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_payment_proofs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('commercial_payment_id')->constrained('commercial_payments')->restrictOnDelete();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('storage_disk', 80);
            $table->string('file_path', 500);
            $table->string('original_name', 255)->nullable();
            $table->string('mime_type', 80);
            $table->unsignedBigInteger('file_size_bytes');
            $table->string('sha256', 64);
            $table->timestamp('uploaded_at');
            $table->string('uploaded_by_type', 40);
            $table->string('uploaded_by_id', 64)->nullable();
            $table->timestamp('created_at');

            $table->unique('commercial_payment_id');
            $table->index(['business_id', 'uploaded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_payment_proofs');
    }
};
