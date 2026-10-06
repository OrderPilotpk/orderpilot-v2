<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('pairing_code_digest', 64)->nullable()->index();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->string('credential_hash', 64)->nullable()->index();
            $table->timestamp('credential_expires_at')->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_stations');
    }
};
