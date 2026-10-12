<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_statement_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->uuid('business_billing_statement_id');
            $table->string('document_type')->default('weekly_bill_pdf');
            $table->string('status')->default('queued');
            $table->json('snapshot');
            $table->string('storage_disk')->nullable();
            $table->string('storage_path')->nullable();
            $table->string('content_sha256', 64)->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('business_billing_statement_id')->references('id')->on('business_billing_statements')->cascadeOnDelete();

            $table->unique(['business_billing_statement_id', 'document_type'], 'stmt_docs_stmt_type_unique');
            $table->index(['business_id', 'status'], 'stmt_docs_biz_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_statement_documents');
    }
};
