<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A restaurant's claim that it paid money into its prepaid wallet. Deliberately NOT commercial_payments:
        // statement payments settle weekly statements, top-ups fund the wallet, and the two never mix.
        Schema::create('wallet_topups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();
            $table->bigInteger('amount_minor');
            $table->string('currency', 3)->default('PKR');
            $table->string('payment_method', 24);
            $table->string('reference', 160);
            // Method + normalized reference while the claim can still be (or is) valid; NULL once it is rejected, so a
            // corrected claim can reuse the reference. Unique across ALL restaurants: one bank transaction, one claim.
            $table->string('reference_key', 200)->nullable()->unique();
            $table->string('status', 24)->default('pending_verification');
            $table->string('idempotency_key', 160);
            $table->bigInteger('minimum_applied_minor');
            $table->text('notes')->nullable();

            // The private proof, immutable once uploaded. proof_key is the same idea as reference_key, for the file hash.
            $table->string('proof_disk', 40);
            $table->string('proof_path', 255);
            $table->string('proof_original_name', 160)->nullable();
            $table->string('proof_mime_type', 60);
            $table->unsignedBigInteger('proof_size_bytes');
            $table->string('proof_sha256', 64);
            $table->string('proof_key', 64)->nullable()->unique();

            $table->timestamp('submitted_at');
            $table->string('submitted_by_type', 20)->default('user');
            $table->string('submitted_by_id', 64);
            $table->timestamp('verified_at')->nullable();
            $table->string('verified_by_type', 20)->nullable();
            $table->string('verified_by_id', 64)->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejected_by_id', 64)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversed_by_id', 64)->nullable();
            $table->text('reversal_reason')->nullable();
            // The wallet credit this top-up produced (set in the same transaction as the verification).
            $table->uuid('wallet_transaction_id')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key'], 'wallet_topups_idempotency_unique');
            $table->index(['status', 'submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_topups');
    }
};
